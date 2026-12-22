<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileCategoryTest extends MobileTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'mobile_category_test',
            'database.connections.mobile_category_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'price_lists.enabled' => false,
        ]);
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('group')->default('Knjige');
            $table->string('title');
            $table->string('slug')->nullable();
            $table->unsignedBigInteger('parent_id')->default(0);
            $table->boolean('status')->default(true);
        });
    }

    public function test_returns_the_croatian_public_navigation_with_stable_catalogue_paths(): void
    {
        $categories = DB::table('categories');
        $categories->insert(['title' => 'Vedute', 'slug' => 'vedute', 'group' => 'Zemljovidi i vedute']);
        $categories->insert(['title' => 'Povijest', 'slug' => 'povijest']);
        $categories->insert(['title' => 'Hrvatska RARA', 'slug' => 'hrvatska-rara']);
        $categories->insert(['title' => 'Privatno', 'slug' => 'privatno', 'group' => 'Interno']);
        $categories->insert(['title' => 'Skriveno', 'slug' => 'skriveno', 'status' => false]);
        $categories->insert(['title' => 'Svjetska', 'slug' => 'svjetska', 'parent_id' => 2]);
        $categories->insert(['title' => 'Hrvatska', 'slug' => 'hrvatska', 'parent_id' => 2]);
        $categories->insert(['title' => 'Zagreb', 'slug' => 'zagreb', 'parent_id' => 1, 'group' => 'Zemljovidi i vedute']);
        $categories->insert(['title' => 'Bez putanje', 'slug' => null]);
        $categories->insert(['title' => 'Nevaljana putanja', 'slug' => 'https://example.test/']);
        $categories->insert(['title' => ' ', 'slug' => 'bez-naslova']);

        DB::enableQueryLog();
        $this->getJson('/api/mobile/categories')->assertOk()->assertExactJson([
            'categories' => [
                ['title' => 'Hrvatska RARA', 'path' => 'knjige/hrvatska-rara'],
                ['title' => 'Povijest', 'path' => 'knjige/povijest', 'children' => [
                    ['title' => 'Hrvatska', 'path' => 'knjige/povijest/hrvatska'],
                    ['title' => 'Svjetska', 'path' => 'knjige/povijest/svjetska'],
                ]],
                ['title' => 'Vedute', 'path' => 'zemljovidi-i-vedute/vedute', 'children' => [
                    ['title' => 'Zagreb', 'path' => 'zemljovidi-i-vedute/vedute/zagreb'],
                ]],
            ],
        ]);
        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_stale_children_cannot_leak_across_groups_or_under_inactive_parents(): void
    {
        $categories = DB::table('categories');
        $categories->insert(['id' => 1, 'title' => 'Povijest', 'slug' => 'povijest']);
        $categories->insert(['id' => 2, 'title' => 'Skriveno', 'slug' => 'skriveno', 'status' => false]);
        $categories->insert(['id' => 3, 'title' => 'Hrvatska', 'slug' => 'hrvatska', 'parent_id' => 1]);
        $categories->insert(['title' => 'Kopija', 'slug' => 'hrvatska', 'parent_id' => 1]);
        $categories->insert(['title' => 'Neaktivna', 'slug' => 'neaktivna', 'parent_id' => 1, 'status' => false]);
        $categories->insert(['title' => 'Karta', 'slug' => 'karta', 'parent_id' => 1, 'group' => 'Zemljovidi i vedute']);
        $categories->insert(['title' => 'Nevaljana', 'slug' => 'a/b', 'parent_id' => 1]);
        $categories->insert(['title' => 'Preduga', 'slug' => str_repeat('a', 250), 'parent_id' => 1]);
        $categories->insert(['title' => 'Skrivena', 'slug' => 'skrivena', 'parent_id' => 2]);
        $categories->insert(['title' => 'Unuka', 'slug' => 'unuka', 'parent_id' => 3]);
        $categories->insert(['title' => 'Bez roditelja', 'slug' => 'bez-roditelja', 'parent_id' => 999]);

        $this->getJson('/api/mobile/categories')->assertOk()->assertExactJson([
            'categories' => [
                ['title' => 'Povijest', 'path' => 'knjige/povijest', 'children' => [
                    ['title' => 'Hrvatska', 'path' => 'knjige/povijest/hrvatska'],
                ]],
            ],
        ]);
    }

    public function test_language_changes_titles_but_never_paths_or_the_other_language_cache(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->string('title_en');
            $table->string('slug_en');
        });
        DB::table('categories')->insert(['title' => 'Povijest', 'title_en' => 'History', 'slug' => 'povijest', 'slug_en' => 'history']);
        foreach (['hr', 'en', 'hr', 'en'] as $lang) {
            $this->getJson('/api/mobile/categories', ['Accept-Language' => $lang])
                ->assertHeader('Content-Language', $lang)->assertJsonPath('categories.0.path', 'knjige/povijest')
                ->assertJsonPath('categories.0.title', $lang === 'hr' ? 'Povijest' : 'History');
        }
    }

    public function test_empty_menu_is_an_array(): void
    {
        $this->getJson('/api/mobile/categories')->assertOk()->assertExactJson(['categories' => []]);
    }
}
