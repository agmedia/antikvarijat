<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered()
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
        $response->assertSee('class="auth-password-field"', false);
        $response->assertDontSee('class="password-toggle"', false);
    }

    public function test_users_can_authenticate_using_the_login_screen()
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(RouteServiceProvider::HOME);
    }

    public function test_customer_login_from_checkout_returns_to_the_same_checkout_url()
    {
        $user = User::factory()->create();

        $response = $this
            ->withSession([
                'checkout.address' => ['fname' => '', 'lname' => '', 'email' => ''],
            ])
            ->post('/login', [
                'email' => $user->email,
                'password' => 'password',
                '_redirect_to' => '/naplata?step=podaci',
            ]);

        $this->assertAuthenticatedAs($user);
        $response->assertRedirect('/naplata?step=podaci');
    }

    public function test_login_ignores_non_checkout_redirects()
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            '_redirect_to' => '//example.com/account',
        ]);

        $this->assertAuthenticatedAs($user);
        $response->assertRedirect(RouteServiceProvider::HOME);
    }

    public function test_two_factor_customer_login_from_checkout_returns_to_checkout()
    {
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code'])),
        ])->save();

        $loginResponse = $this
            ->withSession([
                'checkout.address' => ['fname' => '', 'lname' => '', 'email' => ''],
            ])
            ->post('/login', [
                'email' => $user->email,
                'password' => 'password',
                '_redirect_to' => '/naplata?step=podaci',
            ]);

        $loginResponse->assertRedirect(route('two-factor.login'));

        $response = $this->post('/two-factor-challenge', [
            'recovery_code' => 'recovery-code',
        ]);

        $this->assertAuthenticatedAs($user);
        $response->assertRedirect('/naplata?step=podaci');
    }

    public function test_administrator_login_ignores_frontend_intended_url()
    {
        $admin = $this->createAdministrator();

        $response = $this->withSession(['url.intended' => route('moj-racun')])
            ->post('/login', [
                'email' => $admin->email,
                'password' => 'password',
            ]);

        $this->assertAuthenticatedAs($admin);
        $response->assertRedirect(route('dashboard'));
        $this->assertFalse(session()->has('url.intended'));
    }

    public function test_administrator_google_login_entry_ignores_frontend_redirect()
    {
        $admin = $this->createAdministrator();

        $response = $this->actingAs($admin)->post(route('google.login.redirect'), [
            'redirect' => route('moj-racun'),
        ]);

        $response->assertRedirect(route('dashboard'));
    }

    public function test_administrator_cannot_open_customer_account()
    {
        $admin = $this->createAdministrator();

        $response = $this->actingAs($admin)->get(route('moj-racun'));

        $response->assertRedirect(route('dashboard'));
    }

    public function test_administrator_two_factor_login_ignores_frontend_intended_url()
    {
        $admin = $this->createAdministrator();
        $admin->forceFill([
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code'])),
        ])->save();

        $loginResponse = $this->withSession(['url.intended' => route('moj-racun')])
            ->post('/login', [
                'email' => $admin->email,
                'password' => 'password',
            ]);

        $loginResponse->assertRedirect(route('two-factor.login'));

        $response = $this->post('/two-factor-challenge', [
            'recovery_code' => 'recovery-code',
        ]);

        $this->assertAuthenticatedAs($admin);
        $response->assertRedirect(route('dashboard'));
        $this->assertFalse(session()->has('url.intended'));
    }

    public function test_users_can_not_authenticate_with_invalid_password()
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    private function createAdministrator(): User
    {
        $admin = User::factory()->create();

        $admin->details()->create([
            'fname' => 'Admin',
            'role' => 'admin',
            'status' => true,
        ]);

        return $admin;
    }

    public function test_google_login_uses_a_post_form_instead_of_a_crawlable_link(): void
    {
        $this->configureGoogleLogin();

        $response = $this->get('/login');

        $response->assertOk();
        $response->assertSee('id="google-login-form" method="POST" action="'.route('google.login.redirect').'"', false);
        $response->assertSee('name="redirect" value="'.url('/login').'"', false);
        $response->assertSee('form="google-login-form"', false);
        $this->assertSame(['POST'], app('router')->getRoutes()->getByName('google.login.redirect')->methods());
    }

    public function test_google_login_post_preserves_return_url_state_nonce_and_pkce(): void
    {
        $this->configureGoogleLogin();

        $response = $this->post(route('google.login.redirect'), [
            'redirect' => url('/kosarica'),
        ]);

        $response->assertStatus(302);
        $location = $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertSame('accounts.google.com', parse_url($location, PHP_URL_HOST));
        $this->assertSame('test.apps.googleusercontent.com', $query['client_id']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(session('google_login_transaction.state'), $query['state']);
        $this->assertSame(session('google_login_transaction.nonce'), $query['nonce']);
        $this->assertNotEmpty($query['code_challenge']);
        $this->assertSame(url('/kosarica'), session('google_login_transaction.redirect'));
    }

    private function configureGoogleLogin(): void
    {
        config([
            'services.google_login.enabled' => true,
            'services.google_login.client_id' => 'test.apps.googleusercontent.com',
            'services.google_login.client_secret' => 'test-secret',
        ]);
    }
}
