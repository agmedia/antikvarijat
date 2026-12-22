<?php

namespace Tests\Feature;

use App\Models\Front\AgCart;
use App\Models\Front\Catalog\Product;
use App\Models\Front\Checkout\Order;
use Carbon\Carbon;
use Darryldecode\Cart\CartCondition;
use Darryldecode\Cart\Facades\CartFacade as Cart;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class CartPriceConsistencyTest extends TestCase
{
    private const CART_ID = 'price-consistency';

    protected function setUp(): void
    {
        parent::setUp();
        config(['settings.special_action.start' => null, 'price_lists.enabled' => false]);
        Cache::forever('currency_secondary', false);
        Carbon::setTestNow('2026-11-15 23:59:00');
        app()->setLocale('hr');

        Schema::create('orders', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->decimal('total', 15, 4)->default(0);
            $table->timestamps();
        });
        Schema::create('order_products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name');
            $table->unsignedInteger('quantity');
            $table->decimal('org_price', 15, 4);
            $table->unsignedInteger('discount');
            $table->decimal('price', 15, 4);
            $table->decimal('total', 15, 4);
            $table->timestamps();
        });
        Schema::create('order_total', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('order_id');
            $table->string('code');
            $table->string('title');
            $table->decimal('value', 15, 4);
            $table->unsignedInteger('sort_order');
            $table->timestamps();
        });
        Schema::create('product_actions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('group');
            $table->string('coupon')->nullable();
            $table->boolean('status')->default(true);
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('price', 15, 4);
            $table->decimal('special', 15, 4)->nullable();
            $table->unsignedBigInteger('action_id')->nullable();
            $table->dateTime('special_from')->nullable();
            $table->dateTime('special_to')->nullable();
            $table->boolean('status')->default(true);
            $table->unsignedInteger('quantity')->default(10);
            $table->timestamps();
        });
        DB::table('orders')->insert(['id' => 1, 'total' => 0]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @dataProvider expiredOrderCarts */
    public function test_expired_discounts_are_removed_before_totals_and_order_storage(
        float $price,
        float $special,
        array $otherPrices,
        float $expectedTotal
    ): void {
        $this->addItem(1, $price, $special, $special - $price);
        Carbon::setTestNow('2026-11-16 00:51:41');
        foreach ($otherPrices as $index => $otherPrice) {
            $this->addItem($index + 2, $otherPrice, $otherPrice * 0.8);
        }

        $snapshot = (new AgCart(self::CART_ID))->get();

        $this->assertEquals($expectedTotal, $snapshot['subtotal']);
        $this->assertEquals($expectedTotal, $snapshot['total']);
        $this->assertFalse($snapshot['items']->get(1)->hasConditions());
        $this->persistSnapshot($snapshot);
        $this->assertDatabaseHas('order_products', ['product_id' => 1, 'price' => $price, 'discount' => 0]);
        $this->assertStoredTotalsMatch($expectedTotal);
    }

    public function expiredOrderCarts(): array
    {
        return [
            'Kum retained in cart before midnight' => [15, 12, [13, 6], 34],
            'Fama retained in cart before midnight' => [10, 8, [9, 12, 8, 9, 8], 56],
        ];
    }

    public function test_order_uses_the_calculated_snapshot_if_promotion_expires_during_storage(): void
    {
        $this->addItem(1, 15, 12, -3, 2);
        $snapshot = (new AgCart(self::CART_ID))->get();
        $this->assertEquals(24, $snapshot['total']);

        Carbon::setTestNow('2026-11-16 00:00:01');
        $this->persistSnapshot($snapshot);

        $this->assertDatabaseHas('order_products', [
            'product_id' => 1, 'org_price' => 15, 'price' => 12, 'total' => 24, 'discount' => 20,
        ]);
        $this->assertStoredTotalsMatch(24);
    }

    public function test_active_coupon_promotion_does_not_discount_order_without_the_coupon(): void
    {
        $this->addItem(1, 15, 12, null, 1, 'BOOK20');
        $snapshot = (new AgCart(self::CART_ID))->get();
        $this->assertEquals(15, $snapshot['total']);
        $this->persistSnapshot($snapshot);

        $this->assertDatabaseHas('order_products', ['product_id' => 1, 'price' => 15, 'discount' => 0]);
        $this->assertStoredTotalsMatch(15);
    }

    public function test_changing_coupon_refreshes_existing_cart_items(): void
    {
        $this->addItem(1, 15, 12, null, 1, 'BOOK20');
        $cart = new AgCart(self::CART_ID);
        $this->assertEquals(15, $cart->get()['total']);

        session([config('session.cart') . '_coupon' => 'BOOK20']);
        $this->assertEquals(12, $cart->get()['total']);

        session()->forget(config('session.cart') . '_coupon');
        $snapshot = $cart->get();
        $this->assertEquals(15, $snapshot['total']);
        $this->persistSnapshot($snapshot);
        $this->assertStoredTotalsMatch(15);
    }

    public function test_scheduled_promotion_starts_for_an_item_already_in_the_cart(): void
    {
        $product = $this->addItem(1, 15, 12);
        $product->special_from = '2026-11-16 00:00:00';
        $product->special_to = '2026-11-17 00:00:00';
        $product->save();
        $cart = new AgCart(self::CART_ID);
        $this->assertEquals(15, $cart->get()['total']);

        Carbon::setTestNow('2026-11-16 00:00:01');
        $snapshot = $cart->get();
        $this->assertEquals(12, $snapshot['total']);
        $this->persistSnapshot($snapshot);
        $this->assertStoredTotalsMatch(12);
    }

    public function test_new_catalogue_promotion_applies_to_books_added_before_and_after_activation(): void
    {
        $prices = [1 => 16, 2 => 22, 3 => 15, 4 => 22, 5 => 18];
        foreach ($prices as $id => $price) {
            DB::table('products')->insert(['id' => $id, 'name' => 'Knjiga ' . $id, 'price' => $price]);
        }

        $cart = new AgCart(self::CART_ID);
        $this->addStoredItem(1);
        $this->addStoredItem(2);
        $this->assertEquals(38, $cart->get()['subtotal']);

        $actionId = DB::table('product_actions')->insertGetId(['group' => 'all']);
        DB::table('products')->update(['action_id' => $actionId, 'special' => DB::raw('ROUND(price * 0.8, 2)')]);
        $this->addStoredItem(3);
        $this->addStoredItem(4);
        $this->addStoredItem(5);

        $snapshot = $cart->get();
        $this->assertEqualsWithDelta(74.40, $snapshot['subtotal'], 0.0001);
        $this->assertEqualsWithDelta(74.40, $snapshot['total'], 0.0001);
        $this->persistSnapshot($snapshot);
        foreach ([1 => 12.80, 2 => 17.60, 3 => 12, 4 => 17.60, 5 => 14.40] as $id => $price) {
            $this->assertDatabaseHas('order_products', [
                'product_id' => $id, 'org_price' => $prices[$id], 'price' => $price, 'discount' => 20,
            ]);
        }
        $this->assertStoredTotalsMatch(74.40);
    }

    public function test_removing_a_catalogue_promotion_clears_the_discount_on_an_existing_cart_item(): void
    {
        $this->addItem(1, 15, 12, -3);
        $cart = new AgCart(self::CART_ID);
        $this->assertEquals(12, $cart->get()['total']);

        DB::table('products')->where('id', 1)->update([
            'special' => null, 'special_from' => null, 'special_to' => null, 'action_id' => null,
        ]);
        $snapshot = $cart->get();
        $this->assertFalse($snapshot['items']->get(1)->hasConditions());
        $this->assertEquals(15, $snapshot['total']);
        $this->persistSnapshot($snapshot);
        $this->assertDatabaseHas('order_products', ['product_id' => 1, 'price' => 15, 'discount' => 0]);
        $this->assertStoredTotalsMatch(15);
    }

    public function test_updated_base_price_and_discount_are_applied_together_without_changing_quantity(): void
    {
        $this->addItem(1, 15, 12, -3, 2);
        $cart = new AgCart(self::CART_ID);
        $this->assertEquals(24, $cart->get()['total']);

        DB::table('products')->where('id', 1)->update(['price' => 10, 'special' => 8]);
        $snapshot = $cart->get();
        $this->assertEquals(16, $snapshot['total']);
        $this->persistSnapshot($snapshot);
        $this->assertDatabaseHas('order_products', [
            'product_id' => 1, 'quantity' => 2, 'org_price' => 10, 'price' => 8, 'discount' => 20, 'total' => 16,
        ]);
        $this->assertStoredTotalsMatch(16);
    }

    public function test_fractional_prices_and_quantities_use_the_same_cart_calculation(): void
    {
        $this->addItem(1, 12.5, 10, -2.5, 3);
        $snapshot = (new AgCart(self::CART_ID))->get();
        $this->persistSnapshot($snapshot);

        $this->assertDatabaseHas('order_products', [
            'product_id' => 1, 'org_price' => 12.5, 'price' => 10, 'total' => 30, 'discount' => 20,
        ]);
        $this->assertStoredTotalsMatch(30);
    }

    private function addItem(int $id, float $price, float $special, ?float $discount = null, int $quantity = 1, ?string $coupon = null): Product
    {
        $actionId = $coupon ? DB::table('product_actions')->insertGetId(['group' => 'all', 'coupon' => $coupon]) : null;
        DB::table('products')->insert([
            'id' => $id, 'name' => 'Knjiga ' . $id, 'price' => $price, 'special' => $special,
            'action_id' => $actionId,
            'special_from' => '2026-11-10 00:00:00', 'special_to' => '2026-11-16 00:00:00',
        ]);

        return $this->addStoredItem($id, $discount, $quantity);
    }

    private function addStoredItem(int $id, ?float $discount = null, int $quantity = 1): Product
    {
        $product = Product::with('action')->findOrFail($id);
        $product->setAppends([]);
        Cart::session(self::CART_ID)->add([
            'id' => $id, 'name' => $product->name, 'price' => $product->price, 'quantity' => $quantity,
            'associatedModel' => $product,
            'conditions' => $discount === null ? [] : new CartCondition([
                'name' => 'Akcija', 'type' => 'promo', 'value' => $discount,
            ]),
        ]);

        return $product;
    }

    private function persistSnapshot(array $snapshot): void
    {
        $order = new Order(['cart' => $snapshot]);
        foreach (['updateProducts', 'updateTotal'] as $methodName) {
            $method = new ReflectionMethod(Order::class, $methodName);
            $method->setAccessible(true);
            $method->invoke($order, 1);
        }
    }

    private function assertStoredTotalsMatch(float $expected): void
    {
        $this->assertEquals($expected, DB::table('order_products')->sum('total'));
        $this->assertEquals($expected, DB::table('order_total')->where('code', 'subtotal')->value('value'));
        $this->assertEquals($expected, DB::table('order_total')->where('code', 'total')->value('value'));
        $this->assertEquals($expected, DB::table('orders')->where('id', 1)->value('total'));
    }
}
