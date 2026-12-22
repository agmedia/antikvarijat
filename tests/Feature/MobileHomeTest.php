<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class MobileHomeTest extends MobileCatalogueTestCase
{
    public function test_guest_sees_sellable_products_with_public_prices_and_images_without_storefront_links(): void
    {
        DB::table('product_actions')->insert(['id' => 1, 'coupon' => 'PRIVATE']);
        $this->book(1, ['special' => 12.5, 'special_to' => now()->addDay(), 'viewed' => 5]);
        $this->book(2, ['special' => 8, 'action_id' => 1]);
        $this->book(3, ['special' => 7, 'special_to' => now()->subDay(), 'author_id' => 0]);
        $this->book(4, ['status' => false]);
        $this->book(5, ['quantity' => 0]);
        $this->book(6, ['price' => 0]);
        $this->book(7, ['image' => null]);
        $this->book(8, ['url' => '']);

        $response = $this->getJson('/api/mobile/home')->assertOk();
        $this->assertSame([3, 2, 1], array_column($response->json('newest'), 'id'));
        $this->assertSame([1, 3, 2], array_column($response->json('featured'), 'id'));
        $this->assertSame([
            'id' => 1,
            'title' => 'Knjiga 1',
            'author' => 'Ivana Brlić-Mažuranić',
            'image' => 'https://covers.test/books/1.webp', 'webUrl' => 'https://www.antikvarijat-biblos.hr/knjige/roman/1',
            'price' => '12,50 €',
            'priceCents' => 1250,
            'oldPrice' => '20,00 €',
        ], $response->json('featured.0'));
        $this->assertSame('', $response->json('newest.0.author'));
        foreach ([0, 1] as $index) {
            $this->assertSame('20,00 €', $response->json("newest.$index.price"));
            $this->assertNull($response->json("newest.$index.oldPrice"));
        }
    }

    public function test_empty_and_large_catalogues_always_return_bounded_arrays(): void
    {
        $this->getJson('/api/mobile/home')->assertOk()->assertExactJson(['newest' => [], 'featured' => []]);
        foreach (range(1, 15) as $id) {
            $this->book($id, ['viewed' => 16 - $id]);
        }
        $response = $this->getJson('/api/mobile/home?limit=999')->assertOk();
        $this->assertSame(range(15, 4), array_column($response->json('newest'), 'id'));
        $this->assertSame(range(1, 12), array_column($response->json('featured'), 'id'));
    }
}
