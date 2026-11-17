<?php

namespace App\Services\PriceLists;

use App\Helpers\Currency;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use XMLWriter;

class PriceListService
{
    public const REFERENCE_DATE = '2026-11-16';

    /** One bounded, resumable pass. Only this worker writes anchors or files. */
    public function tick(bool $initializeOnly = false): array
    {
        $directory = $this->directory();
        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create price-list directory.');
        }
        $lock = fopen($directory . '/worker.lock', 'c');
        if (! $lock) {
            throw new RuntimeException('Cannot open price-list lock.');
        }
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return ['status' => 'busy'];
        }

        try {
            $deadline = microtime(true) + max(1, min(20, (int) config('price_lists.max_seconds', 10)));
            $limit = max(1, min(40, (int) config('price_lists.max_batches', 20)));
            $now = Carbon::now(config('price_lists.timezone'));
            $baseline = DB::table('price_list_baselines')->find(1);
            if (! $baseline) {
                DB::table('price_list_baselines')->insert([
                    'id' => 1,
                    'reference_date' => self::REFERENCE_DATE,
                    'max_product_id' => (int) DB::table('products')->max('id'),
                    'currency_rate' => $this->currencyRate(),
                    'started_at' => $now->format('Y-m-d H:i:s'),
                ]);
                $baseline = DB::table('price_list_baselines')->find(1);
            }

            for ($batch = 0; $batch < $limit && microtime(true) < $deadline; $batch++) {
                if (! $baseline->completed_at) {
                    $this->initializeBatch($baseline);
                    $baseline = DB::table('price_list_baselines')->find(1);
                    if (! $baseline->completed_at) {
                        continue;
                    }
                }
                if ($initializeOnly) {
                    return ['status' => 'initialized'];
                }
                if ($now->hour < (int) config('price_lists.start_hour', 2)) {
                    return ['status' => 'waiting'];
                }
                $publication = $this->publication($now);
                if ($publication->status === 'published') {
                    if (! is_file($this->path($publication)) || filesize($this->path($publication)) !== (int) $publication->bytes_written) {
                        throw new RuntimeException('Published XML is missing or has an invalid size.');
                    }
                    return ['status' => 'published', 'date' => $publication->publication_date, 'products' => (int) $publication->product_count];
                }
                $this->exportBatch($publication);
            }

            return ['status' => $baseline->completed_at ? 'processing' : 'initializing'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function initializeBatch(object $baseline): void
    {
        $products = $this->products($baseline->last_product_id, $baseline->max_product_id)
            ->where('p.price', '>', 0)->get();
        $at = Carbon::parse($baseline->started_at, config('price_lists.timezone'));
        $rows = [];
        foreach ($products as $product) {
            $rows[] = $this->anchor($product, $at, (float) $baseline->currency_rate, $baseline->reference_date, 'current_price_baseline');
        }
        DB::transaction(function () use ($rows, $products, $baseline) {
            if ($rows) {
                DB::table('product_anchor_prices')->insertOrIgnore($rows);
            }
            DB::table('price_list_baselines')->where('id', 1)->update([
                'last_product_id' => $products->isEmpty() ? $baseline->max_product_id : $products->last()->id,
                'completed_at' => $products->count() < $this->batchSize() ? $this->nowString() : null,
            ]);
        });
    }

    private function publication(Carbon $now): object
    {
        $query = DB::table('price_list_publications');
        // Resume an interrupted previous day before starting today's publication.
        $publication = (clone $query)->where('status', 'processing')->orderBy('publication_date')->first();
        if ($publication) {
            return $publication;
        }
        $date = $now->toDateString();
        $publication = (clone $query)->where('publication_date', $date)->first();
        if (! $publication) {
            $id = $query->insertGetId([
                'publication_date' => $date,
                'max_product_id' => (int) DB::table('products')->max('id'),
                'currency_rate' => $this->currencyRate(),
                'filename' => 'biblos-cjenik-' . $date . '.xml',
                'started_at' => $this->nowString(),
            ]);
            $publication = DB::table('price_list_publications')->find($id);
        }
        return $publication;
    }

    private function exportBatch(object $publication): void
    {
        $path = $this->path($publication);
        $temporary = $path . '.part';
        // PHP caches file sizes within a request; each batch advances this file.
        clearstatcache(true, $path);
        clearstatcache(true, $temporary);
        // A crash after rename but before the DB commit needs only finalization.
        if (is_file($path)) {
            $this->publish($publication, $path);
            return;
        }
        if ($publication->bytes_written > 0 && (! is_file($temporary) || filesize($temporary) < $publication->bytes_written)) {
            throw new RuntimeException('Incomplete XML checkpoint; restore the private .part file before resuming.');
        }
        $handle = fopen($temporary, 'c+b');
        if (! $handle) {
            throw new RuntimeException('Cannot open XML file.');
        }
        try {
            // Discard any uncommitted tail left by a timeout or failed transaction.
            if (! ftruncate($handle, (int) $publication->bytes_written) || fseek($handle, (int) $publication->bytes_written) !== 0) {
                throw new RuntimeException('Cannot restore XML checkpoint.');
            }
            if (! $publication->bytes_written) {
                $this->write($handle, $this->header($publication));
            }
            $products = $this->products($publication->last_product_id, $publication->max_product_id)
                ->where('p.status', 1)->where('p.price', '>', 0)
                ->leftJoin('publishers as publisher', 'publisher.id', '=', 'p.publisher_id')
                ->leftJoin('product_anchor_prices as anchor', 'anchor.product_id', '=', 'p.id')
                ->addSelect('publisher.title as publisher_title', 'anchor.price as anchor_price', 'anchor.reference_date as anchor_date')
                ->get();
            $at = Carbon::parse($publication->started_at, config('price_lists.timezone'));
            $anchors = [];
            foreach ($products as $product) {
                if ($product->anchor_price === null) {
                    $anchor = $this->anchor($product, $at, (float) $publication->currency_rate, $at->toDateString(), 'first_observed');
                    $anchors[] = $anchor;
                    $product->anchor_price = $anchor['price'];
                    $product->anchor_date = $anchor['reference_date'];
                }
                $this->write($handle, $this->productXml($product, $at, (float) $publication->currency_rate));
            }
            if (! fflush($handle)) {
                throw new RuntimeException('Cannot flush XML batch.');
            }
            $offset = ftell($handle);
            if ($offset === false) {
                throw new RuntimeException('Cannot read XML checkpoint.');
            }
            DB::transaction(function () use ($anchors, $products, $publication, $offset) {
                if ($anchors) {
                    DB::table('product_anchor_prices')->insertOrIgnore($anchors);
                }
                DB::table('price_list_publications')->where('id', $publication->id)->update([
                    'last_product_id' => $products->isEmpty() ? $publication->max_product_id : $products->last()->id,
                    'product_count' => $publication->product_count + $products->count(),
                    'bytes_written' => $offset,
                ]);
            });
            $finished = $products->count() < $this->batchSize();
            if ($finished) {
                if ($publication->product_count + $products->count() === 0) {
                    throw new RuntimeException('Refusing to publish an empty price list.');
                }
                $this->write($handle, "</proizvodi>\n</cjenik>\n");
                if (! fflush($handle)) {
                    throw new RuntimeException('Cannot flush completed XML.');
                }
            }
        } finally {
            fclose($handle);
        }
        if ($finished) {
            if (! rename($temporary, $path)) {
                throw new RuntimeException('Cannot atomically publish XML.');
            }
            $this->publish(DB::table('price_list_publications')->find($publication->id), $path);
        }
    }

    private function publish(object $publication, string $path): void
    {
        clearstatcache(true, $path);
        $checksum = hash_file('sha256', $path);
        if ($checksum === false || filesize($path) !== (int) $publication->bytes_written + strlen("</proizvodi>\n</cjenik>\n")) {
            throw new RuntimeException('Completed XML does not match its checkpoint.');
        }
        DB::table('price_list_publications')->where('id', $publication->id)->update([
            'status' => 'published', 'published_at' => $this->nowString(),
            'sha256' => $checksum, 'bytes_written' => filesize($path),
        ]);
        $this->prune();
    }

    private function products(int $after, int $max)
    {
        return DB::table('products as p')
            ->leftJoin('product_actions as a', function ($join) {
                $join->on('a.id', '=', 'p.action_id')->where('a.status', 1);
            })
            ->select('p.id', 'p.name', 'p.sku', 'p.ean', 'p.isbn', 'p.price', 'p.special',
                'p.special_from', 'p.special_to', 'p.quantity', 'p.url', 'p.publisher_id', 'a.coupon as active_coupon')
            ->where('p.id', '>', $after)->where('p.id', '<=', $max)
            ->orderBy('p.id')->limit($this->batchSize());
    }

    private function anchor(object $product, Carbon $at, float $rate, string $date, string $source): array
    {
        return [
            'product_id' => $product->id,
            'price' => $this->decimal((new PublicProductPrice())->amount($product, $at) * $rate),
            'reference_date' => $date,
            'captured_at' => $this->nowString(),
            'source' => $source,
        ];
    }

    private function header(object $publication): string
    {
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('cjenik');
        $xml->writeAttribute('verzija', '1');
        $xml->writeAttribute('datum', $publication->publication_date);
        $xml->writeAttribute('valuta', 'EUR');
        $xml->writeElement('trgovac', $this->clean(config('price_lists.store_name')));
        $xml->writeElement('prodajno_mjesto', rtrim(config('app.url'), '/'));
        $xml->writeElement('pocetak_izrade', $publication->started_at);
        $xml->writeElement('vremenska_zona', config('price_lists.timezone'));
        $xml->startElement('proizvodi');
        $xml->text("\n");
        return $xml->outputMemory();
    }

    private function productXml(object $product, Carbon $at, float $rate): string
    {
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->startElement('proizvod');
        $fields = [
            'id' => $product->id, 'sifra' => $product->sku, 'naziv' => $product->name,
            'nakladnik' => $product->publisher_title, 'ean' => $product->ean, 'isbn' => $product->isbn,
            'jedinica_mjere' => 'kom', 'kolicina' => (int) $product->quantity,
            'dostupno' => $product->quantity > 0 ? 'da' : 'ne',
            'redovna_cijena' => $this->decimal((float) $product->price * $rate),
            'cijena' => $this->decimal((new PublicProductPrice())->amount($product, $at) * $rate),
            'sidrena_cijena' => $this->decimal($product->anchor_price),
            'datum_sidrene_cijene' => $product->anchor_date,
            'url' => rtrim(config('app.url'), '/') . '/' . ltrim($product->url, '/'),
        ];
        foreach ($fields as $name => $value) {
            $xml->writeElement($name, $this->clean($value));
        }
        $xml->endElement();
        return $xml->outputMemory() . "\n";
    }

    private function currencyRate(): float
    {
        $currency = Currency::main();
        if (! $currency || $currency->code !== 'EUR' || ! is_numeric($currency->value) || (float) $currency->value <= 0) {
            throw new RuntimeException('A valid EUR storefront currency is required.');
        }
        return (float) $currency->value;
    }

    private function decimal($value): string
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || $value < 0) {
            throw new RuntimeException('Invalid product price.');
        }
        return number_format((float) $value, 2, '.', '');
    }

    private function clean($value): string
    {
        $value = mb_convert_encoding((string) $value, 'UTF-8', 'UTF-8');
        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
    }

    private function write($handle, string $content): void
    {
        if (fwrite($handle, $content) !== strlen($content)) {
            throw new RuntimeException('Incomplete XML write.');
        }
    }

    public function directory(): string
    {
        return rtrim(config('price_lists.directory'), '/');
    }

    public function path(object $publication): string
    {
        return $this->directory() . '/' . basename($publication->filename);
    }

    public function visiblePublications()
    {
        return DB::table('price_list_publications')->where('status', 'published')
            ->where('publication_date', '>=', Carbon::now(config('price_lists.timezone'))
                ->subDays(max(1, (int) config('price_lists.archive_days')) - 1)->toDateString());
    }

    private function prune(): void
    {
        $cutoff = Carbon::now(config('price_lists.timezone'))->subDays(max(1, (int) config('price_lists.archive_days')) - 1)->toDateString();
        $old = DB::table('price_list_publications')->where('status', 'published')->where('publication_date', '<', $cutoff)->get();
        foreach ($old as $publication) {
            $path = $this->path($publication);
            if (is_file($path) && ! unlink($path)) {
                throw new RuntimeException('Cannot prune expired XML.');
            }
            DB::table('price_list_publications')->where('id', $publication->id)->delete();
        }
    }

    private function batchSize(): int
    {
        return max(1, min(1000, (int) config('price_lists.batch_size', 500)));
    }

    private function nowString(): string
    {
        return Carbon::now(config('price_lists.timezone'))->format('Y-m-d H:i:s');
    }
}
