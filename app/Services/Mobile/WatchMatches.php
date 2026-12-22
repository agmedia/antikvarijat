<?php

namespace App\Services\Mobile;

use App\Http\Controllers\Api\Mobile\MobileBook;
use App\Models\MobileWatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class WatchMatches
{
    public function books(MobileWatch $watch): Builder
    {
        return MobileBook::reservable($this->matchingBooks($watch));
    }

    private function matchingBooks(MobileWatch $watch): Builder
    {
        $criteria = $watch->criteria;
        if ($watch->type === 'search') {
            return Catalogue::query($criteria);
        }
        if ($watch->type === 'author') {
            return Catalogue::query(['authorId' => $criteria['authorId']]);
        }

        MobileBook::checkCurrency();
        $books = MobileBook::query()->orderByDesc('created_at')->orderByDesc('id');
        if ($watch->type === 'anyEdition') {
            return $books->where('author_id', $criteria['authorId'])
                ->whereRaw('LOWER(TRIM(name)) = LOWER(?)', [$criteria['title']]);
        }
        if ($watch->type === 'exactEdition' && isset($criteria['isbn'])) {
            return $books->whereRaw("UPPER(REPLACE(REPLACE(isbn, '-', ''), ' ', '')) = ?", [$criteria['isbn']]);
        }

        // A missing or invalid ISBN cannot reliably identify other copies of one edition.
        return $books->whereKey($criteria['bookId']);
    }

    public function baseline(MobileWatch $watch): void
    {
        $this->insert((int) $watch->user_id, $this->ids($watch), true);
    }

    public function refresh(int $userId): void
    {
        // A row's ID identifies a single period of availability. Retries reuse it until a scan
        // finds the book gone. It receives a new ID only when it matches again.
        DB::transaction(function () use ($userId) {
            if (! User::whereKey($userId)->lockForUpdate()->first(['id'])) {
                return;
            }

            $current = [];
            $watches = MobileWatch::where('user_id', $userId)->where('notify', true)->get();
            foreach ($watches as $watch) {
                foreach ($this->ids($watch) as $id) {
                    $current[$id] = true;
                }
            }

            $previous = DB::table('mobile_watch_books')->where('user_id', $userId)->pluck('product_id')->flip()->all();
            $removed = array_keys(array_diff_key($previous, $current));
            foreach (array_chunk($removed, 500) as $ids) {
                DB::table('mobile_watch_books')->where('user_id', $userId)->whereIn('product_id', $ids)->delete();
            }
            $this->insert($userId, array_keys(array_diff_key($current, $previous)), false);
        }, 3);

        // Deliver only after committing the snapshot. A failed enqueue leaves the same event pending.
        DB::table('mobile_watch_books')->where('user_id', $userId)->whereNull('processed_at')
            ->chunkById(100, static function ($events) use ($userId) {
                foreach ($events as $event) {
                    app(MobilePush::class)->book($userId, (int) $event->product_id, 'book-available:'.$event->id);
                    DB::table('mobile_watch_books')->where('id', $event->id)->update(['processed_at' => now()]);
                }
            });
    }

    private function ids(MobileWatch $watch): array
    {
        return $this->books($watch)->reorder()->toBase()->select('id')->pluck('id')->all();
    }

    private function insert(int $userId, array $ids, bool $baseline): void
    {
        $processedAt = $baseline ? now() : null;
        foreach (array_chunk($ids, 250) as $chunk) {
            DB::table('mobile_watch_books')->insertOrIgnore(array_map(static fn ($id) => [
                'user_id' => $userId,
                'product_id' => $id,
                'processed_at' => $processedAt,
            ], $chunk));
        }
    }
}
