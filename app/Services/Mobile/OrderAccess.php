<?php

namespace App\Services\Mobile;

use App\Models\Back\Orders\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class OrderAccess
{
    public function forUser(User $user): Builder
    {
        $email = mb_strtolower(trim((string) $user->email));

        return Order::query()->where(function ($query) use ($user, $email) {
            $query->where('user_id', $user->id);
            if ($user->email_verified_at && $email !== '') {
                $query->orWhere(function ($guest) use ($email) {
                    $guest->where(fn ($q) => $q->where('user_id', 0)->orWhereNull('user_id'))
                        ->whereRaw('LOWER(payment_email) = ?', [$email]);
                });
            }
        });
    }

    public function forPayment(Request $request, int $orderId): Order
    {
        $token = (string) $request->header('X-Order-Token');
        $query = $request->user() ? $this->forUser($request->user()) : Order::query()->whereNotNull('mobile_token_hash')
            ->where('mobile_token_hash', hash('sha256', $token));

        return $query->where('source', 'ios')->findOrFail($orderId);
    }
}
