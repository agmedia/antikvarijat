<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class HomeController extends Controller
{
    private const LIMIT = 12;

    public function __invoke(): JsonResponse
    {
        MobileBook::checkCurrency();
        $products = MobileBook::query();
        $newest = (clone $products)->created(self::LIMIT)->orderByDesc('id')->get();
        $featured = $products->popular(self::LIMIT)->orderByDesc('id')->get();

        return response()->json([
            'newest' => $newest->map([MobileBook::class, 'card']),
            'featured' => $featured->map([MobileBook::class, 'card']),
        ]);
    }
}
