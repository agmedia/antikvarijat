<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Services\Mobile\Catalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookListController extends Controller
{
    private const PAGE_SIZE = 20;

    public function __invoke(Request $request): JsonResponse
    {
        $filters = $request->validate(Catalogue::rules($request->query()) + [
            'page' => ['nullable', 'integer', 'between:1,10000'],
        ]);
        $page = Catalogue::query($filters)
            ->simplePaginate(self::PAGE_SIZE, ['*'], 'page', (int) ($filters['page'] ?? 1));

        return response()->json([
            'books' => $page->getCollection()->map([MobileBook::class, 'card']),
            'hasMore' => $page->hasMorePages(),
        ]);
    }
}
