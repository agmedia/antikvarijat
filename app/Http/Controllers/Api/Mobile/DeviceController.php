<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Exceptions\MobileException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Mobile\NotificationPreferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class DeviceController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = Validator::make($request->json()->all(), [
            'token' => ['bail', 'required', 'string', 'regex:/\A(?:[0-9a-fA-F]{2}){16,256}\z/'],
            'environment' => 'sometimes|string|in:sandbox,production',
        ])->validate();
        $token = strtolower($data['token']);
        $hash = hash_hmac('sha256', $token, config('app.key'));

        return DB::transaction(function () use ($request, $data, $token, $hash) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $access = $user->tokens()->lockForUpdate()->findOrFail($request->user()->currentAccessToken()->id);
            $existing = DB::table('mobile_devices')->where('token_hash', $hash)->lockForUpdate()->first();
            if ($existing && (int) $existing->user_id !== (int) $user->id) {
                throw new MobileException('device_conflict', 'Uklonite uređaj s prethodnog računa.', 409,
                    'Remove this device from the previous account.');
            }

            // One installation per bearer. Rebind the same token only within the same account.
            DB::table('mobile_devices')->where('access_token_id', $access->id)->where('token_hash', '!=', $hash)->delete();
            $row = [
                'user_id' => $user->id, 'access_token_id' => $access->id,
                'encrypted_token' => Crypt::encryptString($token),
                'environment' => $data['environment'] ?? 'sandbox',
                'locale' => app()->getLocale(), 'updated_at' => now(),
            ];
            if ($existing) {
                DB::table('mobile_devices')->where('id', $existing->id)->where('user_id', $user->id)->update($row);
            } elseif (! DB::table('mobile_devices')->insertOrIgnore($row + ['token_hash' => $hash, 'created_at' => now()])) {
                throw new MobileException('device_conflict', 'Uređaj je već registriran.', 409,
                    'This device is already registered.');
            }
            $id = DB::table('mobile_devices')->where('token_hash', $hash)->value('id');

            return response()->json(['deviceId' => (int) $id, 'registered' => true, 'mode' => 'fake']);
        }, 3);
    }

    public function revoke(Request $request): JsonResponse
    {
        DB::table('mobile_devices')
            ->where('user_id', $request->user()->id)
            ->where('access_token_id', $request->user()->currentAccessToken()->id)->delete();

        return response()->json(['registered' => false]);
    }

    public function preferences(Request $request, NotificationPreferences $preferences): JsonResponse
    {
        $userId = $request->user()->id;
        if ($request->isMethod('patch')) {
            $data = Validator::make($request->json()->all(), [
                'orders' => 'sometimes|boolean', 'books' => 'sometimes|boolean',
                'promotions' => 'sometimes|boolean', 'promotionConsent' => 'sometimes|boolean',
            ])->validate();

            return response()->json(['preferences' => $preferences->update($userId, $data)]);
        }

        return response()->json(['preferences' => $preferences->get($userId)]);
    }
}
