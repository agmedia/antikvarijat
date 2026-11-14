<?php

namespace Tests\Feature;

use App\Support\CatalogFacetCache;
use App\Http\Controllers\Api\v2\FilterController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CatalogFacetCacheTest extends TestCase
{
    public function test_contextual_endpoints_reuse_queries_and_refresh_stock_counts_after_expiry(): void
    {
        config(['cache.default' => 'array']);
        Cache::flush();
        app()->setLocale('hr');
        foreach (['authors', 'publishers'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->increments('id');
                foreach (['title', 'title_en', 'slug', 'slug_en', 'url', 'url_en'] as $column) {
                    $table->string($column)->nullable();
                }
                $table->boolean('status')->default(true);
                $table->boolean('featured')->default(true);
            });
            DB::table($tableName)->insert(['id' => 1, 'title' => 'Test', 'title_en' => 'English', 'slug' => 'test', 'url' => 'test']);
        }
        Schema::create('products', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('author_id');
            $table->integer('publisher_id');
            $table->integer('quantity');
            $table->boolean('status');
        });
        DB::table('products')->insert([
            ['author_id' => 1, 'publisher_id' => 1, 'quantity' => 1, 'status' => 1],
            ['author_id' => 1, 'publisher_id' => 1, 'quantity' => 0, 'status' => 1],
        ]);

        $controller = app(FilterController::class);
        foreach (['authors', 'publishers'] as $method) {
            $request = Request::create('/api/v2/filter', 'POST', ['params' => ['locale' => 'hr']]);
            DB::enableQueryLog();
            DB::flushQueryLog();
            $first = $controller->$method($request)->getData(true);
            $queries = count(DB::getQueryLog());
            $this->assertGreaterThan(0, $queries);
            $this->assertSame(1, $first[0]['products_count']);
            $this->assertSame($first, $controller->$method($request)->getData(true));
            $this->assertCount($queries, DB::getQueryLog());
        }

        DB::table('products')->where('quantity', 1)->update(['quantity' => 0]);
        $this->assertSame(1, $controller->authors($request)->getData(true)[0]['products_count']);
        $this->travel(61)->seconds();
        $this->assertSame(0, $controller->authors($request)->getData(true)[0]['products_count']);
        $this->travelBack();
    }

    public function test_cache_reuses_identical_filters_and_separates_language_category_search_and_entity(): void
    {
        config(['cache.default' => 'array']);
        Cache::flush();
        app()->setLocale('hr');
        $cache = new CatalogFacetCache();
        $calls = 0;
        $resolve = function () use (&$calls) { return [++$calls]; };
        $this->assertSame([1], $cache->remember('authors', ['cat' => 1, 'search_author' => 'a'], $resolve));
        $this->assertSame([1], $cache->remember('authors', ['search_author' => 'a', 'cat' => 1], $resolve));
        $this->assertSame([2], $cache->remember('authors', ['cat' => 2, 'search_author' => 'a'], $resolve));
        $this->assertSame([3], $cache->remember('authors', ['cat' => 1, 'search_author' => 'b'], $resolve));
        $this->assertSame([4], $cache->remember('publishers', ['cat' => 1, 'search_author' => 'a'], $resolve));
        app()->setLocale('en');
        $this->assertSame([5], $cache->remember('authors', ['cat' => 1, 'search_author' => 'a'], $resolve));
        app()->setLocale('hr');
        $this->travel(61)->seconds();
        $this->assertSame([6], $cache->remember('authors', ['cat' => 1, 'search_author' => 'a'], $resolve));
        $this->travelBack();
    }
}
