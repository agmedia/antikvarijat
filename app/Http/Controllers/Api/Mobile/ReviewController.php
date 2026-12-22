<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\ProductReview;
use App\Services\ProductDetailDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

final class ReviewController extends Controller
{
    private const PAGE_SIZE = 6;

    public function index(Request $request, int $id, ProductDetailDataService $details): JsonResponse
    {
        $filters = $request->validate(['page' => ['nullable', 'integer', 'between:1,10000']]);
        $page = (int) ($filters['page'] ?? 1);
        abort_unless(MobileBook::query()->whereKey($id)->exists(), 404);

        $available = Schema::hasTable((new ProductReview())->getTable());
        $stats = $available ? $details->reviewStats($id) : ['count' => 0, 'average' => 0.0, 'distribution' => []];
        $reviews = [];
        if ($stats['count'] > ($page - 1) * self::PAGE_SIZE) {
            $reviews = MobileReview::query()->where('product_id', $id)
                ->forPage($page, self::PAGE_SIZE)->get()
                ->map([MobileReview::class, 'card']);
        }

        return response()->json([
            'count' => $stats['count'],
            'average' => $stats['average'],
            'distribution' => array_map(fn ($rating) => $stats['distribution'][$rating] ?? 0, range(5, 1)),
            'reviews' => $reviews,
            'hasMore' => $stats['count'] > $page * self::PAGE_SIZE,
            'canSubmit' => $available,
        ], 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }
}
