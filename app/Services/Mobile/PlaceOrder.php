<?php

namespace App\Services\Mobile;

use App\Actions\Fortify\PasswordValidationRules;
use App\Exceptions\GiftVoucherUnavailableException;
use App\Exceptions\MobileException;
use App\Exceptions\StockUnavailableException;
use App\Models\Back\Orders\Order;
use App\Models\Front\Checkout\Order as CheckoutOrder;
use App\Models\User;
use App\Services\CheckoutAccountService;
use App\Services\CheckoutFinalizationService;
use App\Services\CheckoutStockService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Features;

final class PlaceOrder
{
    use PasswordValidationRules;

    public function place(Request $request): array
    {
        $customer = $request->user();
        $idempotency = (string) $request->header('Idempotency-Key');
        if (!preg_match('/^[A-Za-z0-9._:-]{16,128}$/D', $idempotency)) {
            throw new MobileException('invalid_idempotency_key', 'Potreban je valjan Idempotency-Key.', 422,
                'A valid Idempotency-Key is required.');
        }

        $payload = $request->json()->all();
        $key = hash('sha256', ($customer ? 'user'.$customer->id : 'guest').':'.$idempotency);
        $digest = hash_hmac('sha256', json_encode($this->canonical($payload), JSON_THROW_ON_ERROR), config('app.key'));
        // A guest can recover the same capability after a dropped response. Only its digest is stored.
        $token = $customer ? null : hash_hmac('sha256', 'ios-order:'.$key.':'.$digest, config('app.key'));
        $meta = compact('key', 'digest') + ['tokenHash' => $token ? hash('sha256', $token) : null];
        $existing = Order::where('mobile_key', $key)->first();
        if ($existing) {
            return $this->replay($existing, $digest, $token);
        }

        $input = Validator::make($payload, [
            'billingAddress' => 'required|array',
            'shippingAddress' => 'sometimes|required|array',
            'terms' => 'required|accepted',
            'note' => 'nullable|string|max:1000',
            'register' => 'sometimes|boolean',
            'expectedTotalCents' => 'sometimes|integer|min:0',
        ])->validate();
        $billing = $this->address($input['billingAddress']);
        $shipping = isset($input['shippingAddress']) ? $this->address($input['shippingAddress']) : $billing;
        $register = !empty($input['register']);
        if ($register) {
            abort_if($customer || !Features::enabled(Features::registration()), 403);
            Validator::make($payload, ['password' => array_merge($this->passwordRules(), ['max:1024'])])->validate();
        }

        try {
            // Complete external delivery lookups before taking stock locks.
            $snapshot = app(CheckoutQuote::class)->forOrder($payload, $shipping);
            if (isset($input['expectedTotalCents']) && (int) $input['expectedTotalCents'] !== $snapshot['quote']['totalCents']) {
                throw new MobileException('total_changed', 'Iznos se promijenio. Ponovno provjerite košaricu.', 409,
                    'The total changed. Review your cart again.');
            }
            $order = DB::transaction(function () use ($snapshot, $input, $billing, $shipping, $customer, $meta, $register, $payload) {
                if ($register) {
                    if (User::where('email', $billing['email'])->exists()) {
                        $this->emailInUse();
                    }
                    $customer = app(CheckoutAccountService::class)->create($billing, $payload['password']);
                    $customer->details->update(['house_number' => $billing['house_number']]);
                }
                $locker = $snapshot['locker'];
                $comment = $locker ? str_replace('_', ' ', implode(', ', [
                    $locker['name'], $locker['street'], $locker['zip'].' '.$locker['city'],
                ])).'_'.$locker['id'] : '';
                $checkout = (new CheckoutOrder())->createFrom([
                    'cart' => $snapshot['cart'], 'payment' => $snapshot['payment'], 'shipping' => $snapshot['shipping'],
                    'address' => $billing, 'shipping_address' => $shipping, 'comment' => $comment,
                    'napomena' => $input['note'] ?? '', 'order_status_id' => config('settings.order.status.unfinished'),
                ], $customer ? $customer->id : 0, $meta);
                $order = $checkout->getData();

                if ($order->payment_code === 'corvus') {
                    app(CheckoutStockService::class)->reserve($order->id);
                } else {
                    app(CheckoutStockService::class)->assertOrder($order->id, true);
                    if (!$checkout->finish(request())) {
                        throw new MobileException('payment_unavailable', 'Plaćanje nije moguće.', 409, 'Payment unavailable.');
                    }
                    app(CheckoutFinalizationService::class)->finalize($order->refresh());
                }

                return $order->refresh();
            }, 3);
        } catch (QueryException | StockUnavailableException | GiftVoucherUnavailableException $e) {
            // A concurrent request can win the unique key while this one is still pricing.
            if ($existing = Order::where('mobile_key', $key)->first()) {
                return $this->replay($existing, $digest, $token);
            }
            if ($e instanceof QueryException) {
                if ($register && User::where('email', $billing['email'])->exists()) {
                    $this->emailInUse();
                }
                throw $e;
            }
            if ($e instanceof GiftVoucherUnavailableException) {
                throw new MobileException('voucher_changed', 'Ponovno provjerite poklon bon.', 409, 'Check the voucher again.');
            }
            throw new MobileException('stock_unavailable', 'Odabrana količina više nije dostupna.', 409,
                'The requested quantity is no longer available.');
        } catch (MobileException $e) {
            if ($existing = Order::where('mobile_key', $key)->first()) {
                return $this->replay($existing, $digest, $token);
            }
            throw $e;
        }

        return [$order, $token, true];
    }

    private function address(array $fields): array
    {
        $data = Validator::make($fields, CustomerProfile::rules(true))->validate();

        return CustomerProfile::details($data) + ['email' => mb_strtolower($data['email']),
            'company' => '', 'oib' => '', 'birthday_year' => null];
    }

    private function emailInUse(): void
    {
        throw new MobileException('email_in_use', 'E-mail je već registriran. Prijavite se.', 422,
            'This email is already registered. Please sign in.');
    }

    private function replay(Order $order, string $digest, ?string $token): array
    {
        if (!hash_equals($order->mobile_digest, $digest)) {
            throw new MobileException('idempotency_conflict', 'Ovaj ključ pripada drugom zahtjevu.', 409,
                'This key belongs to a different request.');
        }

        return [$order, $token, false];
    }

    private function canonical(array $values): array
    {
        ksort($values);
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->canonical($value);
            }
        }

        return $values;
    }
}
