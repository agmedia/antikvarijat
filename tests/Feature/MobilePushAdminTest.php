<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Mobile\NotificationPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobilePushAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_simulation_enforces_consent_ownership_and_duplicate_prevention(): void
    {
        Http::fake();
        Notification::fake();
        DB::table('products')->insert([
            'id' => 42, 'name' => 'Priče iz davnine', 'slug' => 'price', 'url' => '/price',
            'image' => 'price.jpg', 'quantity' => 1, 'price' => 10, 'status' => true,
        ]);
        $customer = User::factory()->create();
        $customer->details()->create(['fname' => 'Ana', 'role' => 'customer', 'status' => true]);
        $auth = ['Authorization' => 'Bearer '.$customer->createToken('biblos-mobile', ['mobile'])->plainTextToken];
        $token = bin2hex(random_bytes(32));
        $deviceId = $this->putJson('/api/mobile/devices/apns', ['token' => $token], $auth)->assertOk()->json('deviceId');
        $url = route('mobile-push.test');
        $payload = ['device_id' => $deviceId, 'kind' => 'promotions', 'target_id' => 42, 'request_id' => (string) Str::uuid()];
        $this->post($url, $payload)->assertRedirect();
        $this->actingAs(User::factory()->create())->post($url, $payload)->assertForbidden();
        $admin = User::factory()->create();
        $admin->details()->create(['fname' => 'Admin', 'role' => 'admin', 'status' => true]);
        $this->actingAs($admin->fresh('details'));
        $this->get(route('mobile-push.index'))->assertOk()->assertSee('Simuliraj slanje')->assertDontSee($token);
        $this->post($url, $payload)->assertSessionHasErrors('device_id');
        $this->post($url, ['kind' => 'orders'] + $payload)->assertSessionHasErrors('target_id');
        $this->assertDatabaseCount('mobile_push_deliveries', 0);
        $prefs = app(NotificationPreferences::class);
        $prefs->update($customer->id, ['promotions' => true, 'promotionConsent' => true]);
        $this->post($url, $payload)->assertRedirect(route('mobile-push.index'));
        $this->post($url, $payload)->assertRedirect(route('mobile-push.index'));
        $this->get(route('mobile-push.index'))->assertOk()->assertSee('Knjiga #42')->assertDontSee($token);
        $prefs->update($customer->id, ['promotions' => false]);
        $this->post($url, ['request_id' => (string) Str::uuid()] + $payload)->assertSessionHasErrors('device_id');
        $this->assertDatabaseCount('mobile_push_deliveries', 1);
        Http::assertNothingSent();
        Notification::assertNothingSent();
    }
}
