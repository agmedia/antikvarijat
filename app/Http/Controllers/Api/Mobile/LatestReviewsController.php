<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\ProductReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

final class LatestReviewsController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['items' => $this->page(1, 5)['items']]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['page' => ['nullable', 'integer', 'between:1,10000']]);

        return response()->json($this->page((int) ($filters['page'] ?? 1), 15));
    }

    private function page(int $number, int $size): array
    {
        if (! Schema::hasTable((new ProductReview())->getTable())) {
            return ['items' => [], 'hasMore' => false];
        }

        // Filter before pagination so unavailable books never consume a place on the page.
        $page = MobileReview::query()
            ->whereIn('product_id', MobileBook::query()->select('id'))
            ->simplePaginate($size, ['*'], 'page', $number);
        $reviews = $page->getCollection();
        if ($reviews->isEmpty()) {
            return ['items' => [], 'hasMore' => false];
        }

        MobileBook::checkCurrency();
        $books = MobileBook::query()->whereKey($reviews->pluck('product_id'))->get()->keyBy('id');
        $items = [];
        foreach ($reviews as $review) {
            if ($book = $books->get($review->product_id)) {
                $items[] = ['book' => MobileBook::card($book), 'review' => MobileReview::card($review)];
            }
        }

        return ['items' => $items, 'hasMore' => $page->hasMorePages()];
    }
}
