<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Front\Catalog\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class FavoriteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => 'sometimes|integer|between:1,10000']);
        $page = DB::table('customer_favorites')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')->orderByDesc('product_id')
            ->simplePaginate(60, ['product_id']);

        return response()->json([
            'ids' => $page->pluck('product_id')->map(static fn ($id) => (int) $id)->values(),
            'page' => $page->currentPage(),
            'hasMore' => $page->hasMorePages(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $id): JsonResponse
    {
        abort_unless(Product::query()->active()->whereKey($id)->exists(), 404);
        DB::table('customer_favorites')->insertOrIgnore([
            'user_id' => $request->user()->id,
            'product_id' => $id,
            'created_at' => now(),
        ]);

        return response()->json(['id' => $id, 'favorite' => true]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        DB::table('customer_favorites')->where('user_id', $request->user()->id)->where('product_id', $id)->delete();

        return response()->json(['id' => $id, 'favorite' => false]);
    }
}
