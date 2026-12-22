<?php

namespace Tests\Feature;

use App\Models\Back\Settings\Settings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

abstract class MobileQuoteTestCase extends MobileCatalogueTestCase
{
    protected const QUOTE = '/api/mobile/cart/quote';
    protected const ADDRESS = ['country' => 'Croatia', 'zip' => '10000', 'city' => 'Zagreb', 'street' => 'Ilica', 'houseNumber' => '1'];
    protected const PAYLOAD = ['items' => [['id' => 1, 'quantity' => 1]], 'billingAddress' => self::ADDRESS];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.wolt.module_enabled' => false,
            'mobile_corvus.enabled' => false,
            'settings.free_shipping' => 50,
            'settings.special_action.start' => null,
            'services.boxnow.base_url' => 'https://boxnow.test/api/v1',
        ]);
        Cache::forever('currency_secondary', false);
        Schema::table('product_actions', function (Blueprint $table) {
            $table->string('group')->default('all');
            $table->string('title')->default('Kupon');
            $table->string('type')->default('P');
            $table->integer('discount')->default(10);
            $table->dateTime('date_start')->nullable();
            $table->dateTime('date_end')->nullable();
        });
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->string('key');
            $table->text('value');
            $table->boolean('json');
            $table->timestamps();
        });
        (require database_path('migrations/2026_08_24_120000_create_gift_vouchers_and_redemptions.php'))->up();
        Settings::insert('geo_zone', 'list', json_encode([
            ['id' => 1, 'title' => 'HR', 'status' => true, 'state' => ['Croatia']],
            ['id' => 2, 'title' => 'World', 'status' => true, 'state' => []],
        ]), true);
        $this->method('shipping', 'gls', 4.50);
        $this->method('shipping', 'boxnow', 1.99, ['allowed_postal_codes' => '10*']);
        $this->method('shipping', 'pickup', 0);
        $this->method('shipping', 'gls_eu', 3.50);
        $this->method('shipping', 'gls_world', 0, [], 2);
        foreach (['bank', 'pickup', 'cod', 'corvus', 'corvus_wallets'] as $code) {
            $this->method('payment', $code, $code === 'cod' ? 1 : 0);
        }
        $this->book(1, ['price' => 25, 'quantity' => 3]);
    }

    protected function method(string $type, string $code, float $price, array $rules = [], int $zone = 1): void
    {
        Settings::insert($type, 'list.' . $code, json_encode([[
            'code' => $code, 'title' => strtoupper($code), 'title_en' => 'English ' . $code, 'geo_zone' => $zone,
            'status' => true, 'data' => [
                'price' => $price, 'short_description' => 'Opis', 'short_description_en' => '<b>Delivery</b>',
                'rules' => $rules, 'private_key' => 'not-public',
            ],
        ]]), true);
    }
}
