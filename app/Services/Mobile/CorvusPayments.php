<?php

namespace App\Services\Mobile;

use App\Exceptions\GiftVoucherUnavailableException;
use App\Exceptions\MobileException;
use App\Exceptions\StockUnavailableException;
use App\Models\Back\Orders\Order;
use App\Models\Back\Orders\Transaction;
use App\Models\Back\Settings\Settings;
use App\Models\CorvusPaymentAttempt as Attempt;
use App\Services\CheckoutFinalizationService;
use App\Services\CheckoutStockService;
use App\Services\GiftVoucherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CorvusPayments
{
    private CorvusGateway $gateway;
    private CheckoutStockService $stock;

    public function __construct(CorvusGateway $gateway, CheckoutStockService $stock)
    {
        $this->gateway = $gateway;
        $this->stock = $stock;
    }

    public function initialize(Order $order, string $key): array
    {
        if (!$this->gateway->available()) {
            throw new MobileException('corvus_unavailable', 'Kartično plaćanje trenutačno nije dostupno.', 503,
                'Card payments are currently unavailable.');
        }

        $hash = hash('sha256', $key);
        // Commit the exclusive claim before making an external call. A concurrent
        // request can see the claim but can never perform the same call.
        [$locked, $attempt, $start] = DB::transaction(function () use ($order, $hash) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertMobileOrder($locked);
            $attempt = $this->latest($locked);
            if ($attempt && ($attempt->state === 'paid' || $attempt->request_hash === $hash)) {
                return [$locked, $attempt, false];
            }
            if ($attempt && Attempt::where('order_id', $locked->id)->where('request_hash', $hash)->exists()) {
                throw new MobileException('attempt_superseded', 'Već postoji noviji pokušaj plaćanja.', 409,
                    'There is a newer payment attempt.');
            }
            if ($attempt && $attempt->active()) {
                return [$locked, $attempt, false];
            }

            $this->assertCanStart($locked, $attempt);
            $this->gateway->billingCountry($locked);

            try {
                app(GiftVoucherService::class)->assertReservedForPayment($locked);
                $this->stock->reserve($locked->id);
            } catch (GiftVoucherUnavailableException $e) {
                throw new MobileException('voucher_expired', 'Ponovno obračunajte poklon bon u košarici.', 409,
                    'Please apply your gift voucher again in the cart.');
            } catch (StockUnavailableException $e) {
                throw new MobileException('stock_unavailable', 'Knjiga više nije dostupna u traženoj količini.', 409,
                    'The requested quantity is no longer available.');
            }

            $locked->update(['order_status_id' => config('settings.order.status.unfinished')]);
            $attempt = Attempt::create([
                'order_id' => $locked->id,
                'request_hash' => $hash,
                'order_number' => 'IOS-' . bin2hex(random_bytes(16)),
                'environment' => 'test',
                'store_id' => (string) config('mobile_corvus.test.store_id'),
                'amount_cents' => $this->cents($locked),
                'state' => 'initializing',
                'expires_at' => $this->stock->expiresAt($locked->id) ?: now()->addMinutes($this->lifetime()),
            ]);

            return [$locked, $attempt, true];
        }, 3);

        if ($start) {
            $paymentId = $this->gateway->initialize($locked, $attempt);
            $attempt = DB::transaction(function () use ($attempt, $paymentId) {
                $order = Order::query()->lockForUpdate()->findOrFail($attempt->order_id);
                $attempt->refresh();
                if ($attempt->state !== 'initializing') {
                    return $attempt;
                }

                // No payment ID has reached the client yet. A failed initialization
                // cannot submit card data, and can safely release its reservation.
                if (!$paymentId || $attempt->expires_at->isPast() || !$this->payable($order)
                    || $this->cents($order) !== $attempt->amount_cents) {
                    $this->abandon($order, $attempt, $paymentId ? 'expired' : 'failed');
                } else {
                    $attempt->update(['state' => 'ready', 'payment_id' => $paymentId, 'issued_at' => now()]);
                }

                return $attempt;
            }, 3);
        }

        $state = $attempt->state;
        if ($state === 'ready' && ($attempt->expires_at->isPast() || !$this->payable($locked)
            || $this->cents($locked) !== $attempt->amount_cents
            || $attempt->store_id !== (string) config('mobile_corvus.test.store_id'))) {
            $state = 'pending';
        }

        $result = $this->present($locked, $attempt, $state);
        if ($state === 'ready') {
            $result += [
                'paymentId' => $attempt->payment_id,
                'publicKey' => config('mobile_corvus.test.public_key'),
                'environment' => $attempt->environment,
            ];
        }

        return $result;
    }

    public function check(Order $order, ?array $sdk = null): array
    {
        $this->assertMobileOrder($order);
        $attempt = $sdk === null ? $this->latest($order) : $this->recordResult($order, $sdk);

        $state = $this->reconcile($order);
        $current = $this->latest($order);
        if (optional($current)->id !== optional($attempt)->id) {
            $state = 'pending';
        }

        return $this->present($order->fresh(), $current, $state);
    }

    private function recordResult(Order $order, array $sdk): Attempt
    {
        return DB::transaction(function () use ($order, $sdk) {
            // Serialize SDK evidence with scheduler decisions and new attempts.
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $attempt = $this->latest($locked);
            if (!$attempt || !$this->gateway->validResult($attempt, $sdk)) {
                throw new MobileException('invalid_payment_result', 'Rezultat plaćanja nije valjan.', 422,
                    'Invalid payment result.');
            }
            if ($attempt->active() && $attempt->sdk_approval === null) {
                // Never offer this ID for another finishPayment call.
                $attempt->state = 'pending';
                if ($sdk['status'] === 'ok') {
                    $attempt->sdk_approval = $sdk['approvalCode'];
                    $attempt->sdk_signature = $sdk['signature'];
                }
                $attempt->save();
            }

            return $attempt;
        }, 3);
    }

    /** Called from both the app and the expiry/recovery command. */
    public function reconcile(Order $order): string
    {
        if (!in_array($order->payment_code, ['corvus', 'corvus_wallets'], true)
            || !in_array($order->source, ['web', 'ios'], true)) {
            return 'uninitialized';
        }

        $mobile = $order->source === 'ios';
        $attempt = $mobile ? $this->latest($order) : null;
        if ($mobile && (!$attempt || $attempt->state === 'initializing')) {
            return $this->beforePaymentId($order);
        }

        if ($attempt && !$attempt->active() && $attempt->state !== 'paid') {
            return $attempt->state;
        }
        if ($this->wasPaid($order)) {
            return $this->finalizePaid($order);
        }
        if (!$this->payable($order)) {
            return 'pending';
        }

        // A timeout or an unsigned SDK failure proves nothing about payment.
        // Query outside the transaction, then lock again and compare the snapshot.
        $result = $this->gateway->status($order, $attempt);
        $state = DB::transaction(function () use ($order, $result, $attempt) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($this->wasPaid($locked)) {
                return 'paid';
            }
            if (!$this->payable($locked) || $order->source !== $locked->source
                || $order->payment_code !== $locked->payment_code || $this->cents($locked) !== $this->cents($order)) {
                return 'pending';
            }

            if ($attempt) {
                $latest = $this->latest($locked);
                if (!$latest || $attempt->id !== $latest->id || !$latest->active()) {
                    return $latest && !$latest->active() ? $latest->state : 'pending';
                }
                $attempt = $latest;
                $attempt->checked_at = now();
                if ($attempt->expires_at->isPast()) {
                    $attempt->state = 'pending';
                }
                $attempt->save();
                if ($this->cents($locked) !== $attempt->amount_cents) {
                    return 'pending';
                }
            }

            if ($attempt && $attempt->sdk_approval !== null && (($result['state'] ?? '') !== 'paid'
                || !hash_equals($result['approval'], $attempt->sdk_approval))) {
                return 'pending';
            }

            if (($result['state'] ?? '') === 'missing') {
                return $this->missing($locked, $attempt);
            }
            DB::table('checkout_reservations')->where('order_id', $locked->id)
                ->whereNotNull('missing_since')->update(['missing_since' => null]);
            if (!$result) {
                return 'pending';
            }

            $paid = $result['state'] === 'paid';
            $transaction = Transaction::firstOrNew(['order_id' => $locked->id]);
            if ($transaction->success) {
                return 'pending';
            }
            $transaction->fill([
                'success' => $paid ? 1 : 0,
                'amount' => $locked->total,
                'datetime' => now(),
                'signature' => $attempt->sdk_signature ?? '',
                'pg_order_id' => $result['reference'] ?: optional($attempt)->order_number,
                'approval_code' => $result['approval'] ?: null,
                'payment_type' => $attempt ? 'corvus_frame' : $locked->payment_code,
                'lang' => $locked->locale === 'en' ? 'en' : 'hr',
                'error' => $paid ? null : $result['state'] . ' ' . $result['code'],
            ])->save();

            if ($attempt) {
                $attempt->update([
                    'state' => $result['state'],
                    'response_code' => $result['code'],
                    'reference' => $result['reference'] ?: null,
                ]);
            }
            $locked->update(['order_status_id' => config('settings.order.status.' . ($paid ? 'paid' : 'declined'))]);
            if (!$paid) {
                $this->release($locked);
            }

            return $result['state'];
        }, 3);

        return $state === 'paid' ? $this->finalizePaid($order->fresh()) : $state;
    }

    // Code 930 is meaningful only after the signed web form or the issued
    // payment ID can no longer be submitted. Require a second matching check.
    private function missing(Order $order, ?Attempt $attempt): string
    {
        $expiry = $this->stock->expiresAt($order->id);
        if (!$expiry || !$expiry->isPast() || $order->transactions()->where('success', 1)->exists()) {
            return 'pending';
        }
        if ($attempt) {
            $ttl = (int) config('mobile_corvus.test.payment_ttl_seconds');
            if ($ttl <= 0 || !$attempt->issued_at || !$attempt->issued_at->copy()->addSeconds($ttl)->isPast()) {
                return 'pending';
            }
        }

        $reservation = DB::table('checkout_reservations')->where('order_id', $order->id);
        $first = $reservation->lockForUpdate()->value('missing_since');
        if (!$first) {
            $reservation->update(['missing_since' => now()]);
            return 'pending';
        }
        if (now()->subMinute()->lt($first)) {
            return 'pending';
        }

        $this->abandon($order, $attempt, 'expired');
        return 'expired';
    }

    private function beforePaymentId(Order $order): string
    {
        return DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $attempt = $this->latest($locked);
            if ($attempt && $attempt->state !== 'initializing') {
                return 'pending';
            }
            if (!$attempt && (int) $locked->order_status_id === (int) config('settings.order.status.declined')) {
                return 'expired';
            }
            $expires = $attempt ? $attempt->expires_at : $this->stock->expiresAt($locked->id);
            if ($expires && $expires->isPast() && $this->payable($locked)) {
                $this->abandon($locked, $attempt, 'expired');

                return 'expired';
            }

            return $attempt ? 'initializing' : 'uninitialized';
        }, 3);
    }

    private function abandon(Order $order, ?Attempt $attempt, string $state): void
    {
        if ($attempt) {
            $attempt->update(['state' => $state]);
        }
        if ($this->payable($order) && !$this->wasPaid($order)) {
            $order->update(['order_status_id' => config('settings.order.status.declined')]);
            $this->release($order);
        }
    }

    private function release(Order $order): void
    {
        $this->stock->release($order->id);
        app(GiftVoucherService::class)->releaseRedemption($order, 'corvus_not_paid');
    }

    private function finalizePaid(Order $order): string
    {
        if (!$order->checkout_processed_at && (int) $order->order_status_id === (int) config('settings.order.status.paid')) {
            app(CheckoutFinalizationService::class)->finalize($order);
        }

        return 'paid';
    }

    private function assertMobileOrder(Order $order): void
    {
        if ($order->source !== 'ios' || $order->payment_code !== 'corvus' || $this->cents($order) < 1) {
            throw new MobileException('invalid_payment_method', 'Za ovu narudžbu kartično plaćanje nije moguće.', 409,
                'This order cannot be paid by card.');
        }
    }

    private function assertCanStart(Order $order, ?Attempt $attempt): void
    {
        if (!$this->payable($order) || $order->transactions()->where('success', 1)->exists()
            || ($attempt && !$this->canRetry($order, $attempt))
            || (!$attempt && (int) $order->order_status_id !== (int) config('settings.order.status.unfinished'))
            || $order->created_at->copy()->addMinutes($this->lifetime())->isPast()
            || !data_get(Settings::get('payment', 'list.corvus')->first(), 'status')) {
            throw new MobileException('payment_unavailable', 'Plaćanje nije moguće. Provjerite narudžbu.', 409,
                'Payment unavailable. Please check the order.');
        }
    }

    private function lifetime(): int
    {
        return max(1, (int) config('mobile.reservation_minutes', 10));
    }

    private function payable(Order $order): bool
    {
        return !$order->checkout_processed_at && in_array((int) $order->order_status_id, [
            (int) config('settings.order.status.unfinished'), (int) config('settings.order.status.declined'),
        ], true);
    }

    private function wasPaid(Order $order): bool
    {
        return in_array((int) $order->order_status_id, [
            (int) config('settings.order.status.paid'), (int) config('settings.order.status.send'),
        ], true) && $order->transactions()->where('success', 1)->exists();
    }

    private function canRetry(Order $order, Attempt $attempt): bool
    {
        return in_array($attempt->state, ['declined', 'cancelled', 'failed'], true)
            && $attempt->amount_cents === $this->cents($order)
            && $this->payable($order) && $order->created_at->copy()->addMinutes($this->lifetime())->isFuture()
            && (!Schema::hasTable('gift_voucher_redemptions') || !$order->giftVoucherRedemptions()->exists());
    }

    private function cents(Order $order): int
    {
        return (int) round($order->total * 100);
    }

    private function latest(Order $order): ?Attempt
    {
        return Attempt::where('order_id', $order->id)->latest('id')->first();
    }

    private function present(Order $order, ?Attempt $attempt, string $state): array
    {
        return [
            'orderId' => (int) $order->id,
            'attemptId' => optional($attempt)->id,
            'state' => $state,
            'amountCents' => $attempt ? $attempt->amount_cents : $this->cents($order),
            'currency' => 'EUR',
            'expiresAt' => $attempt ? $attempt->expires_at->toIso8601String() : null,
            'canRetry' => $attempt && $this->canRetry($order, $attempt),
        ];
    }
}
