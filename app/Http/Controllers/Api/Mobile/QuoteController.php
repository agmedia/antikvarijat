<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Services\Mobile\CheckoutQuote;
use App\Services\Mobile\LockerDirectory;
use App\Services\Mobile\QuoteCart;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class QuoteController extends Controller
{
    public function quote(Request $request, CheckoutQuote $checkout): JsonResponse
    {
        if ($request->routeIs('api.mobile.shipping.methods', 'api.mobile.payments.methods')) {
            $request->validate([
                'billingAddress' => 'required_without:shippingAddress|array',
                'shippingAddress' => 'required_without:billingAddress|array',
            ]);
        }
        if ($request->routeIs('api.mobile.payments.methods')) {
            $request->validate(['shippingCode' => 'required|string']);
        }

        return response()->json($checkout->preview($request->all()));
    }

    public function lockers(Request $request, LockerDirectory $lockers, string $carrier): JsonResponse
    {
        $input = $request->validate([
            'page' => 'sometimes|integer|min:1|max:10000',
            'limit' => 'sometimes|integer|min:1|max:200',
            'q' => 'nullable|string|max:80',
        ]);

        return response()->json($lockers->search(
            $carrier, $input['q'] ?? '', (int) ($input['page'] ?? 1), (int) ($input['limit'] ?? 200)
        ));
    }

    public function vouchers(QuoteCart $cart): JsonResponse
    {
        return response()->json(['currency' => 'EUR', 'amountsCents' => $cart->giftAmounts()]);
    }
}
