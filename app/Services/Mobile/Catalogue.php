<?php

namespace App\Services\Mobile;

use App\Helpers\Currency;
use App\Helpers\Helper;
use App\Helpers\LocaleHelper;
use App\Http\Controllers\Api\Mobile\MobileBook;
use App\Http\Controllers\Api\Mobile\MobileSearch;
use App\Models\Front\Catalog\Author;
use App\Models\Front\Catalog\Category;
use App\Models\Front\Catalog\Product;
use App\Models\Front\Catalog\Publisher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class Catalogue
{
    public static function rules(array $input): array
    {
        $year = now()->year;
        return [
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:255', 'regex:~^/?[\pL\pN_-]+(?:/[\pL\pN_-]+){0,2}/?$~u'],
            'sort' => ['nullable', 'in:newest,popular,priceAsc,priceDesc,relevance'],
            'authorId' => ['nullable', 'integer', 'regex:/^[1-9][0-9]{0,17}$/D'],
            'publisherId' => ['nullable', 'integer', 'regex:/^[1-9][0-9]{0,17}$/D'],
            'minPrice' => ['nullable', 'integer', 'between:0,100000000'],
            'maxPrice' => ['nullable', 'integer', 'between:0,100000000', Rule::when(isset($input['minPrice']), 'gte:minPrice')],
            'yearFrom' => ['nullable', 'integer', "between:1000,$year"],
            'yearTo' => ['nullable', 'integer', "between:1000,$year", Rule::when(isset($input['yearFrom']), 'gte:yearFrom')],
        ];
    }

    public static function query(array $filters): Builder
    {
        $year = now()->year;
        MobileBook::checkCurrency();
        $books = MobileBook::query();
        if (isset($filters['authorId'])) {
            $books->whereIn('author_id', MobileBook::publicContributors(Author::query())
                ->whereKey((int) $filters['authorId'])->select('id'));
        }
        if (isset($filters['publisherId'])) {
            $books->whereIn('publisher_id', MobileBook::publicContributors(Publisher::query())
                ->whereKey((int) $filters['publisherId'])->select('id'));
        }
        $category = trim($filters['category'] ?? '', '/');
        if ($category !== '' && $category !== 'snizenja') {
            self::category($books, $category);
        }
        // The original catalogue schema predates ISBN. Numeric SKU searches still work on those installations.
        $queryColumns = isset($filters['q']) ? Schema::getColumnListing('products') : [];
        $hasIsbn = preg_match('/[0-9]/', $filters['q'] ?? '') && in_array('isbn', $queryColumns, true);
        $hasTranslation = in_array('name_en', $queryColumns, true);
        if (isset($filters['q'])) {
            self::search($books, $filters['q'], $hasIsbn, $hasTranslation);
        }
        if (isset($filters['yearFrom']) || isset($filters['yearTo'])) {
            $books->whereRaw('CAST(year AS SIGNED) BETWEEN ? AND ?', [
                (int) ($filters['yearFrom'] ?? 1000), (int) ($filters['yearTo'] ?? $year),
            ]);
        }

        $sort = $filters['sort'] ?? 'newest';
        $priceSort = in_array($sort, ['priceAsc', 'priceDesc'], true);
        if ($sort === 'relevance' && $hasTranslation && !app()->isLocale('en')) {
            $books->addSelect('name_en');
        }
        if ($sort === 'relevance' && $hasIsbn) {
            $books->addSelect('isbn');
        }
        if ($priceSort || $category === 'snizenja' || isset($filters['minPrice']) || isset($filters['maxPrice'])) {
            $books = self::pricedBooks($books, $filters, $category === 'snizenja');
        }
        if ($sort === 'relevance' && !empty($filters['q'])) {
            $text = trim($filters['q']);
            if ($hasIsbn) {
                $isbn = preg_replace('/[\s-]+/', '', $text);
                $books->orderByRaw("CASE WHEN LOWER(REPLACE(REPLACE(isbn, '-', ''), ' ', '')) = LOWER(?) THEN 0 ELSE 1 END", [$isbn]);
            }
            // Match both stored titles so a saved query is independent of the scheduler's locale.
            $titleColumns = $hasTranslation ? ['name', 'name_en'] : ['name'];
            $clauses = [];
            $bindings = [];
            foreach ($titleColumns as $column) {
                $clauses[] = "WHEN LOWER(TRIM($column)) = LOWER(?) THEN 1";
                $bindings[] = $text;
            }
            foreach ([2 => '', 3 => '%'] as $priority => $prefix) {
                foreach ($titleColumns as $column) {
                    $clauses[] = "WHEN $column LIKE ? ESCAPE '!' THEN $priority";
                    $bindings[] = $prefix.Helper::escapeLike($text).'%';
                }
            }
            $books->orderByRaw('CASE '.implode(' ', $clauses).' ELSE 4 END', $bindings);
        }
        if (! $priceSort) {
            $books->orderByDesc($sort === 'popular' ? 'viewed' : 'created_at');
        }
        return $books->orderByDesc('id');
    }

    private static function pricedBooks(Builder $books, array $filters, bool $saleOnly): Builder
    {
        // Round both amounts before comparing them, just like Currency::main and MobileBook::card.
        $currency = Currency::main();
        $rate = (string) $currency->value;
        $decimals = (int) $currency->decimal_places;
        $now = now();
        $at = $now->format($now->micro ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s');
        // SQLite represents DECIMAL as a float. Remove binary noise before rounding
        // half cents (e.g. 1.005 EUR). MySQL keeps exact DECIMAL arithmetic.
        $sqlite = $books->getConnection()->getDriverName() === 'sqlite';
        $cents = static fn ($field) => $sqlite && $decimals === 2
            ? "ROUND(ROUND($field * CAST(? AS DECIMAL(26, 12)) * 100, 8))"
            : "ROUND(ROUND($field * CAST(? AS DECIMAL(26, 12)), $decimals) * 100)";
        $regular = $cents('price');
        $special = $cents('special');

        $books->addSelect('created_at', 'viewed', 'publisher_id', 'quantity')
            ->selectRaw("$regular AS regular_cents", [$rate])
            ->selectRaw("CASE WHEN special > 0
                AND (special_from IS NULL OR special_from <= ?)
                AND (special_to IS NULL OR special_to = '0000-00-00 00:00:00' OR special_to >= ?)
                AND NOT EXISTS (
                    SELECT 1 FROM product_actions
                    WHERE product_actions.id = products.action_id AND status = 1 AND coupon NOT IN ('', '0')
                ) THEN $special END AS sale_cents", [$at, $at, $rate]);

        $priced = Product::query()->fromSub($books, 'products')->setEagerLoads($books->getEagerLoads());
        $discount = 'sale_cents > 0 AND sale_cents < regular_cents';
        $price = "CASE WHEN $discount THEN sale_cents ELSE regular_cents END";
        if ($saleOnly) {
            $priced->whereRaw($discount);
        }
        if (isset($filters['minPrice'])) {
            $priced->whereRaw("$price >= ?", [(int) $filters['minPrice']]);
        }
        if (isset($filters['maxPrice'])) {
            $priced->whereRaw("$price <= ?", [(int) $filters['maxPrice']]);
        }
        if (in_array($filters['sort'] ?? '', ['priceAsc', 'priceDesc'], true)) {
            $priced->orderByRaw($price . ($filters['sort'] === 'priceAsc' ? ' ASC' : ' DESC'));
        }

        return $priced;
    }

    private static function category(Builder $books, string $path): void
    {
        $parts = explode('/', $path);
        $group = LocaleHelper::internalGroup($parts[0]);
        $categories = Category::query()->active()->where('group', $group);
        if (isset($parts[1])) {
            $parent = (clone $categories)->where('parent_id', 0)->where('slug', $parts[1])->value('id');
            if (! $parent) {
                $books->whereRaw('1 = 0');
                return;
            }
            if (isset($parts[2])) {
                $categories->where('parent_id', $parent)->where('slug', $parts[2]);
            } else {
                $categories->where(fn ($q) => $q->where('id', $parent)->orWhere('parent_id', $parent));
            }
        }
        $books->whereIn('id', function ($query) use ($categories) {
            $query->select('product_id')->from('product_category')
                ->whereIn('category_id', $categories->select('id'));
        });
    }

    private static function search(Builder $books, string $text, bool $hasIsbn, bool $hasTranslation): void
    {
        if (preg_match('/^[0-9][0-9\s-]{7,}[0-9x]$/i', $text)) {
            $text = preg_replace('/[\s-]+/', '', $text);
        }

        // AND across words lets a title and an author's surname appear in either order.
        foreach (MobileSearch::words($text) as $word) {
            $pattern = '%' . Helper::escapeLike($word) . '%';
            $authors = MobileBook::publicContributors(Author::query())->select('id')
                ->whereRaw(MobileSearch::match('title', $word), [$pattern]);
            $books->where(function (Builder $query) use ($authors, $pattern, $word, $hasIsbn, $hasTranslation) {
                $query->whereRaw(MobileSearch::match('name', $word), [$pattern])
                    ->orWhereIn('author_id', $authors);
                if ($hasTranslation) {
                    $query->orWhereRaw(MobileSearch::match('name_en', $word), [$pattern]);
                }
                if (preg_match('/^[0-9]+x?$/', $word)) {
                    if ($hasIsbn) {
                        $query->orWhereRaw("REPLACE(REPLACE(isbn, '-', ''), ' ', '') LIKE ?", [$pattern]);
                    }
                    $query->orWhere('sku', $word);
                }
            });
        }
    }
}
