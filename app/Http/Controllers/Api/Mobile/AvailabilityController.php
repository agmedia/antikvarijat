<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AvailabilityController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->query('ids');
        if (! is_string($input) || ! preg_match('/\A[1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,59}\z/', $input)) {
            return response()->json(['message' => 'Navedite od 1 do 60 ID-jeva artikala odvojenih zarezom.'], 422);
        }

        MobileBook::checkCurrency();
        $ids = array_unique(array_map('intval', explode(',', $input)));
        $books = MobileBook::query()->addSelect('quantity')->whereKey($ids)->get()->keyBy('id');

        $items = [];
        foreach ($ids as $id) {
            if ($book = $books->get($id)) {
                $items[] = ['book' => MobileBook::card($book), 'quantity' => (int) $book->quantity];
            }
        }

        return response()->json(['items' => $items])->header('Cache-Control', 'no-store');
    }
}
