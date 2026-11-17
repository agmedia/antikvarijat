<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PriceLists\PriceListService;
use Illuminate\Http\Request;
use Throwable;

class PriceListCronController extends Controller
{
    public function __invoke(Request $request, PriceListService $service)
    {
        abort_unless(config('price_lists.enabled'), 404);
        $expected = (string) config('price_lists.cron_token');
        $provided = (string) $request->header('X-Price-List-Key', '');
        abort_unless(strlen($expected) >= 32 && hash_equals($expected, $provided), 403);

        try {
            return response()->json($service->tick())->header('Cache-Control', 'no-store');
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['status' => 'failed', 'message' => 'Price-list generation failed; see server logs.'], 500)
                ->header('Cache-Control', 'no-store');
        }
    }
}
