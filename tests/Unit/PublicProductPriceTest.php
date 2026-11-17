<?php

namespace Tests\Unit;

use App\Services\PriceLists\PublicProductPrice;
use Carbon\Carbon;
use Tests\TestCase;

class PublicProductPriceTest extends TestCase
{
    /** @dataProvider prices */
    public function test_public_price_matches_anonymous_storefront(array $attributes, float $expected): void
    {
        $product = (object) array_merge([
            'price' => 20, 'special' => 16, 'special_from' => null,
            'special_to' => null, 'active_coupon' => null,
        ], $attributes);
        $this->assertSame($expected, (new PublicProductPrice())->amount($product, Carbon::parse('2026-11-17 12:00:00', 'Europe/Zagreb')));
    }

    public static function prices(): array
    {
        return [
            'regular' => [['special' => null], 20.0],
            'public sale' => [[], 16.0],
            'coupon excluded' => [['active_coupon' => 'SECRET'], 20.0],
            'expired' => [['special_to' => '2026-11-16 23:59:59'], 20.0],
            'future' => [['special_from' => '2026-11-18 00:00:00'], 20.0],
            'starts now' => [['special_from' => '2026-11-17 12:00:00'], 16.0],
            'ends now' => [['special_to' => '2026-11-17 12:00:00'], 16.0],
            'legacy zero dates' => [['special_from' => '0000-00-00 00:00:00', 'special_to' => '0000-00-00 00:00:00'], 16.0],
        ];
    }
}
