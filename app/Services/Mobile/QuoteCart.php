<?php

namespace App\Services\Mobile;

use App\Exceptions\MobileException;
use App\Helpers\Currency;
use App\Models\Back\Marketing\Action;
use App\Models\Front\AgCart;
use App\Models\Front\Catalog\Product;
use App\Services\CheckoutStockService;
use App\Services\GiftVoucherService;
use Darryldecode\Cart\Facades\CartFacade as Cart;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** A throwaway cart for the existing webshop pricing services. */
final class QuoteCart
{
    private GiftVoucherService $vouchers;

    public function __construct(GiftVoucherService $vouchers)
    {
        $this->vouchers = $vouchers;
    }

    public function giftAmounts(): array
    {
        if (!Schema::hasTable('gift_vouchers') || !Schema::hasTable('gift_voucher_redemptions')) {
            return [];
        }

        return array_map(fn ($value) => $value * 100, $this->vouchers->availableAmounts());
    }

    public function calculate(array $input, callable $quote): array
    {
        $isVoucher = isset($input['giftVoucher']);
        $data = Validator::make($input, [
            'items' => [$isVoucher ? 'prohibited' : 'required', 'array', 'min:1', 'max:60'],
            'items.*' => 'required|array',
            'items.*.id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:999',
            'coupon' => [$isVoucher ? 'prohibited' : 'nullable', 'string', 'max:100'],
            'giftVoucher' => 'sometimes|required|array',
            'giftVoucher.amountCents' => ['required_with:giftVoucher', 'integer', Rule::in($isVoucher ? $this->giftAmounts() : [])],
            'giftVoucher.recipientName' => 'required_with:giftVoucher|string|max:191',
            'giftVoucher.recipientEmail' => 'required_with:giftVoucher|email:rfc|max:191',
            'giftVoucher.senderName' => 'required_with:giftVoucher|string|max:191',
            'giftVoucher.message' => 'nullable|string|max:1000',
            'giftVoucher.locale' => 'nullable|in:hr,en',
        ])->validate();
        $currency = Currency::main();
        if (!$currency || $currency->code !== 'EUR' || (float) $currency->value !== 1.0) {
            throw new MobileException('currency_unavailable', 'Nije moguće potvrditi cijene u eurima.', 503,
                'Prices in euros could not be verified.');
        }

        // AgCart, Product::special(), GiftVoucherService and Wolt all consult these session keys.
        // Never accept a session/cart identifier or carry checkout data between API requests.
        $id = (string) Str::uuid();
        $key = config('session.cart');
        $keys = [$key, $key . '_coupon', 'checkout', 'wolt_drive'];
        $previous = session()->only($keys);
        session()->forget($keys);
        session([$key => $id]);
        try {
            $cart = new AgCart($id);
            if ($isVoucher) {
                $gift = $data['giftVoucher'];
                Cart::session($id)->add($this->vouchers->buildCartItem([
                    'amount' => intdiv((int) $gift['amountCents'], 100),
                    'recipient_name' => $gift['recipientName'],
                    'recipient_email' => $gift['recipientEmail'],
                    'sender_name' => $gift['senderName'],
                    'message' => $gift['message'] ?? '',
                    'locale' => $gift['locale'] ?? app()->getLocale(),
                ]));
                $available = [];
            } else {
                $available = $this->seedBooks($id, $data['items']);
            }

            $coupon = $this->vouchers->normalizeCode($data['coupon'] ?? '');
            if ($coupon !== '') {
                $this->applyCoupon($coupon, $id);
            }

            return $quote($cart, $available);
        } finally {
            session()->forget(array_merge($keys, [$id . '_cart_items', $id . '_cart_conditions']));
            session()->put($previous);
            if (!empty($previous[$key])) {
                Cart::session($previous[$key]);
            }
        }
    }

    private function seedBooks(string $id, array $items): array
    {
        $ids = array_map('intval', array_column($items, 'id'));
        $available = app(CheckoutStockService::class)->available($ids);
        // Older catalogues may have neither translated titles nor parcel weights.
        $optional = array_intersect(['name_en', 'weight_grams', 'weight_gram', 'weight'], Schema::getColumnListing('products'));
        $products = Product::withoutGlobalScope('anchor-price')->active()->where('price', '>', 0)
            ->whereIn('id', $ids)->get(array_merge(['id', 'name', 'price', 'action_id'], $optional))->keyBy('id');

        foreach ($items as $item) {
            $productId = (int) $item['id'];
            $quantity = (int) $item['quantity'];
            $product = $products->get($productId);
            if (!$product || trim($product->name) === '' || $quantity > ($available[$productId] ?? 0)) {
                throw new MobileException('stock_unavailable', 'Odabrana količina artikla nije dostupna.', 409,
                    'The requested quantity is no longer available.');
            }

            // Batch-load the minimum model. AgCart::get refreshes prices and promotions for all
            // items in a single pass, without repeated per-book analytics and category queries.
            Cart::session($id)->add($productId, $product->name, $product->price, $quantity, [], [], $product->setAppends([]));
        }

        return $available;
    }

    private function applyCoupon(string $coupon, string $id): void
    {
        $actionIds = Cart::session($id)->getContent()->pluck('associatedModel.action_id')->all();
        $valid = $this->vouchers->isValidCodeForCurrentCart($coupon) || Action::query()
            ->where('coupon', $coupon)->where('status', 1)
            ->where(fn ($query) => $query->where('group', 'total')->orWhereIn('id', $actionIds))
            ->get()->contains(fn ($action) => $action->isValid($coupon));

        if (!$valid) {
            throw new MobileException('invalid_coupon', 'Kupon ili poklon bon nije primjenjiv.', 422,
                'This coupon or gift voucher cannot be applied.');
        }

        session([config('session.cart') . '_coupon' => $coupon]);
    }
}
