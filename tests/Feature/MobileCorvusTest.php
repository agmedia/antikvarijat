<?php

namespace Tests\Feature;

use App\Models\Back\Orders\Order;
use App\Models\Back\Settings\Settings;
use App\Models\CorvusPaymentAttempt;
use App\Models\Front\Checkout\Payment\Corvus;
use App\Services\CheckoutStockService;
use App\Services\Mobile\CorvusGateway;
use App\Services\Mobile\CorvusPayments;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class MobileCorvusTest extends MobileTestCase
{
    private const FRAME = 'https://wallet.test.corvuspay.com/api/js/1.0/init-payment';
    private const CPS = 'https://testcps.corvus.hr/status';
    private const URL = '/api/mobile/payments/corvus/1/';
    private const REQUEST_KEY = '2a6972ae-9894-443d-bc97-89fdf01b8311';

    private string $guestToken;
    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        // The isolated mobile limiter needs the web group's non-crawler rule too.
        app(RateLimiter::class)->for('facebook-preview', static fn () => Limit::none());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Mail::fake();
        $this->secret = bin2hex(random_bytes(16));
        $this->guestToken = bin2hex(random_bytes(32));
        config([
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'mail.admin' => 'office@example.test',
            'mobile.reservation_minutes' => 10,
            'mobile_corvus.enabled' => true,
            'mobile_corvus.test' => [
                'store_id' => '456',
                'public_key' => 'PK_test_example',
                'secret' => $this->secret,
                'certificate' => __FILE__, // only checked for readability. All HTTP is faked.
                'private_key' => null,
                'password' => null,
            ],
            'mobile_corvus.web.test' => ['certificate' => __FILE__, 'private_key' => null, 'password' => null],
        ]);

        require_once database_path('migrations/2020_11_07_114044_create_orders_table.php');
        (new \CreateOrdersTable())->up();
        Schema::table('orders', function (Blueprint $table) {
            $table->string('locale')->default('en');
            $table->string('payment_state')->default('Croatia');
            $table->timestamp('checkout_processed_at')->nullable();
        });
        (require database_path('migrations/2026_12_22_110000_create_checkout_reservations.php'))->up();
        require_once database_path('migrations/2026_12_22_130000_create_corvus_payment_attempts.php');
        (new \CreateCorvusPaymentAttempts())->up();
        require_once database_path('migrations/2026_08_28_090000_create_order_notification_deliveries_table.php');
        (new \CreateOrderNotificationDeliveriesTable())->up();

        Schema::create('newsletter_subscribers', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->timestamps();
        });
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->string('key');
            $table->text('value');
            $table->boolean('json');
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->integer('quantity');
            $table->integer('status');
            $table->timestamps();
        });

        Settings::set('payment', 'list.corvus', [
            'code' => 'corvus', 'title' => 'Card', 'sort_order' => 1, 'status' => true, 'data' => [
                'test' => '1', 'test_shop_id' => '987', 'test_secret_key' => $this->secret,
            ],
        ]);
        Order::forceCreate([
            'order_status_id' => 8, 'source' => 'ios', 'total' => '12.30',
            'mobile_token_hash' => hash('sha256', $this->guestToken),
            'payment_fname' => 'Ivana', 'payment_lname' => 'Test',
            'payment_address' => 'Test 1', 'payment_zip' => '10000', 'payment_city' => 'Zagreb',
            'payment_email' => 'test@example.test', 'payment_method' => 'Card', 'payment_code' => 'corvus',
            'shipping_fname' => 'Ivana', 'shipping_lname' => 'Test',
            'shipping_address' => 'Test 1', 'shipping_zip' => '10000', 'shipping_city' => 'Zagreb',
            'shipping_email' => 'test@example.test', 'shipping_method' => 'GLS', 'shipping_code' => 'gls',
            'company' => '', 'oib' => '', 'tracking_code' => '',
        ]);
        DB::table('products')->insert(['quantity' => 1, 'status' => 1]);
        DB::table('order_products')->insert(['order_id' => 1, 'product_id' => 1, 'name' => 'Book', 'quantity' => 1]);
    }

    private function headersForPayment(string $key = self::REQUEST_KEY): array
    {
        return ['Idempotency-Key' => $key, 'X-Order-Token' => $this->guestToken];
    }

    private function sdkResult(string $id = 'ip_abc'): array
    {
        return [
            'paymentId' => $id,
            'status' => 'ok',
            'approvalCode' => '123456',
            'errorCode' => '',
            'displayMessage' => '',
            'signature' => hash_hmac('sha256', 'approvalCode123456displayMessageerrorCodepaymentId' . $id . 'statusok', $this->secret),
        ];
    }

    private function xml(string $number, string $status = 'completed', string $code = '0', int $amount = 1230,
        string $currency = '978', string $approval = '123456'): string
    {
        return "<trans-status><order-number>{$number}</order-number>"
            ."<transaction-amount type=\"integer\">{$amount}</transaction-amount>"
            ."<currency-code>{$currency}</currency-code><response-code>{$code}</response-code>"
            ."<status>{$status}</status><approval-code>{$approval}</approval-code>"
            .'<reference-number>000123</reference-number></trans-status>';
    }

    private function start(string $key = self::REQUEST_KEY)
    {
        return $this->postJson(self::URL . 'initialize', ['amountCents' => 1], $this->headersForPayment($key));
    }

    public function test_frame_request_uses_server_values_and_one_claim_even_with_competing_requests(): void
    {
        Http::fake([self::FRAME => Http::response(['payment_id' => 'ip_abc']), '*' => Http::response('', 500)]);
        $first = $this->start()->assertOk()->assertJson([
            'state' => 'ready', 'paymentId' => 'ip_abc', 'environment' => 'test',
            'amountCents' => 1230, 'publicKey' => 'PK_test_example', 'orderId' => 1,
        ]);
        $this->assertStringNotContainsString($this->secret, $first->getContent());
        $this->assertStringNotContainsString(__FILE__, $first->getContent());
        $this->assertStringNotContainsString('ip_abc', DB::table('corvus_payment_attempts')->value('payment_id'));
        $this->start()->assertExactJson($first->json());
        $this->start(str_repeat('b', 32))->assertExactJson($first->json());
        Http::assertSentCount(1);
        $attempt = CorvusPaymentAttempt::firstOrFail();
        $signature = hash_hmac('sha256', 'amount12.30cardholder_country_codeHRcardholder_emailtest@example.test'
            . 'cardholder_nameIvanacardholder_surnameTestcartBiblos #1currencyEURlanguageenorder_number'
            . $attempt->order_number . 'require_completefalsestore_id456version1.6', $this->secret);
        Http::assertSent(function (Request $request) use ($signature) {
            return $request->url() === self::FRAME && $request['amount'] === '12.30'
                && $request['signature'] === $signature && $request['require_complete'] === false;
        });
        $this->assertNotNull(app(CheckoutStockService::class)->expiresAt(1));
        $this->assertSame(1, DB::table('products')->value('quantity'));
    }

    public function test_authenticated_server_status_is_required_even_after_valid_sdk_signature(): void
    {
        $counter = 0;
        Http::fake(function (Request $request) use (&$counter) {
            if ($request->url() === self::FRAME) {
                return Http::response(['payment_id' => 'ip_abc']);
            }
            $number = $request['order_number'];
            $responses = [
                'invalid xml',
                $this->xml('wrong-order'),
                $this->xml($number, 'completed', '0', 1),
                $this->xml($number, 'completed', '0', 1230, '840'),
                $this->xml($number, 'completed', '2001'),
                $this->xml($number, 'pre_authorized'),
                $this->xml($number, 'completed', '0', 1230, '978', 'wrong-approval'),
                $this->xml($number),
            ];

            return Http::response($responses[$counter++]);
        });

        $this->start()->assertOk();
        $sdk = $this->sdkResult();
        $this->postJson(self::URL . 'confirm', $this->sdkResult('other_id'), $this->headersForPayment())->assertStatus(422);
        $this->postJson(self::URL . 'confirm', array_merge($sdk, ['approvalCode' => '999999']), $this->headersForPayment())
            ->assertStatus(422)->assertJson(['code' => 'invalid_payment_result']);
        Http::assertSentCount(1);

        for ($i = 0; $i < 7; $i++) {
            $this->postJson(self::URL . 'confirm', $sdk, $this->headersForPayment())
                ->assertStatus(202)->assertJson(['state' => 'pending', 'canRetry' => false]);
            $this->assertSame(8, Order::find(1)->order_status_id);
            $this->assertNotNull(app(CheckoutStockService::class)->expiresAt(1));
        }
        $this->postJson(self::URL . 'confirm', $sdk, $this->headersForPayment())->assertOk()->assertJson(['state' => 'paid']);
        $this->postJson(self::URL . 'confirm', $sdk, $this->headersForPayment())->assertOk()->assertJson(['state' => 'paid']);
        $this->start()->assertJson(['state' => 'paid'])->assertJsonMissing(['paymentId' => 'ip_abc']);
        $this->assertSame(8, $counter);
        $this->assertPaidOnce();
        $this->assertDatabaseHas('order_transactions', ['signature' => $sdk['signature']]);
        Http::assertSent(function (Request $request) {
            return $request->url() === self::CPS && $request['version'] === '1.6' && $request['store_id'] === '456'
                && strlen($request['timestamp']) === 14
                && $request['hash'] === sha1($this->secret . $request['order_number'] . '456978' . $request['timestamp'] . '1.6');
        });
    }

    private function assertPaidOnce(): void
    {
        $this->assertDatabaseHas('orders', ['id' => 1, 'order_status_id' => 3]);
        $this->assertNotNull(Order::find(1)->checkout_processed_at);
        $this->assertDatabaseCount('order_transactions', 1);
        $this->assertDatabaseHas('order_transactions', ['success' => 1, 'amount' => 12.30, 'approval_code' => '123456']);
        $this->assertSame(0, DB::table('products')->value('quantity'));
        $this->assertDatabaseCount('order_notification_deliveries', 2);
        $this->assertNull(app(CheckoutStockService::class)->expiresAt(1));
        Mail::assertNothingSent();
    }

    public function test_decline_releases_stock_and_retry_has_new_order_number_and_another_key(): void
    {
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts) {
            if ($request->url() === self::FRAME) {
                return Http::response(['payment_id' => 'ip_' . ++$attempts]);
            }

            return Http::response($attempts === 1
                ? $this->xml($request['order_number'], 'declined', '1056', 1230, '978', '')
                : $this->xml($request['order_number']));
        });
        $this->start()->assertJson(['paymentId' => 'ip_1']);
        $this->postJson(self::URL . 'status', [], $this->headersForPayment())
            ->assertOk()->assertJson(['state' => 'declined', 'canRetry' => true]);
        $this->assertNull(app(CheckoutStockService::class)->expiresAt(1));
        $this->assertDatabaseHas('order_transactions', ['success' => 0]);
        $this->start()->assertJson(['state' => 'declined']);
        $this->start(str_repeat('a', 24))->assertJson(['paymentId' => 'ip_2']);
        $this->assertSame(2, CorvusPaymentAttempt::distinct()->count('order_number'));
        $this->start()->assertStatus(409)->assertJson(['code' => 'attempt_superseded']);
        $this->postJson(self::URL . 'confirm', $this->sdkResult('ip_1'), $this->headersForPayment())->assertStatus(422);
        $this->postJson(self::URL . 'status', [], $this->headersForPayment())->assertJson(['state' => 'paid']);
        $this->assertPaidOnce();
    }

    public function test_interruption_and_expiry_do_not_release_unknown_payment_and_scheduler_recovers_it(): void
    {
        $offline = true;
        Http::fake(function (Request $request) use (&$offline) {
            if ($request->url() === self::FRAME) {
                return Http::response(['payment_id' => 'ip_abc']);
            }

            return $offline ? Http::response('', 503) : Http::response($this->xml($request['order_number']));
        });
        $this->start()->assertOk();
        $this->travel(11)->minutes();
        $sdk = ['paymentId' => 'ip_abc', 'status' => 'nok', 'errorCode' => '1826', 'displayMessage' => '',
            'signature' => '', 'approvalCode' => ''];
        $this->postJson(self::URL . 'confirm', $sdk, $this->headersForPayment())
            ->assertStatus(202)->assertJson(['state' => 'pending']);
        $this->start(str_repeat('c', 32))->assertStatus(202)->assertJson(['canRetry' => false]);
        $this->assertNotNull(app(CheckoutStockService::class)->expiresAt(1));
        $this->assertDatabaseCount('corvus_payment_attempts', 1);
        $this->assertDatabaseCount('order_transactions', 0);
        $offline = false;
        $this->assertSame('paid', app(CorvusPayments::class)->reconcile(Order::find(1)));
        $this->assertPaidOnce();
    }

    public function test_confirmed_cancellation_and_failed_initialization_never_consume_stock(): void
    {
        Http::fake(function (Request $request) {
            if ($request->url() === self::FRAME) {
                return CorvusPaymentAttempt::count() === 1
                    ? Http::response('gateway unavailable', 503) : Http::response(['payment_id' => 'ip_abc']);
            }

            return Http::response($this->xml($request['order_number'], 'reversed'));
        });
        $this->start()->assertJson(['state' => 'failed', 'canRetry' => true]);
        $this->assertNull(app(CheckoutStockService::class)->expiresAt(1));
        $this->start(str_repeat('d', 32))->assertJson(['state' => 'ready']);
        $this->postJson(self::URL . 'status', [], $this->headersForPayment())->assertJson(['state' => 'cancelled']);
        $this->assertNull(app(CheckoutStockService::class)->expiresAt(1));
        $this->assertDatabaseCount('order_notification_deliveries', 0);
        $this->assertSame(1, DB::table('products')->value('quantity'));
    }

    public function test_web_recovery_uses_existing_merchant_and_does_not_create_mobile_attempt(): void
    {
        Http::fake(function (Request $request) {
            return Http::response($this->xml($request['order_number']));
        });
        $order = Order::find(1);
        $order->forceFill(['source' => 'web', 'payment_code' => 'corvus_wallets'])->save();
        app(CheckoutStockService::class)->reserve(1);
        app(CorvusGateway::class)->bindWebReservation($order);
        $this->assertSame('paid', app(CorvusPayments::class)->reconcile($order));
        $this->assertPaidOnce();
        Http::assertSent(fn (Request $request) => $request->url() === self::CPS
            && $request['store_id'] === '987' && $request['order_number'] === '1');
        $this->assertDatabaseCount('corvus_payment_attempts', 0);
    }

    public function test_another_guest_and_missing_test_config_do_not_create_payments(): void
    {
        Http::fake();
        $this->postJson(self::URL . 'initialize', [], ['X-Order-Token' => str_repeat('z', 64)])->assertNotFound();
        $this->postJson(self::URL . 'initialize', [], ['X-Order-Token' => $this->guestToken])->assertStatus(422);
        config(['mobile_corvus.test.public_key' => 'PK_live_placeholder']);
        $this->withHeader('Accept-Language', 'en')->start()->assertStatus(503)
            ->assertJson(['code' => 'corvus_unavailable', 'message' => 'Card payments are currently unavailable.']);
        config(['mobile_corvus.test.public_key' => 'PK_test_example', 'mobile_corvus.test.certificate' => null]);
        $this->assertFalse(app(CorvusGateway::class)->available());
        $this->assertDatabaseCount('corvus_payment_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_web_order_expires_only_after_two_authenticated_misses_past_deadline(): void
    {
        Http::fake(fn () => Http::response('<trans-status><order-number>1</order-number>'
            . '<response-code>930</response-code><status>not_found</status></trans-status>'));
        $order = Order::find(1);
        $order->forceFill(['source' => 'web'])->save();
        $stock = app(CheckoutStockService::class);
        $stock->reserve(1);
        app(CorvusGateway::class)->bindWebReservation($order);
        $this->artisan('checkout:reconcile')->assertExitCode(0);
        Http::assertNothingSent();
        $this->travel(11)->minutes();
        $this->artisan('checkout:reconcile')->assertExitCode(0);
        $this->artisan('checkout:reconcile')->assertExitCode(0);
        $this->assertNotNull($stock->expiresAt(1));
        $this->travel(61)->seconds();
        $this->artisan('checkout:reconcile')->assertExitCode(0);
        $this->assertNull($stock->expiresAt(1));
        $this->assertDatabaseCount('order_transactions', 0);
        $this->assertDatabaseHas('orders', ['order_status_id' => 7]);
    }

    public function test_no_automatic_release_for_unknown_frame_ttl_or_signed_approval_with_conflicting_cps(): void
    {
        Http::fake(function (Request $request) {
            if ($request->url() === self::FRAME) {
                return Http::response(['payment_id' => 'ip_abc']);
            }

            return Http::response('<trans-status><order-number>' . $request['order_number'] . '</order-number>'
                . '<response-code>930</response-code><status>not_found</status></trans-status>');
        });
        $this->start()->assertOk();
        $this->travel(20)->minutes();
        $this->artisan('checkout:reconcile')->assertExitCode(0);
        $this->travel(2)->minutes();
        $this->artisan('checkout:reconcile')->assertExitCode(0);
        $this->assertNull(DB::table('checkout_reservations')->value('missing_since'));
        config(['mobile_corvus.test.payment_ttl_seconds' => 900]);
        $this->artisan('checkout:reconcile')->assertExitCode(0);
        $this->assertNotNull(DB::table('checkout_reservations')->value('missing_since'));
        $this->postJson(self::URL . 'confirm', $this->sdkResult(), $this->headersForPayment())
            ->assertStatus(202)->assertJson(['state' => 'pending']);
        $this->travel(2)->minutes();
        $this->artisan('checkout:reconcile')->assertExitCode(0);
        $this->assertNotNull(app(CheckoutStockService::class)->expiresAt(1));
        $this->assertDatabaseCount('order_transactions', 0);
        $this->assertDatabaseHas('orders', ['order_status_id' => 8]);
    }

    public function test_no_checkout_with_expired_reservation_before_id_has_been_issued(): void
    {
        Http::fake();
        app(CheckoutStockService::class)->reserve(1);
        $this->travel(11)->minutes();
        $this->artisan('checkout:reconcile')->assertExitCode(0);
        $this->assertNull(app(CheckoutStockService::class)->expiresAt(1));
        $this->start()->assertStatus(409);
        $this->postJson(self::URL . 'status', [], $this->headersForPayment())->assertJson(['state' => 'expired']);
        Http::assertNothingSent();
    }

    public function test_web_reservation_is_session_bound_and_cannot_extend_or_switch_merchants(): void
    {
        Http::fake();
        $order = Order::find(1);
        $order->forceFill(['source' => 'web'])->save();
        $this->postJson(route('checkout.reserve'), ['order_id' => 1])->assertNotFound();
        $this->withSession(['checkout.order.id' => 1]);
        $reserve = fn () => $this->post(route('checkout.reserve'), ['order_id' => 1]);
        $first = $reserve()->assertOk()->assertSee('https://wallet.test.corvuspay.com/checkout/', false);
        $expires = app(CheckoutStockService::class)->expiresAt(1);
        $first->assertSee('name="best_before" value="' . $expires->timestamp . '"', false);
        $this->travel(2)->minutes();
        $reserve()->assertOk()->assertSee('name="best_before" value="' . $expires->timestamp . '"', false);
        $method = Settings::get('payment', 'list.corvus')->first();
        $method->data->test_shop_id = '988';
        Settings::setListItem('payment', 'list.corvus', $method);
        $reserve()->assertRedirect()->assertDontSee('name="signature"', false);
        $this->assertDatabaseHas('checkout_reservations', ['web_merchant' => 'test:987']);
        $method->data->test_shop_id = '987';
        Settings::setListItem('payment', 'list.corvus', $method);
        $this->travel(475)->seconds();
        $reserve()->assertRedirect()->assertDontSee('name="signature"', false);
        Http::assertNothingSent();
    }

    public function test_web_checkout_without_cps_checks_stock_and_signs_without_stranding_it(): void
    {
        Http::fake();
        config(['mobile_corvus.web.test.certificate' => null]);
        $order = Order::findOrFail(1);
        $order->forceFill(['source' => 'web'])->save();
        $post = fn () => $this->postJson(route('checkout.reserve'), ['order_id' => 1]);
        $post()->assertNotFound();
        $this->withSession(['checkout.order.id' => 1]);
        $this->travelTo(now()->startOfMinute());
        $post()->assertOk()->assertSee('name="signature"', false)
            ->assertSee('name="best_before" value="' . now()->addMinutes(10)->timestamp . '"', false);
        $this->assertDatabaseCount('checkout_reservations', 0);
        DB::table('products')->update(['quantity' => 0]);
        $post()->assertRedirect()->assertDontSee('name="signature"', false);
        DB::table('products')->update(['quantity' => 1]);
        app(CheckoutStockService::class)->reserve(1);
        $post()->assertStatus(409)->assertDontSee('name="signature"', false);
        $this->assertDatabaseCount('checkout_reservations', 1);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_web_wallet_without_cps_still_requires_a_signed_return(): void
    {
        Http::fake();
        config(['mobile_corvus.web.test.certificate' => null]);
        Settings::set('payment', 'list.corvus_wallets', [
            'code' => 'corvus_wallets', 'title' => 'Wallet', 'sort_order' => 2, 'status' => true, 'data' => [],
        ]);
        $order = Order::findOrFail(1);
        $order->forceFill(['source' => 'web', 'payment_code' => 'corvus_wallets'])->save();
        $this->withSession(['checkout.order.id' => 1])->post(route('checkout.reserve'), ['order_id' => 1])
            ->assertOk()->assertSee('https://wallet.test.corvuspay.com/checkout/', false)
            ->assertSee('name="store_id" value="987"', false);
        $this->assertDatabaseCount('checkout_reservations', 0);
        $fields = ['order_number' => '1', 'response_code' => '0'];
        $finish = fn ($params) => (new Corvus($order))->finishOrder($order->fresh(),
            \Illuminate\Http\Request::create('/narudzba', 'GET', $params));
        $this->assertFalse($finish($fields));
        $this->assertDatabaseCount('order_transactions', 0);
        $fields['signature'] = hash_hmac('sha256', 'order_number1response_code0', $this->secret);
        $this->assertTrue($finish($fields));
        $this->assertTrue($finish($fields));
        $this->assertDatabaseCount('order_transactions', 1);
        $this->assertDatabaseHas('order_transactions', ['success' => 1]);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_web_form_and_reservation_route_do_not_accept_an_ios_order(): void
    {
        Http::fake();
        $mobile = Order::findOrFail(1);
        $method = Settings::get('payment', 'list.corvus')->first();
        $this->assertSame('', (new Corvus($mobile))->resolveFormView(collect([$method])));
        $this->withSession(['checkout.order.id' => 1])->postJson(route('checkout.reserve'), ['order_id' => 1])
            ->assertStatus(409)->assertDontSee('name="signature"', false);
        Http::assertNothingSent();
    }

    public function test_signed_web_timeout_never_releases_stock_but_explicit_decline_does(): void
    {
        Http::fake();
        $order = Order::find(1);
        $order->forceFill(['source' => 'web'])->save();
        $stock = app(CheckoutStockService::class);
        $stock->reserve(1);
        $corvus = new Corvus($order);
        $callback = function ($code) use ($corvus, $order) {
            $fields = ['order_number' => '1', 'response_code' => $code];
            $fields['signature'] = hash_hmac('sha256', 'order_number1response_code' . $code, $this->secret);
            return $corvus->finishOrder($order->fresh(), \Illuminate\Http\Request::create('/narudzba', 'GET', $fields));
        };
        foreach (['', '930', '1825', '1826', '1827', '2001', '2002'] as $code) {
            $this->assertFalse($callback($code));
            $this->assertNotNull($stock->expiresAt(1));
            $this->assertSame(8, $order->fresh()->order_status_id);
        }
        $this->assertDatabaseCount('order_transactions', 0);
        $this->assertFalse($callback('1056'));
        $this->assertNull($stock->expiresAt(1));
        $this->assertDatabaseHas('order_transactions', ['success' => 0]);
        $this->assertSame(7, $order->fresh()->order_status_id);
        Http::assertNothingSent();
    }

    public function test_web_and_mobile_block_expired_vouchers_before_signing(): void
    {
        Http::fake();
        (require database_path('migrations/2026_08_24_120000_create_gift_vouchers_and_redemptions.php'))->up();
        DB::table('order_total')->insert(['order_id' => 1, 'code' => 'gift_voucher', 'sort_order' => 4, 'value' => -5]);
        DB::table('gift_vouchers')->insert(['initial_amount' => 5, 'balance' => 0, 'recipient_email' => 'test@example.test',
            'status' => 'active']);
        DB::table('gift_voucher_redemptions')->insert(['order_id' => 1, 'amount' => 5, 'gift_voucher_id' => 1,
            'reserved_until' => now()->subMinute()]);
        $this->start()->assertStatus(409)->assertJson(['code' => 'voucher_expired']);
        DB::table('orders')->where('id', 1)->update(['source' => 'web']);
        $this->withSession(['checkout.order.id' => 1])->post(route('checkout.reserve'), ['order_id' => 1])
            ->assertRedirect()->assertDontSee('name="signature"', false);
        $this->assertDatabaseCount('checkout_reservations', 0);
        $this->assertDatabaseCount('corvus_payment_attempts', 0);
        Http::assertNothingSent();
    }
}
