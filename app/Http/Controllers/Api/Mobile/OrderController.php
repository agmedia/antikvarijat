<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Exceptions\MobileException;
use App\Helpers\LocaleHelper;
use App\Models\Back\Orders\Order;
use App\Models\Back\Settings\Settings;
use App\Models\Front\Catalog\Product;
use App\Services\CheckoutStockService;
use App\Services\Mobile\OrderAccess;
use App\Services\Mobile\PlaceOrder;
use App\Services\Mobile\RichContent;
use App\Services\Shipping\OrderTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class OrderController
{
    public function store(Request $request, PlaceOrder $checkout): JsonResponse
    {
        [$order, $token, $created] = $checkout->place($request);
        $isCard = $order->payment_code === 'corvus' && !$order->checkout_processed_at;

        return response()->json([
            'order' => $this->summary($order),
            'orderToken' => $token,
            'reservationExpiresAt' => optional(app(CheckoutStockService::class)->expiresAt($order->id))->toIso8601String(),
            'message' => $isCard
                ? (app()->isLocale('en') ? 'Check payment status to complete your order.' : 'Provjerite plaćanje za dovršetak narudžbe.')
                : (app()->isLocale('en') ? 'Your order has been received.' : 'Vaša je narudžba zaprimljena.'),
        ], $created ? 201 : 200);
    }

    public function index(Request $request, OrderAccess $access): JsonResponse
    {
        $input = $request->validate(['page' => 'sometimes|integer|between:1,10000']);
        $page = $access->forUser($request->user())
            ->withExists(['transactions as successful_payment' => fn ($q) => $q->where('success', 1)])
            ->latest()->orderByDesc('id')
            ->simplePaginate(20, ['*'], 'page', (int) ($input['page'] ?? 1));

        return response()->json(['orders' => $page->getCollection()->map(fn ($order) => $this->summary($order)),
            'hasMore' => $page->hasMorePages()]);
    }

    public function show(Request $request, int $id, OrderAccess $access): JsonResponse
    {
        $order = $access->forUser($request->user())->with(['orderProducts', 'totals'])->findOrFail($id);
        $covers = Product::withoutGlobalScope('anchor-price')->whereIn('id', $order->orderProducts->pluck('product_id'))
            ->get(['id', 'image'])->keyBy('id');
        $items = $order->orderProducts->map(fn ($item) => [
            'id' => (int) $item->product_id, 'title' => $item->name, 'quantity' => (int) $item->quantity,
            'image' => RichContent::url(optional($covers->get($item->product_id))->image),
            'priceCents' => (int) round($item->price * 100), 'lineTotalCents' => (int) round($item->total * 100),
        ]);

        return response()->json($this->summary($order) + [
            'items' => $items,
            'totals' => $order->totals->map(fn ($total) => ['code' => $total->code, 'valueCents' => (int) round($total->value * 100)]),
            'shippingAddress' => $this->address($order, 'shipping'),
            'billingAddress' => $this->address($order, 'payment') + ['company' => $order->company, 'oib' => $order->oib],
            'locker' => in_array($order->shipping_code, ['gls_eu', 'boxnow'], true) ? $order->comment : null,
            'tracking' => $this->tracking($order),
        ]);
    }

    public function reorder(Request $request, int $id, OrderAccess $access): JsonResponse
    {
        $order = $access->forUser($request->user())->findOrFail($id);
        $lines = $order->orderProducts;
        $ids = $lines->pluck('product_id')->all();
        MobileBook::checkCurrency();
        $available = app(CheckoutStockService::class)->available($ids);
        $books = MobileBook::query()->whereKey($ids)->get()->keyBy('id');
        $items = $unavailableIds = [];
        foreach ($lines as $item) {
            $quantity = min((int) $item->quantity, $available[$item->product_id] ?? 0);
            if ($quantity && $book = $books->get($item->product_id)) {
                $items[] = ['id' => $book->id, 'quantity' => $quantity, 'book' => MobileBook::card($book)];
            } else {
                $unavailableIds[] = (int) $item->product_id;
            }
        }

        return response()->json(compact('items', 'unavailableIds'));
    }

    public function refresh(Request $request, int $id, OrderAccess $access, OrderTrackingService $service): JsonResponse
    {
        $order = $access->forUser($request->user())->findOrFail($id);
        if (!$service->resolveCarrier($order) || !($order->tracking_code || $order->shipping_parcel_id)) {
            throw new MobileException('tracking_unavailable', 'Praćenje još nije dostupno.', 409, 'Tracking is not available yet.');
        }
        try {
            $service->refresh($order);
        } catch (Throwable $e) {
            throw new MobileException('carrier_unavailable', 'Dostavljač trenutačno nije dostupan.', 503,
                'The carrier is temporarily unavailable.');
        }

        return response()->json(['tracking' => $this->tracking($order->refresh())]);
    }

    private function summary(Order $order): array
    {
        $status = array_search((int) $order->order_status_id, config('settings.order.status'), true) ?: 'unknown';
        $settings = collect(Settings::get('order', 'statuses'))->firstWhere('id', $order->order_status_id);
        $payment = ['paid' => 'paid', 'declined' => 'declined', 'refunded' => 'refunded',
            'canceled' => 'cancelled', 'unfinished' => 'pending'][$status] ?? 'unpaid';
        // Shipment alone does not establish payment or debt for a historical bank transfer.
        if ($status === 'send') {
            $success = $order->successful_payment ?? $order->transactions()->where('success', 1)->exists();
            $payment = $success || ($order->payment_code === 'gift_voucher' && (float) $order->total === 0.0)
                ? 'paid' : 'unknown';
        } elseif ($status === 'unknown') {
            $payment = 'unknown';
        }

        return [
            'id' => (int) $order->id, 'source' => $order->source ?? 'web',
            'createdAt' => optional($order->created_at)->toIso8601String(),
            'statusId' => (int) $order->order_status_id, 'status' => $status,
            'statusLabel' => LocaleHelper::orderStatusTitle($settings, __("mobile.orders.$status")),
            'paymentStatus' => $payment, 'paymentCode' => $order->payment_code,
            'paymentMethod' => LocaleHelper::paymentTitle($order->payment_code, $order->payment_method),
            'shippingCode' => $order->shipping_code,
            'shippingMethod' => LocaleHelper::shippingTitle($order->shipping_code, $order->shipping_method),
            'totalCents' => (int) round($order->total * 100), 'currency' => 'EUR',
        ];
    }

    private function address(Order $order, string $type): array
    {
        $result = [];
        foreach (['firstName' => 'fname', 'lastName' => 'lname', 'address' => 'address',
            'zip' => 'zip', 'city' => 'city', 'country' => 'state', 'phone' => 'phone', 'email' => 'email'] as $key => $field) {
            $result[$key] = $order->{$type.'_'.$field};
        }

        return $result;
    }

    private function tracking(Order $order): array
    {
        $service = app(OrderTrackingService::class);

        return ['carrier' => $service->resolveCarrier($order), 'number' => $order->tracking_code ?: $order->shipping_parcel_id,
            'url' => RichContent::url($service->trackingUrlForOrder($order)), 'statusCode' => $order->shipping_tracking_status_code,
            'status' => $order->shipping_tracking_status, 'updatedAt' => optional($order->shipping_tracking_updated_at)->toIso8601String()];
    }
}
