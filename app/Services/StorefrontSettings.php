<?php

namespace App\Services;

use App\Models\Back\Settings\Settings;
use App\Services\Shipping\BoxNowDecemberRate;
use Illuminate\Support\Facades\Cache;

class StorefrontSettings
{
    public const CACHE_KEY = 'storefront.public-settings.v1';

    public static function cacheKey(): string
    {
        // The two shops may share a Redis instance; never share their settings.
        return self::CACHE_KEY.'.'.hash('sha256', (string) config('app.url'))
            .(BoxNowDecemberRate::isDue() ? '.dec2026' : '');
    }

    public function get(): array
    {
        $cacheKey = self::cacheKey();
        BoxNowDecemberRate::applyIfDue();

        return Cache::remember($cacheKey, (int) config('storefront_performance.settings_ttl', 60), function () {
            $response = [];
            $settings = Settings::whereIn('code', ['currency', 'geo_zone', 'payment', 'shipping', 'tax'])
                ->where(function ($query) {
                    $query->where('key', 'list')->orWhere('key', 'like', 'list.%');
                })->get();

            // Only public lists belong in this anonymous endpoint or its cache.
            foreach ($settings as $setting) {
                if ($setting->json) {
                    $response[$setting->code.'.'.$setting->key] = json_decode($setting->value, true);
                }
            }

            return $response;
        });
    }
}
