<?php

namespace App\Services\Mobile;

use Illuminate\Support\Facades\DB;

/** Local sink. No network client, APNs credentials or plaintext device token. */
final class FakeApns
{
    public function send(object $device, string $kind, string $eventKey, array $payload): bool
    {
        return DB::table('mobile_push_deliveries')->insertOrIgnore([
            'device_id' => $device->id,
            'fingerprint' => hash('sha256', implode('|', [$device->id, $kind, $eventKey])),
            'kind' => $kind,
            'locale' => $device->locale,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]) === 1;
    }
}
