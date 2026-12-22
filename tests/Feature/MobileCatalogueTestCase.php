<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class MobileCatalogueTestCase extends MobileTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'mobile_test',
            'database.connections.mobile_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'price_lists.enabled' => false,
            'settings.images_domain' => 'https://covers.test/',
        ]);
        Cache::forever('currency_main', (object) [
            'code' => 'EUR', 'value' => 1, 'decimal_places' => 2,
            'symbol_left' => '', 'symbol_right' => '€',
        ]);
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('url');
            $table->string('image')->nullable();
            $table->string('sku')->nullable();
            $table->string('isbn')->nullable();
            $table->string('year', 4)->nullable();
            $table->unsignedInteger('author_id')->default(1);
            $table->unsignedInteger('publisher_id')->default(0);
            $table->unsignedInteger('action_id')->default(0);
            $table->boolean('status')->default(true);
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('price', 12, 4)->default(20);
            $table->decimal('special', 12, 4)->nullable();
            $table->dateTime('special_from')->nullable();
            $table->dateTime('special_to')->nullable();
            $table->unsignedInteger('viewed')->default(0);
            $table->timestamps();
        });
        foreach (['authors', 'publishers'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->string('title');
                $table->boolean('status')->default(true);
            });
        }
        Schema::create('product_actions', function (Blueprint $table) {
            $table->id();
            $table->boolean('status')->default(true);
            $table->string('coupon')->nullable();
        });
        DB::table('authors')->insert(['id' => 1, 'title' => 'Ivana Brlić-Mažuranić']);
    }

    protected function book(int $id, array $attributes = []): void
    {
        DB::table('products')->insert($attributes + [
            'id' => $id,
            'name' => 'Knjiga ' . $id,
            'url' => 'knjige/roman/' . $id,
            'image' => 'books/' . $id . '.jpg',
            'created_at' => now()->startOfDay()->addMinutes($id),
        ]);
    }
}
