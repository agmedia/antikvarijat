<?php

namespace App\Services\Mobile;

use App\Exceptions\MobileException;
use App\Helpers\Country;
use App\Helpers\LocaleHelper;
use App\Helpers\Session\CheckoutSession;
use App\Http\Controllers\Api\Mobile\MobileContent;
use App\Models\Front\AgCart;
use App\Models\Front\Checkout\GeoZone;
use App\Models\Front\Checkout\PaymentMethod;
use App\Models\Front\Checkout\ShippingMethod;
use App\Services\GiftVoucherService;
use App\Services\Shipping\ShippingRuleService;
use App\Services\Shipping\WoltDriveService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

final class CheckoutQuote
{
    /** No private model, coupon, session key or provider payload crosses the API boundary. */
    public function preview(array $payload): array
    {
        $address = $payload['shippingAddress'] ?? $payload['billingAddress'] ?? null;
        $webAddress = [];
        if ($address !== null) {
            $fields = Validator::make(['address' => $address], [
                'address' => 'required|array',
                'address.country' => 'required|string|max:100',
                'address.street' => 'nullable|string|max:191',
                'address.houseNumber' => 'nullable|string|max:30',
                'address.zip' => 'nullable|string|max:20',
                'address.city' => 'nullable|string|max:100',
            ])->validate()['address'];
            $webAddress = [
                'state' => $fields['country'],
                'address' => trim(($fields['street'] ?? '') . ' ' . ($fields['houseNumber'] ?? '')),
                'zip' => $fields['zip'] ?? '',
                'city' => $fields['city'] ?? '',
            ];
        }

        return $this->calculate($payload, $webAddress, false)['quote'];
    }

    /** Reprice the original request, including the actual delivery address, when placing the order. */
    public function forOrder(array $payload, array $webShippingAddress): array
    {
        return $this->calculate($payload, $webShippingAddress, true);
    }

    private function calculate(array $payload, array $address, bool $ordering): array
    {
        $selection = Validator::make($payload, [
            'shippingCode' => [$ordering ? 'required' : 'required_with:paymentCode,lockerId', 'nullable', 'string', 'max:64'],
            'paymentCode' => [$ordering ? 'required' : 'nullable', 'string', 'max:64'],
            'lockerId' => 'nullable|string|max:80',
        ])->validate();
        $shippingCode = $selection['shippingCode'] ?? null;
        $paymentCode = $selection['paymentCode'] ?? null;
        if ($shippingCode && !$address) {
            throw new MobileException('address_required', 'Unesite adresu za dostavu.', 422, 'Enter a delivery address.');
        }
        if ($address && !Country::list()->containsStrict('name', $address['state'] ?? '')) {
            throw new MobileException('invalid_country', 'Odaberite državu iz popisa.', 422, 'Choose a country from the list.');
        }

        return app(QuoteCart::class)->calculate($payload, function (AgCart $sessionCart, array $available) use (
            $address, $ordering, $shippingCode, $paymentCode, $selection
        ) {
            $cart = $sessionCart->get();
            $zone = $address ? ((new GeoZone())->findState($address['state'])->id ?? null) : null;
            $methods = $zone !== null ? (new ShippingMethod())->findGeo($zone, $address, $cart)->keyBy('code') : collect();
            $wolt = WoltDriveService::CARRIER;
            $woltQuote = null;
            if ($methods->has($wolt)) {
                if (!$ordering || $shippingCode === $wolt) {
                    $woltQuote = app(WoltDriveService::class)->quote($address, $cart);
                }
                if (!($woltQuote['available'] ?? false)) {
                    $methods->forget($wolt);
                }
            }

            $shipping = $methods->get($shippingCode);
            $payment = null;
            $payments = collect();
            if ($shippingCode !== null && !$shipping) {
                $this->shippingUnavailable();
            }
            $locker = app(LockerDirectory::class)->resolve($shippingCode, $selection['lockerId'] ?? null, $ordering);
            if ($shipping) {
                CheckoutSession::setAddress($address);
                CheckoutSession::setShipping($shippingCode);
                $cart = $sessionCart->get();
                $this->assertShippingCharge($cart);
                // A voucher covering all books may still leave shipping to be paid.
                $payments = $this->paymentMethods($zone, $shipping);
                $payment = $payments->get($paymentCode);
                if ($paymentCode !== null && !$payment) {
                    throw new MobileException('payment_unavailable', 'Odabrani način plaćanja nije dostupan.', 422,
                        'This payment method is not available.');
                }
                if ($payment) {
                    CheckoutSession::setPayment($paymentCode);
                    if ($shippingCode === $wolt) {
                        // Clear the old fingerprint first, then include the payment surcharge
                        // when Wolt calculates the final cash amount for COD.
                        $cart = $sessionCart->get();
                        $cart['payment_code'] = $paymentCode;
                        $woltQuote = app(WoltDriveService::class)->quote($address, $cart);
                        if (!($woltQuote['available'] ?? false)) {
                            $this->shippingUnavailable();
                        }
                    }
                    $cart = $sessionCart->get();
                    $this->assertShippingCharge($cart);
                    if ($shippingCode === $wolt && $paymentCode === 'cod'
                        && $this->cents($woltQuote['cash_amount_to_collect'] ?? -1) !== $this->cents($cart['total'])) {
                        $this->shippingUnavailable();
                    }
                    if (($paymentCode === GiftVoucherService::PAYMENT_CODE) !== app(GiftVoucherService::class)->currentCartIsFullyCovered()) {
                        throw new MobileException('voucher_changed', 'Ponovno provjerite poklon bon.', 409,
                            'Check the gift voucher again.');
                    }
                }
            }

            $subtotal = (float) $cart['subtotal'];
            $quote = $this->totals($cart, $available) + [
                'shippingCode' => $shippingCode,
                'paymentCode' => $paymentCode,
                'locker' => $locker,
                'priceOnRequest' => $shipping ? $this->onRequest($shipping) : false,
                'shippingMethods' => $methods->values()->map(fn ($method) =>
                    $this->shippingOption($method, $subtotal, $method->code === $wolt ? $woltQuote : null))->all(),
                'paymentMethods' => $payments->values()->map(fn ($method) =>
                    $this->method($method, PaymentMethod::fee($method, $subtotal)))->all(),
            ];

            return compact('cart', 'shipping', 'payment', 'locker', 'woltQuote', 'quote');
        });
    }

    private function paymentMethods(int $zone, object $shipping): Collection
    {
        $allowed = $this->onRequest($shipping) ? ['bank'] : ['bank', 'pickup', 'cod', GiftVoucherService::PAYMENT_CODE];
        if (!$this->onRequest($shipping) && app(CorvusGateway::class)->available()) {
            $allowed[] = 'corvus';
        }

        return (new PaymentMethod())->findGeo($zone)->checkShipping($shipping->code)->resolve()->only($allowed);
    }

    private function onRequest(object $shipping): bool
    {
        return $shipping->code === 'gls_world' && (float) data_get($shipping, 'data.price', 0) <= 0;
    }

    private function shippingOption(object $method, float $subtotal, ?array $woltQuote): array
    {
        $price = app(ShippingRuleService::class)->priceFor($method, $subtotal, $woltQuote['price'] ?? null);

        return $this->method($method, $price) + [
            'priceOnRequest' => $this->onRequest($method),
            'deliveryTime' => MobileContent::text((string) LocaleHelper::localizedSettingDataField($method, 'time')),
            'etaMinutes' => $woltQuote['eta_minutes'] ?? null,
            'expiresAt' => $woltQuote['expires_at'] ?? null,
            'requiresLocker' => in_array($method->code, LockerDirectory::CODES, true),
        ];
    }

    private function method(object $method, float $price): array
    {
        return [
            'code' => $method->code,
            'name' => MobileContent::text((string) LocaleHelper::localizedSettingField($method, 'title')),
            'description' => MobileContent::text((string) LocaleHelper::localizedSettingDataField($method, 'short_description')),
            'priceCents' => $this->cents($price),
            'available' => true,
        ];
    }

    private function totals(array $cart, array $available): array
    {
        $items = $cart['items']->map(function ($item) use ($available) {
            return [
                'id' => $item->id,
                'title' => $item->name,
                'quantity' => (int) $item->quantity,
                'availableQuantity' => $available[$item->id] ?? 1,
                'regularPriceCents' => $this->cents($item->price),
                'priceCents' => $this->cents($item->getPriceWithConditions(false)),
                'lineTotalCents' => $this->cents($item->getPriceSumWithConditions(false)),
            ];
        })->values();
        $conditions = collect($cart['detail_con'])->keyBy('type');
        $subtotal = $this->cents($cart['subtotal']);
        $shipping = $this->cents($conditions->get('shipping')['value'] ?? 0);
        $payment = $this->cents($conditions->get('payment')['value'] ?? 0);
        $voucher = -$this->cents($conditions->get('gift_voucher')['value'] ?? 0);
        $total = $this->cents($cart['total']);
        // Match the webshop confirmation's included VAT for books and shipping.
        $bookTax = $cart['gift_voucher_only'] ? 0 : (int) round($subtotal * 5 / 105);
        $shippingTax = (int) round($shipping * 25 / 125);

        return [
            'currency' => 'EUR',
            'items' => $items->all(),
            'subtotalCents' => $subtotal,
            'shippingCents' => $shipping,
            'paymentCents' => $payment,
            'discountCents' => $subtotal + $shipping + $payment - $voucher - $total,
            'giftVoucherCents' => $voucher,
            'vatIncludedCents' => $bookTax + $shippingTax,
            'totalCents' => $total,
        ];
    }

    private function assertShippingCharge(array $cart): void
    {
        if (!collect($cart['detail_con'])->contains('type', 'shipping')) {
            $this->shippingUnavailable();
        }
    }

    private function shippingUnavailable(): void
    {
        throw new MobileException('shipping_unavailable', 'Odabrani način dostave nije dostupan.', 422,
            'This shipping method is not available.');
    }

    private function cents($amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
