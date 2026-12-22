<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\Fortify\PasswordValidationRules;
use App\Exceptions\MobileException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\MobileAuth;
use App\Models\User;
use App\Notifications\MobileVerificationCode;
use App\Services\CheckoutAccountService;
use App\Services\Mobile\CustomerProfile;
use Illuminate\Auth\Events\Verified;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Features;
use Laravel\Jetstream\Jetstream;

final class AuthController extends Controller
{
    use PasswordValidationRules;

    public function register(Request $request, CheckoutAccountService $accounts): JsonResponse
    {
        abort_unless(Features::enabled(Features::registration()), 403);
        $rules = CustomerProfile::rules();
        $rules['email'][] = 'unique:users,email';
        $rules['password'] = array_merge($this->passwordRules(), ['max:1024']);
        if (Jetstream::hasTermsAndPrivacyPolicyFeature()) {
            $rules['terms'] = ['required', 'accepted'];
        }
        $data = $this->validated($request, $rules);

        return DB::transaction(function () use ($data, $accounts) {
            $details = CustomerProfile::details($data);
            $user = $accounts->create($details + ['email' => $data['email']], $data['password']);
            if (isset($details['house_number'])) {
                $user->details->update(['house_number' => $details['house_number']]);
            }

            return $this->issueToken($user, 201);
        });
    }

    public function login(Request $request, RateLimiter $limiter): JsonResponse
    {
        $data = $this->validated($request, [
            'email' => ['required', 'string', 'email:rfc', 'max:191'],
            'password' => ['required', 'string', 'max:1024'],
            'code' => ['sometimes', 'required', 'string', 'regex:/\A[0-9]{6}\z/'],
            'recoveryCode' => ['sometimes', 'required', 'string', 'max:128'],
        ]);

        $key = 'mobile-login:'.hash('sha256', $data['email']);
        abort_if($limiter->hit($key, 60) > 5, 429, '', ['Retry-After' => $limiter->availableIn($key)]);

        // Lock through single-use recovery code replacement and token creation.
        return DB::transaction(function () use ($data, $limiter, $key) {
            $user = User::where('email', $data['email'])->lockForUpdate()->first();
            if (! $user) {
                Hash::make($data['password']);
            }
            if (! $user || ! Hash::check($data['password'], $user->password) || ! MobileAuth::activeCustomer($user)) {
                throw new MobileException('invalid_credentials', 'E-mail adresa ili lozinka nije ispravna.', 401, 'Incorrect email or password.');
            }

            if ($user->hasEnabledTwoFactorAuthentication()) {
                if (! isset($data['code']) && ! isset($data['recoveryCode'])) {
                    return response()->json(['status' => 'two_factor_required'], 202);
                }
                $this->verifySecondFactor($user, $data);
            }

            $limiter->clear($key);

            return $this->issueToken($user, 200);
        });
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['loggedOut' => true]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        abort_unless(Features::enabled(Features::resetPasswords()), 403);
        $data = $this->validated($request, ['email' => ['required', 'string', 'email:rfc', 'max:191']]);
        // The web reset template renders an absolute URL. Do not derive its host from a mobile request.
        URL::forceRootUrl(config('app.url'));
        try {
            Password::broker(config('fortify.passwords'))->sendResetLink($data);
        } finally {
            URL::forceRootUrl(null);
        }

        return response()->json([
            'status' => 'accepted',
            'message' => app()->isLocale('en')
                ? 'If an account exists, we will send a password reset link.'
                : 'Ako račun postoji, poslat ćemo poveznicu za ponovno postavljanje lozinke.',
        ], 202);
    }

    public function sendVerification(Request $request, RateLimiter $limiter): JsonResponse
    {
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return response()->json(['emailVerified' => true]);
        }

        $key = $this->verificationKey($user);
        abort_if($limiter->hit($key.':send', 60) > 1, 429, '', ['Retry-After' => $limiter->availableIn($key.':send')]);
        $code = sprintf('%06d', random_int(0, 999999));
        abort_unless(Cache::put($key, Hash::make($code), 600), 503);
        $user->notify((new MobileVerificationCode($code))->locale(app()->getLocale()));

        return response()->json(['status' => 'code_required', 'expiresIn' => 600], 202);
    }

    public function verify(Request $request, RateLimiter $limiter): JsonResponse
    {
        $data = $this->validated($request, ['code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/']]);

        return DB::transaction(function () use ($request, $data, $limiter) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $key = $this->verificationKey($user);
            abort_if($limiter->hit($key.':verify', 600) > 5, 429, '', ['Retry-After' => $limiter->availableIn($key.':verify')]);
            $digest = Cache::get($key);
            if (! $digest || ! Hash::check($data['code'], $digest)) {
                throw new MobileException('invalid_verification_code', 'Kod nije ispravan ili je istekao.', 422, 'Invalid or expired code.');
            }
            Cache::forget($key);
            $user->markEmailAsVerified();
            event(new Verified($user));

            return response()->json(['emailVerified' => true]);
        });
    }

    private function validated(Request $request, array $rules): array
    {
        $input = $request->json()->all();
        if (is_string($input['email'] ?? null)) {
            $input['email'] = mb_strtolower($input['email']);
        }

        return Validator::make($input, $rules)->validate();
    }

    private function issueToken(User $user, int $status): JsonResponse
    {
        $token = $user->createToken(MobileAuth::TOKEN_NAME, ['mobile']);

        return response()->json([
            'token' => $token->plainTextToken,
            'tokenType' => 'Bearer',
            'expiresAt' => $token->accessToken->created_at->copy()->addDays(MobileAuth::TOKEN_DAYS)->toIso8601String(),
            'verificationRequired' => Features::enabled(Features::emailVerification()) && ! $user->hasVerifiedEmail(),
            'profile' => CustomerProfile::present($user),
        ], $status);
    }

    private function verifySecondFactor(User $user, array $data): void
    {
        if (isset($data['recoveryCode']) && $user->two_factor_recovery_codes) {
            foreach ($user->recoveryCodes() as $code) {
                if (hash_equals($code, $data['recoveryCode'])) {
                    $user->replaceRecoveryCode($code);

                    return;
                }
            }
        } elseif (isset($data['code']) && app(TwoFactorAuthenticationProvider::class)->verify(
            decrypt($user->two_factor_secret), $data['code']
        )) {
            return;
        }

        throw new MobileException('invalid_two_factor_code', 'Neispravan kod za prijavu.', 422, 'Invalid sign-in code.');
    }

    private function verificationKey(User $user): string
    {
        return 'mobile-email:'.$user->id.':'.hash('sha256', $user->email);
    }
}
