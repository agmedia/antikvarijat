<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\MobileVerificationCode;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Features;

class MobileAccountTest extends MobileCatalogueTestCase
{
    use CreatesMobileCustomers;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->createMobileCustomerTables();
    }

    private function credentials(): array
    {
        return ['email' => 'ana@example.test', 'password' => 'sigurna-lozinka'];
    }

    private function address(): array
    {
        return [
            'firstName' => 'Ana', 'lastName' => 'Anić', 'email' => 'ana@example.test',
            'street' => 'Ilica', 'houseNumber' => '12 B', 'zip' => '10000', 'city' => 'Zagreb',
            'country' => 'Croatia', 'phone' => '+385911234567', 'company' => 'Primjer', 'oib' => '12345678901',
        ];
    }

    public function test_registration_profile_and_revocation_use_the_same_web_account(): void
    {
        $request = $this->credentials() + $this->address() + ['password_confirmation' => 'sigurna-lozinka'];
        $this->postJson('/api/mobile/auth/register', $request)->assertStatus(422)->assertJsonValidationErrors(['terms']);
        $request['terms'] = true;
        $request['email'] = 'ANA@example.test';
        $token = $this->postJson('/api/mobile/auth/register', $request)
            ->assertCreated()->assertJsonPath('profile.email', 'ana@example.test')
            ->assertJsonPath('profile.houseNumber', '12 B')->assertJsonPath('profile.emailVerified', false)
            ->assertJsonPath('profile.password', null)->assertJsonPath('verificationRequired', false)
            ->json('token');
        $this->assertDatabaseHas('user_details', ['address' => 'Ilica 12 B', 'state' => 'Croatia', 'role' => 'customer']);
        $this->assertDatabaseHas('roles', ['name' => 'customer']);
        $this->assertTrue(Hash::check('sigurna-lozinka', User::first()->password));
        $this->postJson('/api/mobile/auth/register', $request)->assertStatus(422)->assertJsonValidationErrors('email');

        $auth = ['Authorization' => 'Bearer '.$token];
        $this->getJson('/api/mobile/profile', $auth)->assertOk()->assertJsonPath('profile.street', 'Ilica');
        $this->patchJson('/api/mobile/profile', ['firstName' => 'Maja', 'role' => 'admin', 'emailVerified' => true], $auth)
            ->assertOk()->assertJsonPath('profile.name', 'Maja Anić')->assertJsonPath('profile.emailVerified', false);
        $this->assertDatabaseHas('user_details', ['fname' => 'Maja', 'role' => 'customer']);
        $this->getJson('/api/user', $auth)->assertUnauthorized();

        $other = $this->postJson('/api/mobile/auth/login', $this->credentials())->assertOk()->json('token');
        $this->postJson('/api/mobile/auth/logout', [], $auth)->assertOk();
        $this->getJson('/api/mobile/profile', $auth)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->getJson('/api/mobile/profile', ['Authorization' => 'Bearer '.$other])->assertOk();
        $this->travel(31)->days();
        $this->getJson('/api/mobile/profile', ['Authorization' => 'Bearer '.$other])->assertUnauthorized();
    }

    public function test_web_customer_login_and_forgot_password_are_localized_and_throttled(): void
    {
        $user = $this->customer();
        $en = ['Accept-Language' => 'en'];
        $this->postJson('/api/mobile/auth/login', $this->credentials(), $en)
            ->assertOk()->assertJsonPath('profile.houseNumber', '1a')->assertHeader('Content-Language', 'en');
        $reset = $this->postJson('/api/mobile/auth/forgot-password', ['email' => $user->email], $en)
            ->assertStatus(202)->assertJsonPath('message', 'If an account exists, we will send a password reset link.');
        $this->postJson('/api/mobile/auth/forgot-password', ['email' => 'unknown@example.test'], $en)
            ->assertExactJson($reset->json());
        Notification::assertSentTo($user, ResetPassword::class);

        $bad = ['password' => 'wrong'] + $this->credentials();
        $this->postJson('/api/mobile/auth/login', $bad, $en)->assertUnauthorized()->assertJsonPath('message', 'Incorrect email or password.');
        for ($i = 0; $i < 4; ++$i) {
            $this->postJson('/api/mobile/auth/login', $bad)->assertUnauthorized()
                ->assertJsonPath('message', 'E-mail adresa ili lozinka nije ispravna.');
        }
        $this->postJson('/api/mobile/auth/login', $bad)->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    }

    public function test_account_state_password_and_2fa_changes_are_enforced(): void
    {
        $user = $this->customer();
        $other = $user->createToken('web-token', ['*'])->plainTextToken;
        $this->getJson('/api/mobile/profile', ['Authorization' => 'Bearer '.$other])->assertUnauthorized();
        $user->tokens()->where('name', 'web-token')->delete();
        $auth = $this->tokenFor($user);
        $user->forceFill(['password' => Hash::make('new-password')])->save();
        $this->getJson('/api/mobile/profile', $auth)->assertUnauthorized();

        $user->forceFill([
            'password' => Hash::make('sigurna-lozinka'),
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code'])),
        ])->save();
        $this->postJson('/api/mobile/auth/login', $this->credentials())->assertStatus(202)
            ->assertExactJson(['status' => 'two_factor_required']);
        $this->assertSame(0, $user->tokens()->count());
        $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->with('test-secret', '010203')->once()->andReturn(true);
        $this->postJson('/api/mobile/auth/login', $this->credentials() + ['code' => '010203'])->assertOk();
        $request = $this->credentials() + ['recoveryCode' => 'recovery-code'];
        $this->postJson('/api/mobile/auth/login', $request)->assertOk();
        $this->postJson('/api/mobile/auth/login', $request)->assertStatus(422)->assertJsonPath('code', 'invalid_two_factor_code');

        $auth = $this->tokenFor($user);
        $user->details->update(['status' => 0]);
        $this->getJson('/api/mobile/profile', $auth)->assertUnauthorized();
        $this->postJson('/api/mobile/auth/login', $this->credentials())->assertUnauthorized();
    }

    public function test_email_must_be_verified_again_after_mobile_or_web_changes(): void
    {
        config(['fortify.features' => array_merge(config('fortify.features'), [Features::emailVerification()])]);
        $user = $this->customer();
        $auth = $this->tokenFor($user);
        $this->getJson('/api/mobile/profile', $auth)->assertForbidden()->assertJsonPath('code', 'email_unverified');
        $this->postJson('/api/mobile/auth/verify-email/send', [], $auth)->assertStatus(202);
        $code = Notification::sent($user, MobileVerificationCode::class)->first()->code;
        $this->postJson('/api/mobile/auth/verify-email', ['code' => $code === '111111' ? '222222' : '111111'], $auth)
            ->assertStatus(422)->assertJsonPath('code', 'invalid_verification_code');
        $this->postJson('/api/mobile/auth/verify-email', ['code' => $code], $auth)->assertOk()->assertJsonPath('emailVerified', true);
        $this->postJson('/api/mobile/auth/verify-email', ['code' => $code], $auth)->assertStatus(422);
        $this->getJson('/api/mobile/profile', $auth)->assertOk()->assertJsonPath('profile.emailVerified', true);

        $change = ['email' => 'maja@example.test'];
        $this->patchJson('/api/mobile/profile', $change, $auth)->assertStatus(422)->assertJsonPath('code', 'password_required');
        $this->patchJson('/api/mobile/profile', $change + $this->credentials(), $auth)
            ->assertOk()->assertJsonPath('profile.emailVerified', false)->assertJsonPath('loginRequired', true);
        $this->getJson('/api/mobile/profile', $auth)->assertUnauthorized();
        $user->refresh()->markEmailAsVerified();
        $user->update(['email' => 'third@example.test']);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_delivery_addresses_are_scoped_to_the_current_user(): void
    {
        $auth = $this->tokenFor($this->customer());
        $another = $this->tokenFor($this->customer('maja@example.test'));
        $this->postJson('/api/mobile/addresses', ['country' => 'invalid'], $auth)
            ->assertStatus(422)->assertJsonValidationErrors(['country', 'street', 'houseNumber']);
        $id = $this->postJson('/api/mobile/addresses', $this->address() + ['label' => 'Ured', 'user_id' => 2], $auth)
            ->assertCreated()->assertJsonPath('address.houseNumber', '12 B')->assertJsonPath('address.userId', null)->json('address.id');
        $this->getJson('/api/mobile/addresses', $another)->assertOk()->assertJsonPath('items', []);
        $this->putJson("/api/mobile/addresses/$id", $this->address(), $another)->assertNotFound();
        $this->deleteJson("/api/mobile/addresses/$id", [], $another)->assertNotFound();
        $this->putJson("/api/mobile/addresses/$id", ['city' => 'Split'] + $this->address(), $auth)
            ->assertOk()->assertJsonPath('address.city', 'Split');
        $this->getJson('/api/mobile/addresses', $auth)->assertJsonPath('items.0.id', $id)->assertJsonPath('hasMore', false);
        $this->deleteJson("/api/mobile/addresses/$id", [], $auth)->assertOk();
    }

    public function test_mobile_and_web_favorites_are_shared_without_opt_in_to_stock_notifications(): void
    {
        $this->book(1);
        $this->book(2, ['status' => false]);
        $user = $this->customer();
        $auth = $this->tokenFor($user);
        $another = $this->tokenFor($this->customer('maja@example.test'));
        $this->putJson('/api/mobile/favorites/2', [], $auth)->assertNotFound();
        $this->putJson('/api/mobile/favorites/1', [], $auth)->assertOk();
        $this->putJson('/api/mobile/favorites/1', [], $auth)->assertOk();
        $this->getJson('/api/mobile/favorites', $auth)->assertOk()->assertJsonPath('ids', [1]);
        $this->getJson('/api/mobile/favorites', $another)->assertOk()->assertJsonPath('ids', []);
        $this->deleteJson('/api/mobile/favorites/1', [], $another)->assertOk();
        $this->assertDatabaseCount('customer_favorites', 1);
        // MobileTestCase replaces the limiter. Restore the web middleware's normal non-crawler result.
        app(RateLimiter::class)->for('facebook-preview', static fn () => Limit::none());
        $this->actingAs($user, 'web')->getJson('/moj-racun/favorites')->assertOk()->assertJsonPath('ids', [1]);
        $this->deleteJson('/en/my-account/favorites/1')->assertOk();
        $this->assertDatabaseCount('customer_favorites', 0);
        Notification::assertNothingSent();
    }
}
