<?php

namespace Tests\Feature;

use App\Exceptions\MobileException;
use App\Models\Front\Checkout\Shipping\Gls;
use App\Services\GiftVoucherService;
use App\Services\Mobile\CheckoutQuote;
use App\Services\Mobile\CorvusGateway;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class MobileQuoteTest extends MobileQuoteTestCase
{
    public function test_quote_ignores_client_prices_calculates_vat_and_uses_localized_methods(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->string('name_en')->nullable());
        DB::table('products')->where('id', 1)->update(['special' => 21, 'special_to' => now()->addDay(), 'name_en' => 'Book']);
        $response = $this->postJson(self::QUOTE, [
            'items' => [['id' => 1, 'quantity' => 2, 'priceCents' => 1]],
            'shippingCode' => 'gls', 'paymentCode' => 'cod', 'totalCents' => 1,
        ] + self::PAYLOAD, ['Accept-Language' => 'en'])->assertOk()
            ->assertJsonPath('items.0.title', 'Book')
            ->assertJsonPath('items.0.regularPriceCents', 2500)
            ->assertJsonPath('items.0.availableQuantity', 3)
            ->assertJsonPath('items.0.priceCents', 2100)
            ->assertJsonPath('subtotalCents', 4200)
            ->assertJsonPath('shippingCents', 450)
            ->assertJsonPath('paymentCents', 100)
            ->assertJsonPath('vatIncludedCents', 290)
            ->assertJsonPath('totalCents', 4750)
            ->assertJsonPath('shippingMethods.0.name', 'English gls')
            ->assertJsonPath('shippingMethods.0.description', 'Delivery');
        $this->assertStringNotContainsString('not-public', $response->getContent());
        $this->assertEqualsCanonicalizing(['cod', 'bank'], array_column($response->json('paymentMethods'), 'code'));
        $this->assertDatabaseHas('products', ['id' => 1, 'quantity' => 3]);
    }

    public function test_shipping_free_threshold_address_and_payment_restrictions_follow_the_webshop(): void
    {
        $base = ['shippingCode' => 'gls', 'paymentCode' => 'cod'] + self::PAYLOAD;
        $this->postJson(self::QUOTE, ['items' => [['id' => 1, 'quantity' => 2]]] + $base)->assertOk()
            ->assertJsonPath('shippingCents', 450)->assertJsonPath('paymentCents', 100);
        $this->postJson(self::QUOTE, ['items' => [['id' => 1, 'quantity' => 3]]] + $base)->assertOk()
            ->assertJsonPath('shippingCents', 0)->assertJsonPath('paymentCents', 0);
        $this->postJson('/api/mobile/shipping/methods', [
            'shippingAddress' => ['country' => 'Slovenia'], 'shippingCode' => 'gls_world',
        ] + self::PAYLOAD)->assertOk()->assertJsonCount(1, 'shippingMethods')
            ->assertJsonPath('priceOnRequest', true)->assertJsonPath('paymentMethods.0.code', 'bank');
        $this->postJson(self::QUOTE, ['shippingAddress' => ['country' => 'Croatia', 'zip' => '21000'],
            'shippingCode' => 'boxnow'] + self::PAYLOAD)->assertStatus(422)->assertJsonPath('code', 'shipping_unavailable');
        $this->postJson('/api/mobile/payments/methods', ['shippingCode' => 'pickup'] + self::PAYLOAD)
            ->assertOk()->assertJsonCount(1, 'paymentMethods')->assertJsonPath('paymentMethods.0.code', 'pickup');
        $this->postJson(self::QUOTE, ['shippingCode' => 'boxnow'] + $base)
            ->assertStatus(422)->assertJsonPath('code', 'payment_unavailable');
        $this->postJson(self::QUOTE, ['paymentCode' => 'corvus'] + $base)
            ->assertStatus(422)->assertJsonPath('code', 'payment_unavailable');
    }

    public function test_coupon_promotion_and_cart_discount_are_recalculated_without_sharing_web_checkout_state(): void
    {
        DB::table('product_actions')->insert(['id' => 3, 'coupon' => 'SAVE']);
        DB::table('products')->update(['action_id' => 3, 'special' => 19.99]);
        DB::table('product_actions')->insert(['id' => 4, 'coupon' => 'ALL', 'group' => 'total']);
        $cartKey = config('session.cart');
        session([$cartKey => 'web', $cartKey . '_coupon' => 'SAVE', 'checkout.shipping' => 'pickup']);
        $this->postJson(self::QUOTE, self::PAYLOAD)->assertOk()->assertJsonPath('totalCents', 2500);
        $this->postJson(self::QUOTE, ['coupon' => 'save'] + self::PAYLOAD)->assertOk()->assertJsonPath('totalCents', 1999);
        $this->postJson(self::QUOTE, ['coupon' => 'ALL'] + self::PAYLOAD)->assertOk()
            ->assertJsonPath('discountCents', 250)->assertJsonPath('totalCents', 2250);
        $this->postJson(self::QUOTE, ['coupon' => 'INVALID'] + self::PAYLOAD)
            ->assertStatus(422)->assertJsonPath('code', 'invalid_coupon');
        $this->assertSame('web', session($cartKey));
        $this->assertSame('SAVE', session($cartKey . '_coupon'));
        $this->assertSame('pickup', session('checkout.shipping'));
    }

    public function test_invalid_or_unavailable_items_and_missing_choices_are_rejected(): void
    {
        $this->postJson(self::QUOTE, ['items' => array_merge(self::PAYLOAD['items'], self::PAYLOAD['items'])])->assertStatus(422);
        $this->postJson(self::QUOTE, ['items' => [['id' => 1, 'quantity' => 0]]])->assertStatus(422);
        $this->postJson(self::QUOTE, ['items' => [['id' => 1, 'quantity' => 4]]], ['Accept-Language' => 'en'])
            ->assertStatus(409)->assertJsonPath('code', 'stock_unavailable')
            ->assertJsonPath('message', 'The requested quantity is no longer available.');
        $this->postJson(self::QUOTE, ['items' => [['id' => 22, 'quantity' => 1]]])->assertStatus(409);
        $this->postJson('/api/mobile/payments/methods', self::PAYLOAD)->assertStatus(422);
        $this->postJson(self::QUOTE, ['paymentCode' => 'bank'] + self::PAYLOAD)->assertStatus(422);
    }

    public function test_locker_map_filters_paginates_and_verifies_selection_against_the_carrier(): void
    {
        Http::fake(function ($request) {
            if (str_starts_with($request->url(), 'https://boxnow.test/api/v1/destinations')) {
                return Http::response(['data' => [[
                    'id' => '4321', 'type' => 'apm', 'country' => 'HR', 'name' => 'Trg', 'addressLine1' => 'Trg 1',
                    'city' => 'Zagreb', 'postalCode' => '10000', 'lat' => '45.8101', 'lng' => '15.9775',
                ]]]);
            }
            $this->assertStringEndsWith('/data/deliveryPoints/hr.json', $request->url());
            $locker = ['name' => 'Ilica', 'type' => 'parcel-locker', 'contact' => ['countryCode' => 'HR', 'city' => 'Zagreb'],
                'location' => [45.8, 15.9], 'features' => ['delivery']];
            return Http::response(['items' => [
                ['id' => 'HR-1'] + $locker, ['id' => 'HR-2'] + $locker, ['id' => '0', 'type' => 'parcel-shop'] + $locker,
            ]]);
        });
        $this->getJson('/api/mobile/shipping/lockers/gls_eu?limit=1&q=ilica')->assertOk()
            ->assertJsonPath('items.0.id', 'HR-1')->assertJsonPath('hasMore', true);
        $this->getJson('/api/mobile/shipping/lockers/gls_eu?limit=1&page=2')->assertOk()
            ->assertJsonPath('items.0.id', 'HR-2')->assertJsonPath('hasMore', false);
        $this->getJson('/api/mobile/shipping/lockers/boxnow')->assertOk()->assertJsonPath('items.0.latitude', 45.8101);
        $payload = ['shippingCode' => 'boxnow', 'paymentCode' => 'bank'] + self::PAYLOAD;
        $this->postJson(self::QUOTE, ['lockerId' => 'HR-1'] + $payload)->assertStatus(422)->assertJsonPath('code', 'invalid_locker');
        $this->postJson(self::QUOTE, ['lockerId' => '4321', 'locker' => ['name' => 'Spoof']] + $payload)
            ->assertOk()->assertJsonPath('locker.name', 'Trg');
        Http::assertSentCount(2);
        $this->getJson('/api/mobile/shipping/lockers/boxnow', ['Accept-Language' => 'en'])
            ->assertOk()->assertJsonPath('items.0.name', 'Trg');
        Http::assertSentCount(3);
        $this->expectException(MobileException::class);
        app(CheckoutQuote::class)->forOrder($payload, ['state' => 'Croatia', 'zip' => '10000']);
    }

    public function test_locker_service_fails_closed(): void
    {
        Http::fake(fn () => Http::response([], 503));
        $this->getJson('/api/mobile/shipping/lockers/boxnow')->assertStatus(503)
            ->assertJsonPath('code', 'lockers_unavailable');
    }

    public function test_wolt_quote_includes_markup_and_cod_fee_without_exposing_provider_details(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->integer('weight_grams')->default(750));
        config(['services.wolt' => [
            'module_enabled' => true, 'venue_id' => 'test-venue', 'api_key' => 'test-only', 'webhook_secret' => 'test-only',
            'pricing_mode' => 'quote', 'quote_markup_percent' => 10, 'cod_enabled' => true,
        ]]);
        $this->method('shipping', 'wolt_drive', 4, ['allowed_cities' => 'Zagreb']);
        Http::fake(function ($request) {
            $this->assertStringEndsWith('/shipment-promises', $request->url());
            $this->assertSame(750, data_get($request->data(), 'parcels.0.dimensions.weight_gram'));
            return Http::response([
                'id' => 'not-public', 'is_binding' => true, 'valid_until' => now()->addMinutes(3)->toIso8601String(),
                'price' => ['amount' => 500, 'currency' => 'EUR'], 'time_estimate_minutes' => 30,
            ]);
        });
        $response = $this->postJson(self::QUOTE, ['shippingCode' => 'wolt_drive', 'paymentCode' => 'cod'] + self::PAYLOAD)
            ->assertOk()->assertJsonPath('shippingCents', 550)->assertJsonPath('totalCents', 3150);
        $this->assertStringNotContainsString('not-public', $response->getContent());
        Http::assertSent(fn ($request) => data_get($request->data(), 'cash.amount_to_collect') === 3150);
    }

    public function test_voucher_gift_uses_only_allowed_amounts_and_card_and_is_separate_from_books(): void
    {
        $this->mock(CorvusGateway::class)->shouldReceive('available')->andReturn(true);
        $payload = ['giftVoucher' => [
            'amountCents' => 3000, 'recipientName' => 'Ana', 'recipientEmail' => 'ana@example.test', 'senderName' => 'Ivo',
        ], 'shippingCode' => 'gift_voucher_email', 'billingAddress' => self::ADDRESS];
        $this->getJson('/api/mobile/cart/gift-vouchers')->assertOk()->assertJsonPath('amountsCents.0', 1000);
        $this->postJson(self::QUOTE, $payload)->assertOk()->assertJsonPath('totalCents', 3000)
            ->assertJsonPath('vatIncludedCents', 0)->assertJsonCount(1, 'paymentMethods')->assertJsonPath('paymentMethods.0.code', 'corvus');
        $this->postJson(self::QUOTE, $payload + self::PAYLOAD)->assertStatus(422);
        $payload['giftVoucher']['amountCents'] = 1;
        $this->postJson(self::QUOTE, $payload)->assertStatus(422);
    }

    public function test_voucher_applies_to_shipping_and_does_not_recredit_an_unresolved_charge(): void
    {
        $code = 'GIFT-CODE';
        $id = DB::table('gift_vouchers')->insertGetId([
            'balance' => 25, 'initial_amount' => 30, 'code_hash' => hash('sha256', $code),
            'recipient_email' => 'test@example.test', 'status' => 'active',
        ]);
        $request = ['coupon' => $code, 'shippingCode' => 'gls'] + self::PAYLOAD;
        $this->postJson(self::QUOTE, $request)->assertOk()->assertJsonPath('giftVoucherCents', 2500)
            ->assertJsonPath('totalCents', 450)->assertJsonMissing(['code' => 'gift_voucher']);
        $this->assertDatabaseCount('gift_voucher_redemptions', 0);

        Schema::create('checkout_reservations', function (Blueprint $table) {
            $table->integer('order_id');
            $table->integer('product_id');
            $table->integer('quantity');
            $table->timestamp('expires_at');
        });
        DB::table('checkout_reservations')->insert(['order_id' => 44, 'quantity' => 1, 'product_id' => 2, 'expires_at' => now()->subHour()]);
        DB::table('gift_voucher_redemptions')->insert([
            'order_id' => 44, 'gift_voucher_id' => $id, 'amount' => 5, 'status' => 'reserved', 'reserved_until' => now()->subHour(),
        ]);
        $this->assertTrue(app(GiftVoucherService::class)->isValidCodeForCurrentCart($code));
        $this->assertDatabaseHas('gift_vouchers', ['id' => $id, 'balance' => 25]);
        DB::table('checkout_reservations')->delete();
        $response = $this->postJson(self::QUOTE, $request + ['paymentCode' => 'gift_voucher'])->assertOk()
            ->assertJsonPath('totalCents', 0)->assertJsonPath('giftVoucherCents', 2950)
            ->assertJsonPath('paymentMethods.0.code', 'gift_voucher');
        $this->assertStringNotContainsString($code, $response->getContent());
    }

    public function test_gls_label_uses_recipient_with_billing_fallback(): void
    {
        $address = (new Gls([
            'payment_state' => 'Croatia', 'payment_fname' => 'Ivan', 'payment_email' => 'ivan@example.test',
            'shipping_fname' => 'Ana', 'shipping_lname' => 'Horvat', 'shipping_state' => 'Slovenia', 'shipping_city' => 'Koper',
        ]))->deliveryAddress();
        $this->assertSame('Ana Horvat', $address->Name);
        $this->assertSame('SI', $address->CountryIsoCode);
        $this->assertSame('ivan@example.test', $address->ContactEmail);
    }
}
