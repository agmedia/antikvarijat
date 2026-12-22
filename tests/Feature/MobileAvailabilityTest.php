<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileAvailabilityTest extends MobileCatalogueTestCase
{
    public function test_batched_results_are_public_unique_and_ordered_like_the_cart(): void
    {
        $this->book(1, ['quantity' => 3]);
        $this->book(2, ['quantity' => 0]);
        $this->book(3, ['status' => false]);
        $this->book(4, ['price' => 0]);
        $this->book(5, ['price' => 35, 'special' => 12.95]);
        $this->book(6, ['image' => null]);
        $this->book(7);

        $response = $this->getJson('/api/mobile/availability?ids=5,1,1,2,3,4,6,999')->assertOk();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame([5, 1], array_column(array_column($response->json('items'), 'book'), 'id'));
        $this->assertSame([1, 3], array_column($response->json('items'), 'quantity'));
        $this->assertSame(1295, $response->json('items.0.book.priceCents'));
        $this->assertSame('35,00 €', $response->json('items.0.book.oldPrice'));
        $this->getJson('/api/mobile/availability?ids=2,3,999')->assertOk()->assertExactJson(['items' => []]);
    }

    public function test_current_prices_and_cents_use_the_same_currency_conversion_and_rounding(): void
    {
        Cache::forever('currency_main', (object) [
            'code' => 'EUR', 'value' => 0.5, 'decimal_places' => 2,
            'symbol_left' => '', 'symbol_right' => '€',
        ]);
        DB::table('product_actions')->insert(['id' => 1, 'coupon' => 'PRIVATE']);
        $this->book(1, ['price' => 2469.13, 'special' => 8, 'action_id' => 1]);
        $this->book(2, ['price' => 30, 'special' => 16.37]);

        $items = $this->getJson('/api/mobile/availability?ids=1,2')->assertOk()->json('items');
        $this->assertSame('1.234,57 €', $items[0]['book']['price']);
        $this->assertSame(123457, $items[0]['book']['priceCents']);
        $this->assertNull($items[0]['book']['oldPrice']);
        $this->assertSame('8,19 €', $items[1]['book']['price']);
        $this->assertSame(819, $items[1]['book']['priceCents']);
    }

    public function test_up_to_sixty_ids_can_be_refreshed_in_one_read_only_batch(): void
    {
        Schema::create('orders', fn ($table) => $table->id());
        (require database_path('migrations/2026_12_22_110000_create_checkout_reservations.php'))->up();
        foreach (range(1, 60) as $id) {
            $this->book($id, ['quantity' => 3]);
            DB::table('checkout_reservations')->insert([
                'order_id' => 10, 'product_id' => $id, 'quantity' => 2, 'expires_at' => now()->addMinute(),
            ]);
        }
        DB::enableQueryLog();
        $response = $this->getJson('/api/mobile/availability?ids=' . implode(',', range(1, 60)))
            ->assertOk()->assertJsonCount(60, 'items');
        $this->assertSame(array_fill(0, 60, 1), array_column($response->json('items'), 'quantity'));
        $queries = DB::getQueryLog();
        // Three catalogue reads plus a schema check and one reservation lookup.
        $this->assertLessThanOrEqual(5, count($queries));
        $this->assertCount(1, array_filter($queries, fn ($query) => str_contains($query['query'], 'from "checkout_reservations"')));
        $this->assertCount(1, array_filter($queries, fn ($query) => str_contains($query['query'], 'from "products"')));
        foreach ($queries as $query) {
            $this->assertStringStartsWith('select ', strtolower($query['query']));
        }
    }

    public function test_invalid_input_returns_json_without_a_web_redirect(): void
    {
        foreach (['', 'ids=', 'ids[]=1', 'ids=-1', 'ids=0', 'ids=1,,2', 'ids=1,x',
            'ids=9999999999999999999', 'ids=' . implode(',', range(1, 61))] as $input) {
            $this->get('/api/mobile/availability?' . $input)
                ->assertStatus(422)->assertJsonStructure(['message']);
        }
    }
}
