<?php

namespace App\Http\Middleware;

use App\Exceptions\MobileException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Fortify\Features;
use Laravel\Sanctum\Guard;
use Laravel\Sanctum\PersonalAccessToken;

final class MobileAuth
{
    public const TOKEN_NAME = 'biblos-mobile';
    public const TOKEN_DAYS = 30;

    public function handle(Request $request, Closure $next, string $mode = 'required')
    {
        if ($mode === 'optional' && ! $request->headers->has('Authorization')) {
            $request->setUserResolver(static fn () => null);

            return $next($request);
        }

        // Resolve on this request only. Never accept a session or downgrade an invalid bearer to a guest.
        $guard = new Guard(app('auth'), config('sanctum.expiration'), 'users');
        $user = $request->bearerToken() ? $guard($request) : null;

        if (! $user instanceof User
            || ! $user->currentAccessToken() instanceof PersonalAccessToken
            || $user->currentAccessToken()->name !== self::TOKEN_NAME
            || ! in_array('mobile', $user->currentAccessToken()->abilities ?? [], true)
            || ! self::activeCustomer($user)) {
            throw new MobileException('unauthenticated', 'Prijavite se ponovno.', 401, 'Please sign in again.');
        }

        if ($mode !== 'unverified' && Features::enabled(Features::emailVerification()) && ! $user->hasVerifiedEmail()) {
            throw new MobileException('email_unverified', 'Potvrdite e-mail adresu.', 403, 'Verify your email address.');
        }

        $request->setUserResolver(static fn () => $user);

        return $next($request);
    }

    public static function activeCustomer(User $user): bool
    {
        return $user->details && $user->details->status && $user->details->role === 'customer';
    }
}
