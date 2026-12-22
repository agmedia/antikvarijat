<?php

namespace App\Services;

use App\Exceptions\StockUnavailableException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CheckoutStockService
{
    public function assertCart(array $cart, ?int $ownOrderId = null): void
    {
        $lines = collect($cart['items'] ?? [])->reject(function ($item) {
            return app(GiftVoucherService::class)->isGiftVoucherItem($item);
        })->map(function ($item) {
            return ['product_id' => data_get($item, 'id'), 'quantity' => data_get($item, 'quantity')];
        });

        $this->assertLines($lines, false, $ownOrderId);
    }

    public function assertOrder(int $orderId, bool $lock = false): void
    {
        $this->assertLines(DB::table('order_products')->where('order_id', $orderId)->get(), $lock, $orderId);
    }

    public function reserve(int $orderId): void
    {
        DB::transaction(function () use ($orderId) {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first();
            if (!$order || $order->checkout_processed_at) {
                throw new StockUnavailableException(__('front.checkout.stock_error'));
            }

            $lines = DB::table('order_products')->where('order_id', $orderId)->lockForUpdate()->get();
            $quantities = $this->assertLines($lines, true, $orderId);
            // Once a payment has been offered, retries cannot extend its deadline.
            if ($this->expiresAt($orderId)) {
                return;
            }
            $minutes = max(1, (int) config('mobile.reservation_minutes', 10));
            $expires = now()->addMinutes(($order->source ?? 'web') === 'web' ? min(15, $minutes) : $minutes);
            // A voucher-only card order still needs reconciliation.
            foreach ($quantities ?: [0 => 0] as $productId => $quantity) {
                DB::table('checkout_reservations')->insert([
                    'order_id' => $orderId, 'product_id' => $productId,
                    'quantity' => $quantity, 'expires_at' => $expires,
                ]);
            }
        }, 3);
    }

    public function expiresAt(int $orderId): ?Carbon
    {
        if (!Schema::hasTable('checkout_reservations')) {
            return null;
        }
        $value = DB::table('checkout_reservations')->where('order_id', $orderId)
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->value('expires_at');

        return $value ? Carbon::parse($value) : null;
    }

    /** Caller holds the order lock and has confirmed failure or consumed stock. */
    public function release(int $orderId): void
    {
        if (Schema::hasTable('checkout_reservations')) {
            DB::table('checkout_reservations')->where('order_id', $orderId)->delete();
        }
    }

    public function available(array $productIds, bool $lock = false, ?int $ownOrderId = null): array
    {
        if (!$productIds) {
            return [];
        }
        // Every channel locks the product rows in the same order, including for the
        // first sale when there are no reservations yet. Use current reads for both.
        $products = DB::table('products')->whereIn('id', $productIds)->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['id', 'quantity', 'status']);
        $available = [];
        foreach ($products as $product) {
            $available[$product->id] = (int) $product->status === 1 ? max(0, (int) $product->quantity) : 0;
        }

        return $this->afterReservations($available, $lock, $ownOrderId);
    }

    /** Deduct all pending holds in one read from stock already loaded by product ID. */
    public function afterReservations(array $available, bool $lock = false, ?int $ownOrderId = null): array
    {
        if ($available && Schema::hasTable('checkout_reservations')) {
            // Time alone cannot establish that a payment did not go through.
            $held = DB::table('checkout_reservations')->whereIn('product_id', array_keys($available))
                ->when($ownOrderId, fn ($query) => $query->where('order_id', '!=', $ownOrderId))
                ->orderBy('product_id')->when($lock, fn ($query) => $query->lockForUpdate())
                ->get(['product_id', 'quantity']);
            foreach ($held as $row) {
                $available[$row->product_id] = max(0, ($available[$row->product_id] ?? 0) - $row->quantity);
            }
        }

        return $available;
    }

    private function assertLines($lines, bool $lock, ?int $ownOrderId): array
    {
        $quantities = [];
        foreach ($lines as $line) {
            $id = (int) data_get($line, 'product_id');
            $quantity = (int) data_get($line, 'quantity');
            if ($id < 1 || $quantity < 1) {
                throw new StockUnavailableException(__('front.checkout.stock_error'));
            }
            $quantities[$id] = ($quantities[$id] ?? 0) + $quantity;
        }

        $available = $this->available(array_keys($quantities), $lock, $ownOrderId);
        foreach ($quantities as $id => $quantity) {
            if (($available[$id] ?? 0) < $quantity) {
                throw new StockUnavailableException(__('front.checkout.stock_error'));
            }
        }

        return $quantities;
    }
}
