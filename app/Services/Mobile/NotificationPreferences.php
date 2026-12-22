<?php

namespace App\Services\Mobile;

use App\Exceptions\MobileException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class NotificationPreferences
{
    public function get(int $userId): array
    {
        $row = DB::table('mobile_notification_preferences')->where('user_id', $userId)->first();

        return [
            'orders' => (bool) ($row->orders ?? true),
            'books' => (bool) ($row->books ?? true),
            'promotions' => ! empty($row->promotions) && ! empty($row->opted_in_at),
        ];
    }

    public function update(int $userId, array $data): array
    {
        if (! empty($data['promotions']) && ($data['promotionConsent'] ?? null) !== true) {
            throw new MobileException('promotion_consent_required', 'Za promocije je potrebna izričita privola.', 422,
                'Explicit consent is required for promotions.');
        }

        return DB::transaction(function () use ($userId, $data) {
            User::lockForUpdate()->findOrFail($userId);
            $current = $this->get($userId);
            $preferences = array_intersect_key($data, $current) + $current;
            if ($current['promotions'] !== (bool) $preferences['promotions']) {
                $preferences[$preferences['promotions'] ? 'opted_in_at' : 'opted_out_at'] = now();
            }
            if (! $current['orders'] && $preferences['orders']) {
                $preferences['orders_since'] = now();
            }
            DB::table('mobile_notification_preferences')->updateOrInsert(['user_id' => $userId], $preferences);

            return $this->get($userId);
        });
    }
}
