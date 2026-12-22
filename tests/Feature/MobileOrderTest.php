<?php

namespace Tests\Feature;

use App\Exceptions\StockUnavailableException;
use App\Models\Back\Orders\Order;
use App\Services\CheckoutStockService;
use App\Services\Mobile\CorvusGateway;
use App\Services\Mobile\OrderAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MobileOrderTest extends MobileQuoteTestCase
{
    use CreatesMobileCustomers;

    private const URL = '/api/mobile/checkout/orders';
    private const CONTACT = ['firstName' => 'Ana', 'lastName' => 'Anić', 'email' => 'ana@example.test', 'phone' => '0912345678'];
    private const ORDER = [
        'billingAddress' => self::CONTACT + self::ADDRESS + ['company' => 'Test', 'oib' => '12345678901'],
        'shippingAddress' => ['street' => 'Trg', 'houseNumber' => '2'] + self::CONTACT + self::ADDRESS,
        'terms' => true, 'shippingCode' => 'gls', 'paymentCode' => 'bank', 'totalCents' => 1,
    ] + self::PAYLOAD;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMobileCustomerTables();
        config(['mail.admin' => 'test@example.test']);
        Mail::fake();
        Notification::fake();
        Http::fake(fn () => Http::response([], 503));
        require_once database_path('migrations/2020_11_07_114044_create_orders_table.php');
        (new \CreateOrdersTable())->up();
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('checkout_processed_at')->nullable();
            $table->timestamp('unfinished_at')->nullable();
        });
        (require database_path('migrations/2026_12_22_110000_create_checkout_reservations.php'))->up();
        require_once database_path('migrations/2026_12_22_130000_create_corvus_payment_attempts.php');
        (new \CreateCorvusPaymentAttempts())->up();
        require_once database_path('migrations/2026_08_28_090000_create_order_notification_deliveries_table.php');
        (new \CreateOrderNotificationDeliveriesTable())->up();
    }

    private function headers(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid(), 'Accept-Language' => 'en'];
    }

    public function test_guest_order_is_persisted_once_with_shipping_address_and_real_price(): void
    {
        $headers = $this->headers();
        $response = $this->postJson(self::URL, self::ORDER, $headers)->assertCreated()
            ->assertJsonPath('order.totalCents', 2950)->assertJsonPath('order.status', 'new')
            ->assertJsonPath('order.paymentMethod', 'English bank')->assertJsonPath('order.source', 'ios');
        $this->assertSame(64, strlen($response->json('orderToken')));
        $this->postJson(self::URL, array_reverse(self::ORDER), $headers)->assertOk()
            ->assertJsonPath('orderToken', $response->json('orderToken'))->assertJsonPath('order.id', 1);
        $this->postJson(self::URL, ['note' => 'changed'] + self::ORDER, $headers)->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_conflict');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('orders', ['payment_address' => 'Ilica 1', 'shipping_address' => 'Trg 2',
            'user_id' => 0, 'company' => 'Test', 'oib' => '12345678901', 'locale' => 'en']);
        $this->assertDatabaseHas('order_products', ['order_id' => 1, 'product_id' => 1, 'price' => 25]);
        $this->assertDatabaseHas('order_total', ['order_id' => 1, 'code' => 'shipping', 'value' => 4.5]);
        $this->assertDatabaseCount('order_notification_deliveries', 2);
        $this->assertDatabaseHas('order_notification_deliveries', ['locale' => 'en']);
        $this->assertDatabaseHas('products', ['id' => 1, 'quantity' => 2]);
        $this->assertSame(1, (new Order())->filter(Request::create('/', 'GET', ['source' => 'ios']))->count());
        $this->assertSame(0, (new Order())->filter(Request::create('/', 'GET', ['source' => 'web']))->count());
        $this->assertSame('iOS', Order::first()->source_label);
        $this->assertArrayNotHasKey('mobile_token_hash', Order::first()->toArray());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_customer_cannot_read_or_reorder_for_someone_else_even_with_matching_billing_email(): void
    {
        $owner = $this->customer('owner@example.test');
        $ownerToken = $this->tokenFor($owner);
        $other = $this->customer();
        $other->forceFill(['email_verified_at' => now()])->save();
        $otherToken = $this->tokenFor($other);
        $this->postJson(self::URL, self::ORDER, $ownerToken + $this->headers())->assertCreated()->assertJsonPath('orderToken', null);
        $this->getJson('/api/mobile/orders', $otherToken)->assertOk()->assertJsonCount(0, 'orders');
        $this->getJson('/api/mobile/orders/1', $otherToken)->assertNotFound();
        $this->postJson('/api/mobile/orders/1/reorder', [], $otherToken)->assertNotFound();
        $this->postJson('/api/mobile/orders/1/tracking', [], $otherToken)->assertNotFound();
        $this->getJson('/api/mobile/orders/1')->assertUnauthorized();
        $this->getJson('/api/mobile/orders/1', $ownerToken)->assertOk()->assertJsonPath('shippingAddress.address', 'Trg 2')
            ->assertJsonPath('items.0.priceCents', 2500)->assertJsonPath('items.0.image', 'https://covers.test/books/1.webp');
        $this->postJson('/api/mobile/orders/1/reorder', [], $ownerToken)->assertOk()->assertJsonPath('items.0.id', 1);
        DB::table('products')->update(['quantity' => 0]);
        $this->postJson('/api/mobile/orders/1/reorder', [], $ownerToken)->assertOk()->assertJsonPath('unavailableIds', [1]);
        Http::assertNothingSent();
    }

    public function test_shipping_does_not_invent_a_debt_or_a_payment_for_older_orders(): void
    {
        $auth = $this->tokenFor($this->customer());
        $this->postJson(self::URL, self::ORDER, $auth + $this->headers())->assertCreated();
        DB::table('orders')->where('id', 1)->update(['source' => 'web', 'order_status_id' => 4]);
        $this->getJson('/api/mobile/orders', $auth)->assertOk()->assertJsonPath('orders.0.paymentStatus', 'unknown');
        $this->getJson('/api/mobile/orders/1', $auth)->assertOk()->assertJsonPath('paymentStatus', 'unknown');
        DB::table('order_transactions')->insert(['order_id' => 1, 'success' => 1, 'amount' => 29.5,
            'signature' => '', 'lang' => 'hr', 'datetime' => now()]);
        $this->getJson('/api/mobile/orders', $auth)->assertOk()->assertJsonPath('orders.0.paymentStatus', 'paid');
        $this->getJson('/api/mobile/orders/1', $auth)->assertOk()->assertJsonPath('paymentStatus', 'paid');
    }

    public function test_guest_email_requires_verified_ownership_and_all_sources_are_listed(): void
    {
        $this->postJson(self::URL, self::ORDER, $this->headers())->assertCreated();
        DB::table('orders')->update(['source' => 'web']);
        $user = $this->customer();
        $token = $this->tokenFor($user);
        $this->getJson('/api/mobile/orders/1', $token)->assertNotFound();
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->getJson('/api/mobile/orders', $token)->assertOk()->assertJsonPath('orders.0.source', 'web');
        $this->assertSame(1, app(OrderAccess::class)->forUser($user)->count());
        $this->postJson(self::URL, self::ORDER, $token + $this->headers())->assertCreated();
        $this->getJson('/api/mobile/orders', $token)->assertOk()->assertJsonCount(2, 'orders')->assertJsonPath('hasMore', false);
    }

    public function test_registration_and_checkout_are_atomic_and_replayable(): void
    {
        $headers = $this->headers();
        $payload = ['register' => true, 'password' => 'lozinka-1234', 'password_confirmation' => 'lozinka-1234'] + self::ORDER;
        $this->postJson(self::URL, ['expectedTotalCents' => 1] + $payload, $headers)->assertStatus(409);
        $this->assertDatabaseCount('users', 0);
        $this->postJson(self::URL, $payload, $headers)->assertCreated();
        $this->postJson(self::URL, $payload, $headers)->assertOk();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('orders', ['user_id' => 1]);
        $this->assertDatabaseHas('user_details', ['user_id' => 1, 'house_number' => '1']);
        $this->postJson(self::URL, $payload, $this->headers())->assertStatus(422);
    }

    public function test_guest_card_order_with_partial_voucher_recovers_after_interruption_only_once(): void
    {
        config([
            'mobile_corvus.enabled' => true,
            'mobile_corvus.test' => [
                'store_id' => '456', 'public_key' => 'PK_test_example', 'secret' => bin2hex(random_bytes(16)),
                'certificate' => __FILE__, 'private_key' => null, 'password' => null,
            ],
        ]);
        DB::table('products')->update(['quantity' => 1]);
        DB::table('gift_vouchers')->insert([
            'initial_amount' => 10, 'balance' => 10, 'code_hash' => hash('sha256', 'TEST-VOUCHER'),
            'recipient_email' => 'test@example.test', 'status' => 'active',
        ]);
        $offline = true;
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($request) use (&$offline) {
            if ($request->url() === 'https://wallet.test.corvuspay.com/api/js/1.0/init-payment') {
                return Http::response(['payment_id' => 'ip_order']);
            }
            if ($request->url() === 'https://testcps.corvus.hr/status' && !$offline) {
                return Http::response('<trans-status><order-number>'.$request['order_number'].'</order-number>'
                    .'<currency-code>978</currency-code><transaction-amount>1950</transaction-amount>'
                    .'<status>completed</status><response-code>0</response-code><approval-code>123456</approval-code></trans-status>');
            }

            return Http::response([], 503);
        });

        $orderHeaders = $this->headers();
        $payload = ['paymentCode' => 'corvus', 'coupon' => 'TEST-VOUCHER'] + self::ORDER;
        $order = $this->postJson(self::URL, $payload, $orderHeaders)->assertCreated()
            ->assertJsonPath('order.totalCents', 1950)->assertJsonPath('order.status', 'unfinished');
        $access = ['X-Order-Token' => $order->json('orderToken')] + $this->headers();
        $url = '/api/mobile/payments/corvus/1/';
        $this->postJson($url.'initialize', [], $access)->assertOk()->assertJsonPath('paymentId', 'ip_order')
            ->assertJsonPath('amountCents', 1950);
        $this->postJson($url.'initialize', [], $access)->assertOk()->assertJsonPath('paymentId', 'ip_order');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['amount'] === '19.50');
        $this->postJson($url.'confirm', ['paymentId' => 'ip_order', 'status' => 'nok', 'errorCode' => '1826',
            'displayMessage' => '', 'signature' => '', 'approvalCode' => ''], $access)
            ->assertStatus(202)->assertJsonPath('state', 'pending');
        $this->postJson($url.'initialize', [], ['X-Order-Token' => $access['X-Order-Token']] + $this->headers())
            ->assertStatus(202)->assertJsonPath('canRetry', false);
        $this->assertDatabaseHas('gift_voucher_redemptions', ['order_id' => 1, 'status' => 'reserved']);
        $this->assertDatabaseCount('order_notification_deliveries', 0);
        $offline = false;
        $this->postJson($url.'status', [], $access)->assertOk()->assertJsonPath('state', 'paid');
        $this->postJson($url.'status', [], $access)->assertOk()->assertJsonPath('state', 'paid');
        $this->postJson(self::URL, $payload, $orderHeaders)->assertOk()->assertJsonPath('order.paymentStatus', 'paid')
            ->assertJsonPath('orderToken', $access['X-Order-Token']);
        Http::assertSentCount(3);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('corvus_payment_attempts', 1);
        $this->assertDatabaseCount('order_transactions', 1);
        $this->assertDatabaseCount('checkout_reservations', 0);
        $this->assertDatabaseHas('gift_voucher_redemptions', ['order_id' => 1, 'status' => 'redeemed']);
        $this->assertDatabaseHas('gift_vouchers', ['balance' => 0, 'status' => 'exhausted']);
        $this->assertDatabaseHas('products', ['quantity' => 0]);
        $this->assertDatabaseCount('order_notification_deliveries', 2);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_admin_cannot_rewrite_items_or_change_status_while_card_outcome_is_unknown(): void
    {
        $this->mock(CorvusGateway::class)->shouldReceive('available')->andReturn(true);
        $this->postJson(self::URL, ['paymentCode' => 'corvus'] + self::ORDER, $this->headers())->assertCreated();
        $controller = app(\App\Http\Controllers\Back\OrderController::class);
        $this->travel(11)->minutes();
        foreach ([['order_id' => 1, 'status' => 3], ['orders' => '[1]', 'selected' => 5], []] as $input) {
            $request = Request::create('/', 'POST', $input);
            try {
                if ($input) {
                    app()->call([$controller, 'api_status_change'], compact('request'));
                } else {
                    $controller->update($request, Order::findOrFail(1));
                }
                $this->fail('A pending card payment must be reconciled first.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
        }
        $this->assertDatabaseHas('orders', ['order_status_id' => 8]);
        $this->assertDatabaseCount('order_notification_deliveries', 0);
    }

    public function test_card_reserves_last_copy_and_expiry_before_initialization_releases_it(): void
    {
        DB::table('products')->update(['quantity' => 1]);
        $this->mock(CorvusGateway::class)->shouldReceive('available')->andReturn(true);
        $headers = $this->headers();
        $order = ['paymentCode' => 'corvus'] + self::ORDER;
        $response = $this->postJson(self::URL, $order, $headers)->assertCreated()->assertJsonPath('order.status', 'unfinished');
        $this->assertNotNull($response->json('reservationExpiresAt'));
        $this->postJson(self::URL, $order, $headers)->assertOk()->assertJsonPath('order.id', 1);
        $this->assertDatabaseCount('order_notification_deliveries', 0);
        $this->assertDatabaseHas('products', ['quantity' => 1]);
        $this->assertDatabaseCount('checkout_reservations', 1);
        $this->postJson(self::URL, self::ORDER, $this->headers())->assertStatus(409)->assertJsonPath('code', 'stock_unavailable');
        $this->postJson('/api/mobile/payments/corvus/1/status', [], ['X-Order-Token' => 'wrong'])->assertNotFound();
        $this->postJson('/api/mobile/payments/corvus/1/status', [], ['X-Order-Token' => $response->json('orderToken')])
            ->assertOk()->assertJsonPath('state', 'uninitialized');
        $this->travel(11)->minutes();
        $this->assertSame([1 => 0], app(CheckoutStockService::class)->available([1]));
        $this->artisan('checkout:reconcile')->assertExitCode(0);
        $this->assertDatabaseCount('checkout_reservations', 0);
        $this->postJson(self::URL, self::ORDER, $this->headers())->assertCreated();
        $this->assertDatabaseHas('products', ['quantity' => 0]);
        $this->assertDatabaseCount('order_notification_deliveries', 2);
    }

    public function test_reservation_blocks_the_web_and_rejects_duplicate_lines_for_the_last_copy(): void
    {
        $order = ['paymentCode' => 'corvus'] + self::ORDER;
        $this->mock(CorvusGateway::class)->shouldReceive('available')->andReturn(true);
        $this->postJson(self::URL, $order, $this->headers())->assertCreated();
        $stock = app(CheckoutStockService::class);
        $stock->reserve(1);
        $this->assertSame([1 => 2], $stock->available([1]));
        $this->expectException(StockUnavailableException::class);
        $stock->assertCart(['items' => [['id' => 1, 'quantity' => 2], ['id' => 1, 'quantity' => 1]]]);
    }
}
