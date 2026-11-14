<?php

namespace App\Providers;

use App\Models\Back\Settings\Settings;
use App\Services\StorefrontSettings;
use App\Support\RequestPerformance;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Throwable;

class StorefrontPerformanceServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->singleton(RequestPerformance::class);
    }

    public function boot()
    {
        if (config('storefront_performance.enabled', true)) {
            DB::listen(function (QueryExecuted $query) {
                $this->app->make(RequestPerformance::class)->query($query);
            });
        }

        $forgetSettings = function () {
            try {
                Cache::forget(StorefrontSettings::cacheKey());
            } catch (Throwable $exception) {
                // A cache outage must not undo a successful settings change.
            }
        };
        Settings::saved($forgetSettings);
        Settings::deleted($forgetSettings);
    }
}
