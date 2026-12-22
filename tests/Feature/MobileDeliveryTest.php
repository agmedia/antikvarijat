<?php

namespace Tests\Feature;

use App\Models\Back\Orders\Order;
use App\Models\Front\Checkout\Payment\GiftVoucher;
use App\Services\GiftVoucherService;
use App\Services\Mobile\CheckoutQuote;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class MobileDeliveryTest extends MobileQuoteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        require_once database_path('migrations/2020_11_07_114044_create_orders_table.php');
        (new \CreateOrdersTable())->up();
        Schema::table('orders', function (Blueprint $table) {
            $table->string('source');
            $table->string('payment_state');
            $table->string('shipping_state');
        });
        DB::table('orders')->insert([
            'id' => 1, 'source' => 'ios', 'order_status_id' => 1, 'tracking_code' => '',
            'payment_fname' => 'Ana', 'payment_lname' => 'Horvat', 'payment_address' => 'Ilica 1',
            'payment_zip' => '10000', 'payment_city' => 'Zagreb', 'payment_state' => 'Croatia',
            'payment_phone' => '0912345678', 'payment_email' => 'buyer@example.test', 'payment_method' => 'BANK',
            'shipping_fname' => 'Ivo', 'shipping_lname' => 'Test', 'shipping_address' => 'Ilica 2',
            'shipping_zip' => '10000', 'shipping_city' => 'Zagreb', 'shipping_state' => 'Croatia',
            'shipping_phone' => '0911234567', 'shipping_email' => 'recipient@example.test', 'shipping_method' => 'GLS',
            'company' => 'Primjer', 'oib' => '00000000000',
        ]);
    }

    public function test_admin_recipient_edit_preserves_the_original_mobile_billing_address_and_r1_details(): void
    {
        $request = new Request([
            'fname' => 'Petar', 'lname' => 'Test', 'address' => 'Trg 1', 'zip' => '6000',
            'city' => 'Koper', 'state' => 'Slovenia', 'email' => 'new@example.test', 'phone' => '1234567',
            'payment' => 'bank', 'shipping' => 'gls_world',
            'items' => json_encode([['id' => 1, 'name' => 'Knjiga', 'quantity' => 1, 'price' => 25, 'org_price' => 25, 'total' => 25]]),
            'sums' => json_encode([['code' => 'total', 'value' => 25]]),
        ]);
        Order::findOrFail(1)->validateRequest($request)->store(1);
        $this->assertDatabaseHas('orders', [
            'id' => 1, 'payment_fname' => 'Ana', 'payment_address' => 'Ilica 1', 'payment_state' => 'Croatia',
            'payment_email' => 'buyer@example.test', 'company' => 'Primjer', 'oib' => '00000000000',
            'shipping_fname' => 'Petar', 'shipping_address' => 'Trg 1', 'shipping_state' => 'Slovenia',
            'shipping_email' => 'new@example.test',
        ]);
    }

    public function test_voucher_order_reserves_and_completes_from_the_snapshot_after_the_quote_session_is_gone(): void
    {
        DB::table('gift_vouchers')->insert([
            'balance' => 30, 'initial_amount' => 30, 'code_hash' => hash('sha256', 'GIFT-CODE'),
            'recipient_email' => 'buyer@example.test', 'status' => 'active',
        ]);
        $snapshot = app(CheckoutQuote::class)->forOrder([
            'shippingCode' => 'gls', 'paymentCode' => 'gift_voucher', 'coupon' => 'GIFT-CODE',
        ] + self::PAYLOAD, ['state' => 'Croatia', 'zip' => '10000']);
        $this->assertNull(session(config('session.cart')));
        $vouchers = app(GiftVoucherService::class);
        $vouchers->syncOrder(1, $snapshot);
        $this->assertDatabaseHas('gift_voucher_redemptions', ['order_id' => 1, 'status' => 'reserved', 'amount' => 29.5]);
        $order = Order::findOrFail(1);
        $order->update(['payment_code' => 'gift_voucher', 'total' => $snapshot['cart']['total']]);
        $this->assertTrue((new GiftVoucher($order))->finishOrder($order));
        $vouchers->completeCheckout($order->fresh());
        $this->assertDatabaseHas('gift_voucher_redemptions', ['order_id' => 1, 'status' => 'redeemed']);
        $this->assertDatabaseHas('gift_vouchers', ['balance' => 0.5]);
        Mail::assertNothingSent();
    }
}
