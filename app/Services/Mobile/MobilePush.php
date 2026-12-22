<?php

namespace App\Services\Mobile;

use App\Http\Controllers\Api\Mobile\MobileBook;
use App\Http\Middleware\MobileAuth;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MobilePush
{
    private const ALERTS = [
        'orders' => ['Status vaše narudžbe je ažuriran.', 'Your order status has been updated.'],
        'books' => ['Dostupna je knjiga koja vas zanima.', 'A book you follow is available.'],
        'promotions' => ['Pogledajte novu ponudu knjiga.', 'Explore our latest book offer.'],
    ];

    public function activeDevices(): Builder
    {
        return DB::table('mobile_devices as devices')
            ->join('personal_access_tokens as access', 'access.id', '=', 'devices.access_token_id')
            ->join('user_details as details', 'details.user_id', '=', 'devices.user_id')
            ->whereColumn('access.tokenable_id', 'devices.user_id')
            ->where('access.name', MobileAuth::TOKEN_NAME)
            ->where('access.tokenable_type', (new User())->getMorphClass())
            ->where('access.created_at', '>', now()->subDays(MobileAuth::TOKEN_DAYS))
            ->where('details.role', 'customer')->where('details.status', 1)
            ->select(['devices.id', 'devices.user_id', 'devices.locale', 'devices.environment', 'devices.created_at']);
    }

    public function book(int $userId, int $bookId, string $eventKey): void
    {
        if (MobileBook::reservable(MobileBook::query())->whereKey($bookId)->exists()) {
            $this->dispatch($userId, 'books', $bookId, $eventKey);
        }
    }

    public function test(int $deviceId, string $kind, int $targetId, string $requestId): bool
    {
        $device = $this->activeDevices()->where('devices.id', $deviceId)->first();
        if (! $device || ! app(NotificationPreferences::class)->get($device->user_id)[$kind]) {
            throw ValidationException::withMessages(['device_id' => 'Uređaj nije aktivan ili kupac nije odobrio ovu vrstu obavijesti.']);
        }

        $available = $kind === 'orders'
            ? app(OrderAccess::class)->forUser(User::findOrFail($device->user_id))->whereKey($targetId)->exists()
            : MobileBook::reservable(MobileBook::query())->whereKey($targetId)->exists();
        if (! $available) {
            throw ValidationException::withMessages(['target_id' => 'Odaberite dostupnu knjigu ili narudžbu koja pripada kupcu.']);
        }

        return $this->dispatch($device->user_id, $kind, $targetId, 'admin:'.$requestId, $deviceId);
    }

    public function checkOrders(int $userId): void
    {
        if (! app(NotificationPreferences::class)->get($userId)['orders']) {
            return;
        }

        $since = $this->activeDevices()->where('devices.user_id', $userId)->min('devices.created_at');
        if (! $since) {
            return;
        }
        $preferences = DB::table('mobile_notification_preferences')->where('user_id', $userId);
        $since = max($since, $preferences->value('orders_since') ?? '');
        $cutoff = now()->startOfSecond();
        $user = User::findOrFail($userId);
        app(OrderAccess::class)->forUser($user)
            ->where('order_status_id', '!=', config('settings.order.status.unfinished'))
            ->where(static fn ($orders) => $orders->where('updated_at', '>=', $since)->orWhere('created_at', '>=', $since))
            ->select(['id', 'order_status_id', 'shipped', 'tracking_code', 'created_at', 'updated_at'])
            ->chunkById(100, function ($orders) use ($userId) {
                foreach ($orders as $order) {
                    $event = implode('|', [$order->id, $order->order_status_id, $order->shipped, $order->tracking_code]);
                    $changed = $order->updated_at ?? $order->created_at;
                    $this->dispatch($userId, 'orders', $order->id, $event, null, $changed->toDateTimeString());
                }
            });

        // Include the boundary second again. The delivery key absorbs retries and overlapping polls.
        DB::table('mobile_notification_preferences')->insertOrIgnore(['user_id' => $userId]);
        $preferences->where('orders', true)->where(static function ($row) use ($cutoff) {
            $row->whereNull('orders_since')->orWhere('orders_since', '<', $cutoff);
        })->update(['orders_since' => $cutoff]);
    }

    private function dispatch(int $userId, string $kind, int $targetId, string $eventKey, ?int $deviceId = null, ?string $before = null): bool
    {
        return DB::transaction(function () use ($userId, $kind, $targetId, $eventKey, $deviceId, $before) {
            // Serialize preference changes and delivery. A just-revoked device is never a recipient.
            if (! User::lockForUpdate()->find($userId) || ! app(NotificationPreferences::class)->get($userId)[$kind]) {
                return false;
            }
            $devices = $this->activeDevices()->where('devices.user_id', $userId)
                ->when($deviceId, static fn ($query) => $query->where('devices.id', $deviceId))
                ->when($before, static fn ($query) => $query->where('devices.created_at', '<=', $before))
                ->lockForUpdate()->get();
            $sent = false;
            foreach ($devices as $device) {
                $body = self::ALERTS[$kind][$device->locale === 'en' ? 1 : 0];
                $payload = [
                    'aps' => ['alert' => ['title' => 'Biblos', 'body' => $body]],
                    'kind' => $kind,
                    'target' => ['type' => $kind === 'orders' ? 'order' : 'book', 'id' => $targetId],
                ];
                $sent = app(FakeApns::class)->send($device, $kind, $eventKey, $payload) || $sent;
            }

            return $sent;
        }, 3);
    }
}
