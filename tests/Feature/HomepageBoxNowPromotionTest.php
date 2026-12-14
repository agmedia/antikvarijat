<?php

namespace Tests\Feature;

use App\Helpers\Session\CheckoutSession;
use App\Models\Back\Settings\Settings;
use App\Models\Front\AgCart;
use App\Services\StorefrontSettings;
use Carbon\Carbon;
use Darryldecode\Cart\Facades\CartFacade as Cart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HomepageBoxNowPromotionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Carbon::setTestNow('2026-11-30 23:59:59');
        Settings::set('shipping', 'list.boxnow', [
            'code' => 'boxnow', 'title' => 'BOXNOW dostava', 'status' => true, 'geo_zone' => '1', 'sort_order' => 1,
            'data' => ['price' => '0', 'short_description' => 'Dostava u odabrani paketomat.', 'rules' => ['free_shipping_mode' => 'global']],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_slider_admin_public_settings_and_an_existing_cart_change_at_the_same_second(): void
    {
        $this->artisan('shipping:boxnow-december-rate --arm')->assertExitCode(0);
        $this->artisan('shipping:boxnow-december-rate --arm')->assertExitCode(0);
        $this->assertSame(1, Settings::where('key', 'boxnow_rate_2026_12_01')->count());

        $cartId = 'boxnow-midnight';
        session([config('session.cart') => $cartId]);
        CheckoutSession::setShipping('boxnow');
        Cache::forever('currency_secondary', false);
        Cart::session($cartId)->add(['id' => 41, 'name' => 'Knjiga', 'price' => 20, 'quantity' => 1]);

        Carbon::setTestNow('2026-12-01 00:00:00');
        $this->get('/')->assertOk()->assertSee('Besplatna BOX NOW dostava')->assertDontSee('box-now-dostava-1-99.webp');
        $this->assertSame('0', app(StorefrontSettings::class)->get()['shipping.list.boxnow'][0]['data']['price']);
        $this->assertEquals(20.00, (new AgCart($cartId))->get()['total']);
        $adminMethod = Settings::getList('shipping', 'list.%', false)->firstWhere('code', 'boxnow');
        $this->assertSame('0', $adminMethod->data->price);

        // No scheduler tick: the very first customer request must activate the database setting.
        Carbon::setTestNow('2026-12-01 00:00:01');
        $this->assertEquals(21.99, (new AgCart($cartId))->get()['total']);
        $this->get('/')->assertOk()->assertSee('BOX NOW dostava za 1,99 €')
            ->assertSee('media/img/box-now-dostava-1-99.webp')->assertDontSee('bez troška dostave.</p>', false)
            ->assertDontSee('box-now-besplatna-dostava.webp')->assertSee('&quot;loop&quot;:false,&quot;rewind&quot;:true', false);
        $this->assertSame('1.99', app(StorefrontSettings::class)->get()['shipping.list.boxnow'][0]['data']['price']);
        $after = Settings::getList('shipping', 'list.%', false)->firstWhere('code', 'boxnow');
        $adminMethod->data->price = '1.99';
        $this->assertEquals($adminMethod, $after);
        $this->assertSame('1.99', json_decode(Settings::where('key', 'list.boxnow')->value('value'))[0]->data->price);

        Cart::session($cartId)->add(['id' => 42, 'name' => 'Druga knjiga', 'price' => 50, 'quantity' => 1]);
        $this->assertEquals(71.99, (new AgCart($cartId))->get()['total']);
        Cart::session($cartId)->add(['id' => 43, 'name' => 'Treća knjiga', 'price' => 1, 'quantity' => 1]);
        $this->assertEquals(71.00, (new AgCart($cartId))->get()['total']);
        $this->get('/en')->assertOk()->assertDontSee('box-now-dostava-1-99.webp');
    }

    public function test_christmas_slide_precedes_box_now_only_during_the_croatian_campaign(): void
    {
        $this->artisan('shipping:boxnow-december-rate --arm')->assertExitCode(0);
        $poster = 'media/newsletters/bozic-2026/bozic-2026.jpg';
        $this->assertFileExists(public_path($poster));

        Carbon::setTestNow('2026-12-10 23:59:59');
        $this->get('/')->assertOk()->assertDontSee($poster)->assertSee('BOX NOW dostava za 1,99 €');

        foreach (['2026-12-11 00:00:00', '2026-12-21 23:59:59'] as $date) {
            Carbon::setTestNow($date);
            $this->get('/')->assertOk()->assertSee($poster)->assertSeeInOrder([
                'Božićna akcija do 21. prosinca',
                '20 % popusta na sve knjige u webshopu',
                'href="' . url('knjige') . '"',
                'BOX NOW dostava za 1,99 €',
                'Hrvatska RARA',
            ], false);
        }

        $this->get('/en')->assertOk()->assertDontSee($poster);
        Carbon::setTestNow('2026-12-22 00:00:00');
        $this->get('/')->assertOk()->assertDontSee($poster)->assertSee('BOX NOW dostava za 1,99 €');
    }

    public function test_retry_after_a_later_admin_edit_preserves_it_and_removes_the_outdated_slide(): void
    {
        $this->artisan('shipping:boxnow-december-rate --arm')->assertExitCode(0);
        Carbon::setTestNow('2026-12-02 08:00:00');
        $this->artisan('shipping:boxnow-december-rate')->assertExitCode(0);
        $method = json_decode(Settings::where('key', 'list.boxnow')->value('value'), true)[0];
        $this->assertSame('1.99', $method['data']['price']);
        $method['data']['price'] = '2.49';
        Settings::setListItem('shipping', 'list.boxnow', $method);
        Cache::flush();
        $this->artisan('shipping:boxnow-december-rate --arm')->assertExitCode(0);
        $this->assertSame('2.49', Settings::get('shipping', 'list.boxnow')->first()->data->price);
        $this->get('/')->assertOk()->assertDontSee('box-now-dostava-1-99.webp');
    }

    public function test_unarmed_shop_is_untouched(): void
    {
        Carbon::setTestNow('2026-12-01 00:00:01');
        $this->artisan('shipping:boxnow-december-rate')->assertExitCode(1);
        $this->assertSame('0', Settings::get('shipping', 'list.boxnow')->first()->data->price);
    }
}
