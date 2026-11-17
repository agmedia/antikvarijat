<?php

namespace Tests\Feature;

use App\Http\Controllers\Front\PriceListController;
use App\Http\Controllers\Front\CatalogRouteController;
use App\Http\Controllers\Api\v2\FilterController;
use App\Models\Front\Catalog\Product;
use App\Services\ProductRecommendationService;
use App\Services\PriceLists\PriceListService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PriceListsTest extends TestCase
{
    private string $directory;

    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';
        // RateLimiter is resolved during provider boot, before setUp runs.
        $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) {
            $app['config']->set('cache.default', 'array');
        });
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/biblos-price-lists-test-' . bin2hex(random_bytes(8));
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'price_lists.enabled' => true,
            'price_lists.directory' => $this->directory,
            'price_lists.batch_size' => 2,
            'price_lists.max_batches' => 20,
            'price_lists.cron_token' => str_repeat('test-key', 8),
            'database_capacity.guard.enabled' => false,
        ]);
        DB::purge('sqlite');
        Cache::flush();
        Cache::forever('currency_main', (object) ['code' => 'EUR', 'value' => 0.5]);
        Carbon::setTestNow(Carbon::parse('2026-11-17 12:00:00', 'Europe/Zagreb'));
        app()->setLocale('hr');

        Schema::create('products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name')->default('Knjiga');
            $table->string('sku')->default('SKU');
            $table->string('ean')->nullable();
            $table->string('isbn')->nullable();
            $table->string('url')->default('knjige/knjiga');
            $table->decimal('price', 15, 4)->default(20);
            $table->decimal('special', 15, 4)->nullable();
            $table->dateTime('special_from')->nullable();
            $table->dateTime('special_to')->nullable();
            $table->integer('quantity')->default(1);
            $table->boolean('status')->default(true);
            $table->unsignedBigInteger('action_id')->nullable();
            $table->unsignedBigInteger('publisher_id')->default(1);
        });
        Schema::create('product_actions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->boolean('status')->default(true);
            $table->string('coupon')->nullable();
        });
        Schema::create('publishers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('title');
        });
        DB::table('publishers')->insert(['id' => 1, 'title' => 'Nakladnik & sinovi']);
        require_once database_path('migrations/2026_11_17_100000_create_price_lists.php');
        (new \CreatePriceLists())->up();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->directory);
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    public function test_multiple_batches_publish_valid_xml_and_only_one_immutable_file_per_day(): void
    {
        for ($id = 1; $id <= 11; $id++) {
            $this->product($id, ['name' => "Čarobna <knjiga> & priča\x01", 'quantity' => $id === 1 ? 0 : 1]);
        }
        $this->product(12, ['status' => false]);
        $this->product(13, ['price' => 0]);
        $service = app(PriceListService::class);
        $this->assertSame('published', $service->tick()['status']);
        $publication = DB::table('price_list_publications')->first();
        $this->assertSame(11, (int) $publication->product_count);
        $xml = simplexml_load_file($service->path($publication));
        $this->assertCount(11, $xml->proizvodi->proizvod);
        $this->assertSame('Čarobna <knjiga> & priča', (string) $xml->proizvodi->proizvod[0]->naziv);
        $this->assertSame('Nakladnik & sinovi', (string) $xml->proizvodi->proizvod[0]->nakladnik);
        $this->assertSame('ne', (string) $xml->proizvodi->proizvod[0]->dostupno);
        $this->assertSame('10.00', (string) $xml->proizvodi->proizvod[0]->cijena);
        $this->assertSame('2026-11-16', (string) $xml->proizvodi->proizvod[0]->datum_sidrene_cijene);
        $this->assertSame($publication->sha256, hash_file('sha256', $service->path($publication)));

        DB::table('products')->update(['price' => 80]);
        $this->assertSame('published', $service->tick()['status']);
        $this->assertSame(1, DB::table('price_list_publications')->count());
        $this->assertSame($publication->sha256, hash_file('sha256', $service->path($publication)));
    }

    public function test_next_day_changes_current_prices_but_preserves_baseline_and_dates_new_products_honestly(): void
    {
        $this->product(1, ['special' => 16, 'special_to' => '2026-11-17 23:59:59']);
        $service = app(PriceListService::class);
        $service->tick();
        $anchor = DB::table('product_anchor_prices')->where('product_id', 1)->first();
        Carbon::setTestNow(Carbon::parse('2026-11-18 02:05:00', 'Europe/Zagreb'));
        DB::table('products')->where('id', 1)->update(['price' => 30]);
        $this->product(2, ['price' => 40]);
        $service->tick();
        $this->assertEquals($anchor, DB::table('product_anchor_prices')->where('product_id', 1)->first());
        $this->assertSame('2026-11-18', DB::table('product_anchor_prices')->where('product_id', 2)->value('reference_date'));
        $publication = DB::table('price_list_publications')->where('publication_date', '2026-11-18')->first();
        $xml = simplexml_load_file($service->path($publication));
        $this->assertSame('15.00', (string) $xml->proizvodi->proizvod[0]->cijena);
        $this->assertSame('8.00', (string) $xml->proizvodi->proizvod[0]->sidrena_cijena);
    }

    public function test_resume_discards_uncommitted_tail_without_duplicating_products(): void
    {
        for ($id = 1; $id <= 5; $id++) {
            $this->product($id);
        }
        $service = app(PriceListService::class);
        $service->tick(true);
        config(['price_lists.max_batches' => 1]);
        $this->assertSame('processing', $service->tick()['status']);
        $publication = DB::table('price_list_publications')->first();
        $path = $service->path($publication);
        $this->assertFileDoesNotExist($path);
        $this->assertSame(0, $service->visiblePublications()->count());
        file_put_contents($path . '.part', '<proizvod>uncommitted', FILE_APPEND);
        config(['price_lists.max_batches' => 20]);
        $this->assertSame('published', $service->tick()['status']);
        $xml = simplexml_load_file($path);
        $this->assertCount(5, $xml->proizvodi->proizvod);
        $this->assertSame(['1', '2', '3', '4', '5'], array_map('strval', $xml->xpath('//proizvod/id')));
    }

    public function test_resume_finalizes_a_file_renamed_before_database_commit(): void
    {
        $this->product(1);
        $service = app(PriceListService::class);
        $service->tick();
        $publication = DB::table('price_list_publications')->first();
        DB::table('price_list_publications')->where('id', $publication->id)->update([
            'status' => 'processing', 'published_at' => null, 'sha256' => null,
            'bytes_written' => $publication->bytes_written - strlen("</proizvodi>\n</cjenik>\n"),
        ]);
        $this->assertSame('published', $service->tick()['status']);
        $this->assertSame($publication->sha256, DB::table('price_list_publications')->value('sha256'));
    }

    public function test_worker_lock_prevents_overlapping_runs(): void
    {
        mkdir($this->directory, 0750, true);
        $handle = fopen($this->directory . '/worker.lock', 'c');
        flock($handle, LOCK_EX);
        try {
            $this->assertSame(['status' => 'busy'], app(PriceListService::class)->tick());
            $this->assertSame(0, DB::table('price_list_baselines')->count());
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function test_initialization_is_resumable_and_never_overwrites_captured_anchors(): void
    {
        for ($id = 1; $id <= 5; $id++) {
            $this->product($id);
        }
        config(['price_lists.max_batches' => 1]);
        $service = app(PriceListService::class);
        $this->assertSame('initializing', $service->tick(true)['status']);
        $this->assertSame(2, DB::table('product_anchor_prices')->count());
        DB::table('products')->where('id', '<=', 2)->update(['price' => 90]);
        $this->assertSame('initializing', $service->tick(true)['status']);
        $this->assertSame('initialized', $service->tick(true)['status']);
        $this->assertSame(5, DB::table('product_anchor_prices')->count());
        $this->assertSame(10.0, (float) DB::table('product_anchor_prices')->where('product_id', 1)->value('price'));
        $this->assertSame(0, DB::table('price_list_publications')->count());
    }

    public function test_http_cron_requires_header_and_is_independent_of_storefront_api_quota(): void
    {
        $this->product(1);
        $this->postJson('/api/cron/price-lists')->assertForbidden();
        $this->postJson('/api/cron/price-lists?token=' . config('price_lists.cron_token'))->assertForbidden();
        $this->postJson('/api/cron/price-lists', [], ['X-Price-List-Key' => config('price_lists.cron_token')])
            ->assertOk()->assertJson(['status' => 'published']);
        $route = app('router')->getRoutes()->getByName('api.price-lists.cron');
        $this->assertNotContains('Illuminate\\Routing\\Middleware\\ThrottleRequests:api', app('router')->gatherRouteMiddleware($route));
    }

    public function test_disabled_feature_does_not_expose_routes_or_query_anchor_table(): void
    {
        config(['price_lists.enabled' => false]);
        $this->postJson('/api/cron/price-lists')->assertNotFound();
        $this->getJson('/cjenici')->assertNotFound();
        $this->getJson('/cjenici/2026-11-17.xml')->assertNotFound();
        $this->product(1);
        Schema::drop('product_anchor_prices');
        $this->assertNull(Product::first()->anchor_price_text);
    }

    public function test_download_only_serves_complete_published_xml_without_reading_products(): void
    {
        $this->product(1);
        app(PriceListService::class)->tick();
        DB::enableQueryLog();
        $response = $this->get('/cjenici/2026-11-17.xml');
        $response->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertCount(0, array_filter(DB::getQueryLog(), fn ($query) => strpos($query['query'], '"products"') !== false));
        DB::disableQueryLog();
        $this->getJson('/cjenici/2026-11-18.xml')->assertNotFound();
        DB::table('price_list_publications')->update(['status' => 'processing']);
        $this->getJson('/cjenici/2026-11-17.xml')->assertNotFound();
    }

    public function test_anchor_prices_are_preloaded_in_one_query_for_the_whole_collection(): void
    {
        for ($id = 1; $id <= 20; $id++) {
            $this->product($id);
        }
        app(PriceListService::class)->tick(true);
        DB::enableQueryLog();
        $products = Product::all();
        foreach ($products as $product) {
            $this->assertSame('Cijena na 16.11.2026.: 10,00 €', $product->anchor_price_text);
        }
        $this->assertCount(2, DB::getQueryLog());
        app()->setLocale('en');
        $this->assertSame('Price on 16.11.2026.: 10,00 €', $products->first()->anchor_price_text);
        DB::disableQueryLog();
    }

    public function test_daily_generation_waits_until_two_am_and_prunes_only_expired_xml(): void
    {
        $this->product(1);
        $service = app(PriceListService::class);
        $service->tick();
        $old = DB::table('price_list_publications')->first();
        Carbon::setTestNow(Carbon::parse('2026-12-17 01:59:00', 'Europe/Zagreb'));
        $this->assertSame('waiting', $service->tick()['status']);
        $this->assertFileExists($service->path($old));
        Carbon::setTestNow(Carbon::parse('2026-12-17 02:00:00', 'Europe/Zagreb'));
        $this->assertSame('published', $service->tick()['status']);
        $this->assertFileDoesNotExist($service->path($old));
        $this->assertSame(1, DB::table('price_list_publications')->count());
        $this->assertSame(1, DB::table('product_anchor_prices')->count());
        $view = app(PriceListController::class)->index($service);
        $this->assertSame('front.price-lists', $view->name());
        $this->assertCount(1, $view->getData()['publications']);
    }

    public function test_missing_checkpoint_fails_visibly_and_never_publishes_partial_xml(): void
    {
        $this->product(1);
        $this->product(2);
        $service = app(PriceListService::class);
        $service->tick(true);
        config(['price_lists.max_batches' => 1]);
        $service->tick();
        $publication = DB::table('price_list_publications')->first();
        unlink($service->path($publication) . '.part');
        $this->postJson('/api/cron/price-lists', [], ['X-Price-List-Key' => config('price_lists.cron_token')])
            ->assertStatus(500)->assertJson(['status' => 'failed']);
        $this->assertSame(0, $service->visiblePublications()->count());
    }

    public function test_large_catalogue_uses_bounded_index_batches(): void
    {
        config(['price_lists.batch_size' => 500]);
        foreach (array_chunk(range(1, 1201), 500) as $ids) {
            DB::table('products')->insert(array_map(fn ($id) => ['id' => $id], $ids));
        }
        DB::enableQueryLog();
        $service = app(PriceListService::class);
        $this->assertSame('published', $service->tick()['status']);
        $productQueries = array_filter(DB::getQueryLog(), fn ($query) => strpos($query['query'], '"products" as "p"') !== false);
        $this->assertCount(6, $productQueries);
        foreach ($productQueries as $query) {
            $this->assertStringContainsString('limit 500', $query['query']);
            $this->assertStringNotContainsString('offset', $query['query']);
        }
        DB::disableQueryLog();
        $publication = DB::table('price_list_publications')->first();
        $this->assertSame(1201, (int) $publication->product_count);
        $this->assertCount(1201, simplexml_load_file($service->path($publication))->proizvodi->proizvod);
    }

    public function test_cli_initialization_finishes_all_passes_before_activation(): void
    {
        config(['price_lists.enabled' => false, 'price_lists.max_batches' => 1]);
        $this->product(1);
        $this->product(2);
        $this->product(3);
        $this->artisan('price-lists:generate', ['--initialize-only' => true, '--until-complete' => true])->assertExitCode(0);
        $this->assertNotNull(DB::table('price_list_baselines')->value('completed_at'));
        $this->assertSame(3, DB::table('product_anchor_prices')->count());
        $this->assertSame(0, DB::table('price_list_publications')->count());
    }

    public function test_coupon_only_discount_is_excluded_from_baseline_and_xml(): void
    {
        DB::table('product_actions')->insert(['id' => 1, 'coupon' => 'COUPON', 'status' => true]);
        $this->product(1, ['special' => 12, 'action_id' => 1]);
        $service = app(PriceListService::class);
        $service->tick();
        $publication = DB::table('price_list_publications')->first();
        $product = simplexml_load_file($service->path($publication))->proizvodi->proizvod[0];
        $this->assertSame('10.00', (string) $product->cijena);
        $this->assertSame('10.00', (string) $product->sidrena_cijena);
    }

    /** @dataProvider catalogueLocales */
    public function test_initial_and_filtered_catalogue_payloads_include_anchor_prices(string $locale, bool $enabled): void
    {
        config(['settings.pagination.front' => 2]);
        app()->setLocale($locale);
        Cache::forever('currency_main', (object) [
            'code' => 'EUR', 'value' => 1, 'decimal_places' => 2,
            'symbol_left' => '', 'symbol_right' => '€',
        ]);
        Cache::forever('currency_secondary', false);
        $this->mock(ProductRecommendationService::class, function ($mock) {
            $mock->shouldReceive('salesBadgeTypes')->andReturn(collect());
        });
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('author_id')->nullable();
            foreach (['name_en', 'slug', 'slug_en', 'url_en', 'category_string', 'image'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('authors', function (Blueprint $table) {
            $table->id();
            foreach (['title', 'title_en', 'slug', 'slug_en', 'url', 'url_en'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::table('publishers', function (Blueprint $table) {
            foreach (['title_en', 'slug', 'slug_en', 'url', 'url_en'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('parent_id')->default(0);
            foreach (['title', 'title_en', 'group', 'slug', 'slug_en'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::create('product_category', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
        });
        Schema::create('product_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('status');
            $table->unsignedTinyInteger('rating');
        });
        DB::table('categories')->insert([
            'id' => 1, 'title' => 'Knjige', 'slug' => 'knjige', 'group' => 'Knjige',
        ]);
        foreach (range(1, 3) as $id) {
            $this->product($id, ['price' => 20 + $id]);
        }
        app(PriceListService::class)->tick(true);
        $this->product(4, ['price' => 40]); // Not captured yet: never invent an anchor.
        DB::table('products')->where('id', 3)->update(['price' => 35]);
        foreach (range(1, 4) as $id) {
            DB::table('product_category')->insert(['product_id' => $id, 'category_id' => 1]);
        }
        config(['price_lists.enabled' => $enabled]);
        $expectedPrefix = $locale === 'en' ? 'Price on ' : 'Cijena na ';
        $controller = app(CatalogRouteController::class);
        $resolve = new \ReflectionMethod($controller, 'resolveInitialProductsPaginator');
        $resolve->setAccessible(true);
        $map = new \ReflectionMethod($controller, 'mapProductsPaginator');
        $map->setAccessible(true);
        DB::enableQueryLog();
        $paginator = $resolve->invoke($controller, new Request(['sort' => 'price_up']), 'Knjige');
        $initial = $map->invoke($controller, $paginator);
        $this->assertSame([1, 2], array_column($initial['data'], 'id'));
        $this->assertSame($enabled ? $expectedPrefix . '16.11.2026.: 21,00 €' : null, $initial['data'][0]['anchor_price_text']);
        $this->assertSame($enabled ? $expectedPrefix . '16.11.2026.: 22,00 €' : null, $initial['data'][1]['anchor_price_text']);
        $this->assertCount($enabled ? 1 : 0, array_filter(DB::getQueryLog(), fn ($query) => strpos($query['query'], 'from "product_anchor_prices"') !== false));
        DB::flushQueryLog();

        app()->setLocale('hr');
        $response = app(FilterController::class)->products(new Request([
            'page' => 2,
            'params' => ['cat' => 1, 'sort' => 'price_up', 'locale' => $locale],
        ]), app(ProductRecommendationService::class))->getData(true);
        $this->assertSame([3, 4], array_column($response['data'], 'id'));
        $this->assertSame($enabled ? $expectedPrefix . '16.11.2026.: 23,00 €' : null, $response['data'][0]['anchor_price_text']);
        $this->assertSame('35.00', $response['data'][0]['main_price']);
        $this->assertArrayHasKey('anchor_price_text', $response['data'][1]);
        $this->assertNull($response['data'][1]['anchor_price_text']);
        $this->assertCount($enabled ? 1 : 0, array_filter(DB::getQueryLog(), fn ($query) => strpos($query['query'], 'from "product_anchor_prices"') !== false));
        DB::disableQueryLog();
    }

    public static function catalogueLocales(): array
    {
        return [['hr', true], ['en', true], ['hr', false]];
    }

    private function product(int $id, array $attributes = []): void
    {
        DB::table('products')->insert(array_merge(['id' => $id], $attributes));
    }
}
