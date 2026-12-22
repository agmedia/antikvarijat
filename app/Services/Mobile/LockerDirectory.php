<?php

namespace App\Services\Mobile;

use App\Exceptions\MobileException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class LockerDirectory
{
    public const CODES = ['gls_eu', 'boxnow'];
    private const GLS_URL = 'https://map.gls-hungary.com/data/deliveryPoints/hr.json';

    public function resolve(?string $shipping, ?string $id, bool $required): ?array
    {
        $supportsLockers = in_array($shipping, self::CODES, true);
        if ($id === null && (!$required || !$supportsLockers)) {
            return null;
        }
        if ($id !== null && $supportsLockers) {
            $locker = $this->locations($shipping)[$id] ?? null;
            if ($locker) {
                return $locker;
            }
        }

        throw new MobileException('invalid_locker', 'Odaberite dostupan paketomat za ovu dostavu.', 422,
            'Select an available locker for this shipping method.');
    }

    public function search(string $shipping, string $query, int $page, int $limit): array
    {
        $locations = collect($this->locations($shipping));
        $query = Str::lower(trim($query));
        if ($query !== '') {
            $locations = $locations->filter(function ($item) use ($query) {
                $fields = [$item['name'], $item['street'], $item['zip'], $item['city']];
                return Str::contains(Str::lower(implode(' ', $fields)), $query);
            });
        }

        return [
            'shippingCode' => $shipping,
            'page' => $page,
            'hasMore' => $locations->count() > $page * $limit,
            'items' => $locations->forPage($page, $limit)->values()->all(),
        ];
    }

    private function locations(string $shipping): array
    {
        $gls = $shipping === 'gls_eu';
        $url = $gls ? self::GLS_URL : rtrim(config('services.boxnow.base_url'), '/') . '/destinations';
        $key = 'mobile:' . app()->getLocale() . ':lockers:hr:' . sha1($url);

        return Cache::remember($key, 300, function () use ($gls, $url) {
            try {
                $response = Http::acceptJson()->withOptions(['connect_timeout' => 3])->timeout(8)->get($url,
                    $gls ? [] : ['requiredSize' => 1]);
                $records = $response->successful() ? $response->json($gls ? 'items' : 'data') : null;
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $records = null;
            }
            if (!is_array($records)) {
                throw new MobileException('lockers_unavailable', 'Paketomati trenutačno nisu dostupni.', 503,
                    'Locker locations are temporarily unavailable.');
            }

            $locations = [];
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $item = $gls ? $this->gls($record) : $this->boxNow($record);
                if (!$item || !preg_match('/^[a-zA-Z0-9.:-]{1,80}$/D', $item['id'])
                    || !is_numeric($item['latitude']) || !is_numeric($item['longitude'])
                    || abs($item['latitude']) > 90 || abs($item['longitude']) > 180) {
                    continue;
                }
                $item['latitude'] = (float) $item['latitude'];
                $item['longitude'] = (float) $item['longitude'];
                $locations[$item['id']] = $item;
            }
            ksort($locations, SORT_STRING);

            return $locations;
        });
    }

    private function gls(array $point): ?array
    {
        $contact = $point['contact'] ?? [];
        if (($point['type'] ?? null) !== 'parcel-locker' || strtoupper($contact['countryCode'] ?? '') !== 'HR'
            || (isset($point['features']) && !in_array('delivery', (array) $point['features'], true))) {
            return null;
        }

        return [
            'id' => (string) ($point['id'] ?? ''),
            'name' => (string) ($point['name'] ?? ''),
            'street' => (string) ($contact['address'] ?? ''),
            'city' => (string) ($contact['city'] ?? ''),
            'zip' => (string) ($contact['postalCode'] ?? ''),
            'latitude' => $point['location'][0] ?? null,
            'longitude' => $point['location'][1] ?? null,
        ];
    }

    private function boxNow(array $point): ?array
    {
        if (($point['type'] ?? null) !== 'apm' || strtoupper($point['country'] ?? '') !== 'HR') {
            return null;
        }

        return [
            'id' => (string) ($point['id'] ?? ''),
            'name' => (string) ($point['name'] ?? $point['title'] ?? ''),
            'street' => (string) ($point['addressLine1'] ?? ''),
            'city' => (string) ($point['city'] ?? $point['addressLine2'] ?? ''),
            'zip' => (string) ($point['postalCode'] ?? ''),
            'latitude' => $point['lat'] ?? null,
            'longitude' => $point['lng'] ?? null,
        ];
    }
}
