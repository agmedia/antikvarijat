<?php

namespace App\Services\Shipping;

use App\Models\Back\Settings\Settings;
use App\Services\StorefrontSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BoxNowDecemberRate
{
    public const PRICE = '1.99';
    private const KEY = 'boxnow_rate_2026_12_01';

    public static function startsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-01 00:00:01', 'Europe/Zagreb');
    }

    public static function isDue(): bool
    {
        return now()->gte(self::startsAt());
    }

    public static function arm(): void
    {
        DB::transaction(function () {
            // Both the deployment and the activation lock the same method first.
            $method = self::lockedMethod();
            self::updatedValue($method->value);
            Settings::firstOrCreate(
                ['code' => 'shipping', 'key' => self::KEY],
                ['value' => 'pending', 'json' => false]
            );
        }, 3);

        Cache::forget(self::completionKey());
    }

    public static function applyIfDue(): string
    {
        if (! self::isDue()) {
            return 'not_due';
        }

        return Cache::rememberForever(self::completionKey(), function () {
            if (! Settings::where('code', 'shipping')->where('key', self::KEY)->exists()) {
                return 'not_armed';
            }

            DB::transaction(function () {
                $method = self::lockedMethod();
                $schedule = Settings::where('code', 'shipping')->where('key', self::KEY)->lockForUpdate()->firstOrFail();

                if ($schedule->value === 'pending') {
                    Settings::edit($method->id, 'shipping', 'list.boxnow', self::updatedValue($method->value), true);
                    $schedule->update(['value' => 'applied']);
                }
            }, 3);

            Cache::forget(StorefrontSettings::cacheKey());

            return 'applied';
        });
    }

    private static function lockedMethod(): Settings
    {
        return Settings::where('code', 'shipping')->where('key', 'list.boxnow')->lockForUpdate()->firstOrFail();
    }

    private static function updatedValue(string $value): string
    {
        $methods = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        $found = false;

        foreach ($methods as $method) {
            if (($method->code ?? null) === BoxNowService::CARRIER && isset($method->data->price)) {
                $method->data->price = self::PRICE;
                $found = true;
            }
        }

        if (! $found) {
            throw new RuntimeException('U postavkama dostave nedostaje cijena metode BOX NOW.');
        }

        return json_encode($methods, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function completionKey(): string
    {
        return 'shipping.'.self::KEY.'.'.sha1((string) config('app.url'));
    }
}
