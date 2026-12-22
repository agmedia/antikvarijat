<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Helpers\Currency;
use App\Services\Mobile\RichContent;
use Illuminate\Support\Facades\Schema;
use App\Models\Front\Catalog\Author;
use App\Models\Front\Catalog\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class MobileBook
{
    public static function checkCurrency(): void
    {
        $currency = Currency::main();
        abort_unless($currency && $currency->code === 'EUR' && (float) $currency->value > 0, 503);
    }

    public static function query(): Builder
    {
        $columns = ['id', 'name', 'url', 'image', 'author_id', 'action_id', 'price', 'special', 'special_from', 'special_to'];
        if (app()->isLocale('en')) {
            $columns = array_merge($columns, array_intersect(['name_en', 'url_en'], Schema::getColumnListing('products')));
        }

        return Product::query()
            ->active()->available()->hasImage()
            ->where('price', '>', 0)
            ->where('name', '!=', '')
            ->where('url', '!=', '')
            ->select($columns)
            ->with([
                'author' => fn ($relation) => self::publicContributors($relation->getQuery())->select('id', 'title'),
                'action:id,status,coupon',
            ]);
    }

    /** A local timeout cannot make a book available for a customer alert. */
    public static function reservable(Builder $books): Builder
    {
        if (Schema::hasTable('checkout_reservations')) {
            $books->whereRaw('products.quantity > (SELECT COALESCE(SUM(held.quantity), 0)
                FROM checkout_reservations AS held WHERE held.product_id = products.id)');
        }

        return $books;
    }

    public static function publicContributors(Builder $query): Builder
    {
        // Exclude missing names before pagination, including punctuation-only placeholders.
        return $query->active()->where('id', '>', 0)
            ->whereRaw($query->getConnection()->getDriverName() === 'sqlite'
                ? "title GLOB '*[a-zA-Z0-9À-ÖØ-öø-žΑ-ωА-я]*'"
                : "title REGEXP '[[:alnum:]]'")
            ->whereNotIn(DB::raw('LOWER(TRIM(title))'), [
                'nepoznato', 'nepoznat', 'nepoznati autor', 'nepoznat autor', 'bez autora',
                'nepoznat nakladnik', 'nepoznati nakladnik', 'nepoznat izdavač', 'nepoznati izdavač', 'n/a',
            ]);
    }

    public static function card(Product $product): array
    {
        $author = trim((string) optional($product->author)->title);
        $special = (float) $product->main_special;
        $regular = (float) $product->main_price;
        $discounted = $special > 0 && $special < $regular;

        return [
            'id' => (int) $product->id,
            'title' => trim($product->name),
            'author' => Author::hasMeaningfulTitle($author) ? $author : '',
            'image' => RichContent::url($product->image),
            'webUrl' => RichContent::url((app()->isLocale('en') ? $product->getRawOriginal('url_en') : null)
                ?: $product->getRawOriginal('url')),
            'price' => $discounted ? $product->main_special_text : $product->main_price_text,
            'priceCents' => (int) round(($discounted ? $special : $regular) * 100),
            'oldPrice' => $discounted ? $product->main_price_text : null,
        ];
    }
}
