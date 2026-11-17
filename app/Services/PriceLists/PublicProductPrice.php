<?php

namespace App\Services\PriceLists;

use Carbon\Carbon;

class PublicProductPrice
{
    /** Mirrors Product::special() for an anonymous visitor without a coupon. */
    public function amount(object $product, Carbon $at): float
    {
        if (! $product->special || ! empty($product->active_coupon)) {
            return (float) $product->price;
        }

        $from = $this->date($product->special_from);
        $to = $this->date($product->special_to);

        return ((! $from || $from->lte($at)) && (! $to || $to->gte($at)))
            ? (float) $product->special
            : (float) $product->price;
    }

    private function date(?string $date): ?Carbon
    {
        return ! $date || strpos($date, '0000-00-00') === 0
            ? null : Carbon::parse($date, config('app.timezone'));
    }
}
