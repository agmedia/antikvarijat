<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Helpers\LocaleHelper;
use App\Services\CheckoutStockService;
use App\Services\Mobile\RichContent;
use App\Http\Controllers\Controller;
use App\Models\Front\Catalog\Author;
use App\Models\Front\Catalog\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

final class BookDetailController extends Controller
{
    public function __invoke(int $id): JsonResponse
    {
        MobileBook::checkCurrency();
        // The delivery flag is optional on older catalogue snapshots. Read the one
        // product as the storefront does, then emit only the public fields below.
        $product = MobileBook::query()
            ->select('products.*')
            ->with([
                'publisher' => fn ($relation) => MobileBook::publicContributors($relation->getQuery())->select('id', 'title'),
                'translators:id,title', 'images:product_id,image',
            ])
            ->findOrFail($id);

        $book = MobileBook::card($product);
        $images = $product->images->pluck('image')
            ->filter()
            ->map(fn ($path) => RichContent::url(config('settings.images_domain') . ltrim($path, '/')))
            ->prepend($book['image'])
            ->unique()
            ->values();

        $description = (string) LocaleHelper::localizedField($product, 'description');
        $content = MobileBookContent::blocks($description);
        $available = app(CheckoutStockService::class)->afterReservations([$id => (int) $product->quantity]);

        return response()->json([
            'book' => $book,
            'webUrl' => $book['webUrl'],
            'richContent' => RichContent::blocks($description),
            'contentLanguage' => MobileContent::language($product),
            'authorId' => $product->author ? (int) $product->author->id : null,
            'publisherId' => $product->publisher ? (int) $product->publisher->id : null,
            'description' => $this->plainText($content),
            'content' => $content,
            'linkedBooks' => $this->linkedBooks($description, $id),
            'moreByAuthor' => $this->moreByAuthor($product),
            'specs' => $this->specs($product),
            'images' => $images,
            'quantity' => $available[$id],
        ]);
    }

    private function moreByAuthor(Product $product): array
    {
        // MobileBook::query() already filters inactive and placeholder authors.
        if (!$product->author) {
            return [];
        }

        return MobileBook::query()
            ->where('author_id', $product->author->id)
            ->where('id', '!=', $product->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(8)->get()->map([MobileBook::class, 'card'])->all();
    }

    private function linkedBooks(string $html, int $currentId): array
    {
        if (!preg_match('~(?:knjige|zemljovidi-i-vedute)/~i', $html)) {
            return [];
        }

        // Read anchor destinations and visible text in document order, never fetch a link.
        $document = RichContent::visibleDocument($html);
        $xpath = new \DOMXPath($document);
        $nodes = $xpath->query('//a[@href] | //text()[not(ancestor::a[@href])]');
        $paths = [];
        foreach ($nodes as $node) {
            if ($node instanceof \DOMElement) {
                $urls = [$node->getAttribute('href')];
            } else {
                preg_match_all(MobileBookContent::URL, $node->nodeValue, $matches);
                $urls = $matches[0];
            }
            foreach ($urls as $url) {
                if ($path = $this->cataloguePath($url)) {
                    $paths[$path] = basename($path);
                }
            }
        }
        if (!$paths) {
            return [];
        }

        // ProductHelper::url stores a relative path. Check even sold copies when
        // disambiguating an old link, so a different edition cannot replace one.
        $candidates = Product::withoutGlobalScope('anchor-price')
            ->whereIn('url', array_keys($paths))->orWhereIn('slug', array_values($paths))
            ->get(['id', 'url', 'slug']);
        $exact = $candidates->groupBy(fn (Product $book) => $book->getRawOriginal('url'));
        $bySlug = $candidates->groupBy(fn (Product $book) => Str::before($book->getRawOriginal('url'), '/') . '/' . $book->getRawOriginal('slug'));
        $ids = [];
        foreach ($paths as $path => $slug) {
            $matches = $exact->get($path);
            if (!$matches && substr_count($path, '/') >= 2) {
                $matches = $bySlug->get(Str::before($path, '/') . '/' . $slug);
            }
            if ($matches && $matches->count() === 1 && (int) $matches->first()->id !== $currentId) {
                $ids[(int) $matches->first()->id] = true;
            }
        }

        if (!$ids) {
            return [];
        }
        $books = MobileBook::query()->whereKey(array_keys($ids))->get()->keyBy('id');
        $cards = [];
        foreach ($ids as $id => $_) {
            if ($book = $books->get($id)) {
                $cards[] = MobileBook::card($book);
            }
        }

        return $cards;
    }

    private function cataloguePath(string $url): ?string
    {
        $url = trim($url);
        if (preg_match('~^(?:www\.)?antikvarijat-biblos\.hr/~i', $url)) {
            $url = 'https://' . $url;
        }
        $parts = parse_url($url);
        if (!$parts || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['scheme']) && (!isset($parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)))
            || (isset($parts['host']) && !in_array(strtolower($parts['host']), ['www.antikvarijat-biblos.hr', 'antikvarijat-biblos.hr'], true))) {
            return null;
        }

        $path = trim(rawurldecode($parts['path'] ?? ''), '/.,;:!?)]}');

        return preg_match('~^(?:knjige|zemljovidi-i-vedute)(?:/[\pL\pN_+-]+){1,3}$~uD', $path) ? $path : null;
    }

    private function specs(Product $product): array
    {
        $translators = $product->translators->pluck('title')
            ->map(fn ($title) => trim((string) $title))
            ->filter(fn ($title) => Author::hasMeaningfulTitle($title))
            ->unique(fn ($title) => Str::lower($title))
            ->implode(', ');

        $fields = [
            'publisher' => optional($product->publisher)->title,
            'translator' => $translators,
            'year_of_publication' => $product->year,
            'place_of_publication' => $product->origin,
            'pages' => $product->pages,
            'dimensions' => $product->dimensions,
            'script' => $product->letter,
            'language' => $product->language,
            'condition' => $product->condition,
            'binding' => $product->binding,
            'ISBN' => $product->isbn,
            'code' => $product->sku,
        ];

        $specs = [];
        foreach ($fields as $key => $field) {
            $value = MobileContent::text((string) $field);
            if (!$value || $value === '-') {
                continue;
            }

            $specs[] = [
                'key' => ['year_of_publication' => 'year', 'place_of_publication' => 'origin', 'ISBN' => 'isbn'][$key] ?? $key,
                'label' => $key === 'ISBN' ? $key : ($key === 'language' ? (app()->isLocale('en') ? 'Language' : 'Jezik') : __('front.product.' . $key)),
                'value' => $key === 'dimensions' && !preg_match('/cm$/i', $value) ? $value . ' cm' : LocaleHelper::localizedProductAttribute($key, $value),
            ];
        }

        if ($product->delivery_in_7_days ?? false) {
            $specs[] = [
                'key' => 'delivery', 'label' => __('front.checkout.shipping'),
                'value' => __('front.product.delivery_in_7_days_notice'),
            ];
        }

        if ($anchor = $product->anchor_price_text) {
            // Use the same dated label and amount as the storefront's anchor-price partial.
            $specs[] = ['key' => 'anchorPrice', 'label' => Str::before($anchor, ': '), 'value' => Str::after($anchor, ': ')];
        }

        return $specs;
    }

    private function plainText(array $content): string
    {
        $lines = [];
        foreach ($content as $block) {
            if ($block['type'] === 'table') {
                foreach ($block['rows'] as $row) {
                    $lines[] = trim(implode(' ', array_filter($row, 'strlen')));
                }
            } else {
                $lines[] = $block['text'];
            }
        }

        return implode("\n", $lines);
    }
}
