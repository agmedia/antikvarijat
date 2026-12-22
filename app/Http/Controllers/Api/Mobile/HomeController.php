<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Services\Mobile\HomeBanners;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Schema;

class HomeController extends Controller
{
    private const LIMIT = 12;

    public function __invoke(): JsonResponse
    {
        MobileBook::checkCurrency();
        $products = MobileBook::query();
        $newest = (clone $products)->created(self::LIMIT)->orderByDesc('id')->get();
        $featured = $products->popular(self::LIMIT)->orderByDesc('id')->get();

        $response = [
            'newest' => $newest->map([MobileBook::class, 'card']),
            'featured' => $featured->map([MobileBook::class, 'card']),
        ];
        if (Schema::hasTable('mobile_banners')) {
            $response['banners'] = HomeBanners::active();
        }

        return response()->json($response);
    }
}
