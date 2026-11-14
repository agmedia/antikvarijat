<?php

namespace Tests\Feature;

use App\Http\Controllers\Back\Settings\SettingsController;
use App\Models\Back\Settings\Settings;
use App\Services\StorefrontSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StorefrontSettingsCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
        Schema::create('settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code');
            $table->string('key');
            $table->boolean('json');
            $table->text('value');
            $table->timestamps();
        });
    }

    public function test_endpoint_reuses_public_lists_without_caching_private_integration_settings(): void
    {
        Settings::create(['code' => 'currency', 'key' => 'list', 'json' => true, 'value' => '[{"symbol_right":"EUR"}]']);
        Settings::create(['code' => 'shipping', 'key' => 'boxnow_api', 'json' => true, 'value' => '{"secret":"private-api-key"}']);
        Settings::create(['code' => 'shipping', 'key' => 'list.delivery', 'json' => true, 'value' => '[{"price":3}]']);
        DB::enableQueryLog();
        $controller = app(SettingsController::class);
        $first = $controller->get();
        $queryCount = count(DB::getQueryLog());
        $this->assertGreaterThan(0, $queryCount);
        $this->assertSame($first, $controller->get());
        $this->assertCount($queryCount, DB::getQueryLog());
        $this->assertSame(['currency.list', 'shipping.list.delivery'], array_keys($first));
        $this->assertStringNotContainsString('private-api-key', json_encode(Cache::get(StorefrontSettings::cacheKey())));
    }

    public function test_two_shops_cannot_share_cached_settings_even_on_the_same_cache_store(): void
    {
        $setting = Settings::create(['code' => 'currency', 'key' => 'list', 'json' => true, 'value' => '[1]']);
        config(['app.url' => 'https://first-shop.test']);
        $service = app(StorefrontSettings::class);
        $this->assertSame([1], $service->get()['currency.list']);
        DB::table('settings')->where('id', $setting->id)->update(['value' => '[2]']);
        config(['app.url' => 'https://second-shop.test']);
        $this->assertSame([2], $service->get()['currency.list']);
        config(['app.url' => 'https://first-shop.test']);
        $this->assertSame([1], $service->get()['currency.list']);
    }

    public function test_save_delete_and_ttl_refresh_settings(): void
    {
        $setting = Settings::create(['code' => 'currency', 'key' => 'list', 'json' => true, 'value' => '[1]']);
        $service = app(StorefrontSettings::class);
        $this->assertSame([1], $service->get()['currency.list']);
        $setting->update(['value' => '[2]']);
        $this->assertSame([2], $service->get()['currency.list']);

        // Direct SQL changes bypass Eloquent events, but the short TTL still bounds staleness.
        DB::table('settings')->where('id', $setting->id)->update(['value' => '[3]']);
        $this->assertSame([2], $service->get()['currency.list']);
        $this->travel(61)->seconds();
        $this->assertSame([3], $service->get()['currency.list']);
        $setting->delete();
        $this->assertSame([], $service->get());
        $this->travelBack();
    }
}
