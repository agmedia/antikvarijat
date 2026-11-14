<?php

namespace App\Http\Middleware;

use App\Support\RequestPerformance;
use Closure;
use Illuminate\Http\Request;

class MeasureRequestPerformance
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('storefront_performance.enabled', true)) {
            return $next($request);
        }

        $performance = app(RequestPerformance::class);
        $performance->begin();
        $started = hrtime(true);
        $status = 500;

        try {
            $response = $next($request);
            $status = $response->getStatusCode();

            return $response;
        } finally {
            $performance->finish($request, $status, (hrtime(true) - $started) / 1000000);
        }
    }
}
