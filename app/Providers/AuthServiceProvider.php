<?php

namespace App\Providers;

use App\Http\Middleware\MobileAuth;
use App\Models\User;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array
     */
    protected $policies = [
        // 'App\Models\Model' => 'App\Policies\ModelPolicy',
    ];

    /**
     * Register any authentication / authorization services.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerPolicies();

        // The storefront and administration also use auth:sanctum. A phone token is not a web session.
        Sanctum::authenticateAccessTokensUsing(static function ($token, bool $valid): bool {
            return $valid && ($token->name !== MobileAuth::TOKEN_NAME
                || (request()->is('api/mobile/*') && $token->created_at->gt(now()->subDays(MobileAuth::TOKEN_DAYS))));
        });

        User::updating(static function (User $user) {
            if ($user->isDirty('email') && $user->getOriginal('email_verified_at') !== null) {
                $user->email_verified_at = null;
            }
        });
        User::updated(static function (User $user) {
            if ($user->wasChanged(['email', 'password', 'two_factor_secret']) && Schema::hasTable('personal_access_tokens')) {
                $user->tokens()->where('name', MobileAuth::TOKEN_NAME)->delete();
            }
        });
    }
}
