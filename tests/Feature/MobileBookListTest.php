<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileBookListTest extends MobileCatalogueTestCase
{
    public function test_legacy_schema_without_isbn_still_supports_sku_relevance_and_price_filters(): void
    {
        DB::statement('ALTER TABLE products DROP COLUMN isbn');
        $this->book(1, ['sku' => '123456']);
        $this->book(2, ['name' => 'Druga knjiga']);
        $this->assertSame([1], $this->ids(['q' => '123456', 'sort' => 'relevance', 'maxPrice' => 2000]));
        $this->assertSame([2], $this->ids(['q' => 'Druga', 'sort' => 'relevance', 'maxPrice' => 2000]));
    }

    public function test_english_editorial_title_matches_saved_searches_and_ranks_first(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->string('name_en')->nullable());
        $this->book(1, ['name' => 'Naslov', 'name_en' => 'Stories']);
        $this->book(2, ['name' => 'Stories and more']);
        $params = ['q' => 'stories', 'sort' => 'relevance', 'maxPrice' => 2000];
        $this->assertSame([1, 2], $this->ids($params));
        $this->getJson('/api/mobile/books?'.http_build_query($params), ['Accept-Language' => 'en'])
            ->assertOk()->assertJsonPath('books.0.id', 1)->assertJsonPath('books.0.title', 'Stories');
    }

    public function test_relevance_prioritizes_isbn_then_exact_and_prefix_titles_with_price_filters(): void
    {
        $this->book(1, ['name' => 'Naslov', 'isbn' => '978-1234567890']);
        $this->book(2, ['name' => '9781234567890']);
        $this->book(3, ['name' => 'Naslov u nastavcima']);
        $this->book(4, ['name' => 'Drugi naslov']);
        $this->assertSame([1, 2], $this->ids(['q' => '9781234567890', 'sort' => 'relevance']));
        $this->assertSame([1, 3, 4], $this->ids(['q' => 'naslov', 'sort' => 'relevance', 'maxPrice' => 2000]));
        $this->assertSame([4, 3, 1], $this->ids(['q' => 'naslov', 'sort' => 'newest']));
    }

    public function test_search_combines_croatian_titles_authors_and_identifiers_without_sql_wildcards(): void
    {
        $this->book(1, ['name' => 'Čudnovate zgode šegrta Hlapića', 'isbn' => '978-953-12-1234-5']);
        $this->book(2, ['name' => 'Priče iz davnine', 'sku' => '123456']);
        $this->book(3, ['name' => 'Đurđica i 50% sreće', 'author_id' => 0]);
        $this->book(4, ['name' => 'Čudnovate zgode', 'quantity' => 0]);

        $this->assertSame([1], $this->ids(['q' => 'mazuranic CUDNOVATE šegrta']));
        $this->assertSame([2, 1], $this->ids(['q' => 'Brlić Ivana']));
        $this->assertSame([3], $this->ids(['q' => 'djurdjica']));
        $this->assertSame([3], $this->ids(['q' => '%']));
        $this->assertSame([], $this->ids(['q' => '_']));
        $this->assertSame([1], $this->ids(['q' => '978 953 12 1234 5']));
        $this->assertSame([2], $this->ids(['q' => '123456']));
    }

    public function test_category_paths_do_not_mix_groups_or_subcategories_or_repeat_items(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('parent_id');
            $table->string('group');
            $table->string('slug');
            $table->string('title')->default('Kategorija');
            $table->boolean('status')->default(true);
        });
        Schema::create('product_category', function (Blueprint $table) {
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('category_id');
        });
        DB::table('categories')->insert([
            ['id' => 1, 'parent_id' => 0, 'group' => 'Knjige', 'slug' => 'povijest'],
            ['id' => 2, 'parent_id' => 1, 'group' => 'Knjige', 'slug' => 'hrvatska'],
            ['id' => 3, 'parent_id' => 0, 'group' => 'Zemljovidi i vedute', 'slug' => 'hrvatska'],
        ]);
        foreach (range(1, 3) as $id) {
            $this->book($id);
            DB::table('product_category')->insert(['product_id' => $id, 'category_id' => $id]);
        }
        DB::table('product_category')->insert(['product_id' => 2, 'category_id' => 1]);

        $this->assertSame([2, 1], $this->ids(['category' => 'knjige']));
        $this->assertSame([2, 1], $this->ids(['category' => '/knjige/povijest/']));
        $this->assertSame([2], $this->ids(['category' => 'knjige/povijest/hrvatska', 'q' => 'Knjiga']));
        $this->assertSame([3], $this->ids(['category' => 'zemljovidi-i-vedute']));
        $this->assertSame([], $this->ids(['category' => 'zemljovidi-i-vedute/povijest']));
    }

    public function test_sale_only_returns_current_public_discounts(): void
    {
        DB::table('product_actions')->insert(['id' => 1, 'coupon' => 'PRIVATE']);
        $this->book(1, ['special' => 10.25]);
        $this->book(2, ['special' => 10, 'action_id' => 1]);
        $this->book(3, ['special' => 10, 'special_to' => now()->subHour()]);
        $this->book(4, ['special' => 10, 'special_from' => now()->addHour()]);
        $this->book(5, ['special' => 25]);
        $this->book(6, ['special' => 10, 'status' => false]);

        $response = $this->getJson('/api/mobile/books?category=snizenja')->assertOk();
        $this->assertSame([1], array_column($response->json('books'), 'id'));
        $this->assertSame(1025, $response->json('books.0.priceCents'));
    }

    public function test_paging_uses_a_stable_sort_and_reports_more_pages(): void
    {
        foreach (range(1, 22) as $id) {
            $this->book($id, ['viewed' => 25 - $id]);
        }
        $first = $this->getJson('/api/mobile/books?sort=popular')->assertOk();
        $this->assertTrue($first->json('hasMore'));
        $this->assertSame(range(1, 20), array_column($first->json('books'), 'id'));
        $second = $this->getJson('/api/mobile/books?sort=popular&page=2')->assertOk();
        $this->assertFalse($second->json('hasMore'));
        $this->assertSame([21, 22], array_column($second->json('books'), 'id'));
        $this->assertSame([2, 1], $this->ids(['sort' => 'newest', 'page' => 2]));
        $this->getJson('/api/mobile/books?page=0&sort=invalid&q[]=test')
            ->assertStatus(422)->assertJsonValidationErrors(['page', 'sort', 'q']);
    }

    public function test_price_sort_and_bounds_follow_the_actual_cards_and_ignore_non_public_offers(): void
    {
        DB::table('product_actions')->insert(['id' => 1, 'coupon' => 'PRIVATE']);
        $this->book(1, ['price' => 15, 'special' => 7.25]);
        $this->book(2, ['price' => 10, 'special' => 3, 'action_id' => 1]);
        $this->book(3, ['price' => 8, 'special' => 1, 'special_to' => now()->subMinute()]);
        $this->book(4, ['price' => 12, 'special' => 4, 'special_from' => now()->addMinute()]);
        $this->book(5, ['price' => 8, 'special' => 22]);
        $this->book(6, ['price' => 50, 'special' => 6.49, 'special_to' => '0000-00-00 00:00:00']);
        $this->book(7, ['price' => 8, 'special' => 7.9999]);
        $this->book(8, ['price' => 1, 'quantity' => 0]);

        $this->assertSame([6, 1, 7, 5, 3, 2, 4], $this->ids(['sort' => 'priceAsc']));
        $this->assertSame([4, 2, 7, 5, 3, 1, 6], $this->ids(['sort' => 'priceDesc']));
        $this->assertSame([7, 5, 3, 1], $this->ids(['minPrice' => 725, 'maxPrice' => 800]));
        $this->assertSame([4, 2], $this->ids(['minPrice' => 801]));
        $this->assertSame([], $this->ids(['maxPrice' => 0]));
        $this->assertSame([6, 1], $this->ids(['category' => 'snizenja', 'sort' => 'priceAsc']));
    }

    public function test_cent_boundaries_match_displayed_prices_after_conversion_and_rounding(): void
    {
        Cache::forever('currency_main', (object) [
            'code' => 'EUR', 'value' => 0.5, 'decimal_places' => 2,
            'symbol_left' => '', 'symbol_right' => '€',
        ]);
        $this->book(1, ['price' => 2469.13]);
        $this->book(2, ['price' => 30, 'special' => 16.37]);
        $this->book(3, ['price' => 40.01]);
        $this->book(4, ['price' => 40, 'special' => 25.99]);
        $this->book(5, ['price' => 2.01]);
        $this->book(6, ['price' => 20, 'special' => 0.001]);
        $cards = $this->getJson('/api/mobile/books')->assertOk()->json('books');
        foreach ($cards as $card) {
            $cents = $card['priceCents'];
            $this->assertSame([$card['id']], $this->ids(['minPrice' => $cents, 'maxPrice' => $cents]));
        }
    }

    public function test_year_bounds_are_inclusive_and_combine_with_search_and_prices(): void
    {
        $this->book(1, ['year' => '1990', 'price' => 10]);
        $this->book(2, ['year' => '1991', 'price' => 8]);
        $this->book(3, ['year' => '1992', 'price' => 20, 'special' => 6]);
        $this->book(4, ['year' => '199?']);
        $this->book(5);

        $this->assertSame([1], $this->ids(['yearTo' => 1990]));
        $this->assertSame([3, 2], $this->ids(['yearFrom' => 1991]));
        $this->assertSame([3, 2], $this->ids([
            'q' => 'knjiga', 'yearFrom' => 1990, 'yearTo' => 1992, 'sort' => 'priceAsc', 'maxPrice' => 800,
        ]));
    }

    public function test_invalid_or_reversed_ranges_are_rejected(): void
    {
        $this->getJson('/api/mobile/books?minPrice=-1&maxPrice=100000001&yearFrom=999&yearTo=' . (now()->year + 1))
            ->assertStatus(422)->assertJsonValidationErrors(['minPrice', 'maxPrice', 'yearFrom', 'yearTo']);
        $this->getJson('/api/mobile/books?minPrice=200&maxPrice=199&yearFrom=1991&yearTo=1990')
            ->assertStatus(422)->assertJsonValidationErrors(['maxPrice', 'yearTo']);
    }

    private function ids(array $params): array
    {
        $response = $this->getJson('/api/mobile/books?' . http_build_query($params))->assertOk();

        return array_column($response->json('books'), 'id');
    }
}
