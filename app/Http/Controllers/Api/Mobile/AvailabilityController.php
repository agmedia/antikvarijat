<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Services\CheckoutStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AvailabilityController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->query('ids');
        if (! is_string($input) || ! preg_match('/\A[1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,59}\z/', $input)) {
            throw new \App\Exceptions\MobileException('invalid_ids',
                'Navedite od 1 do 60 ID-jeva artikala odvojenih zarezom.', 422,
                'Provide 1 to 60 comma-separated product IDs.');
        }

        MobileBook::checkCurrency();
        $ids = array_unique(array_map('intval', explode(',', $input)));
        $books = MobileBook::query()->addSelect('quantity')->whereKey($ids)->get()->keyBy('id');
        $available = app(CheckoutStockService::class)->afterReservations($books->pluck('quantity', 'id')->all());

        $items = [];
        foreach ($ids as $id) {
            if (($available[$id] ?? 0) > 0) {
                $items[] = ['book' => MobileBook::card($books->get($id)), 'quantity' => (int) $available[$id]];
            }
        }

        return response()->json(['items' => $items])->header('Cache-Control', 'no-store');
    }
}
