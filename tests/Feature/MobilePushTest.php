<?php

namespace Tests\Feature;

use App\Services\Mobile\MobilePush;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

class MobilePushTest extends MobileCatalogueTestCase
{
    use CreatesMobileCustomers;

    private const DEVICES = '/api/mobile/devices/apns';
    private const PREFERENCES = '/api/mobile/notifications/preferences';
    private array $auth;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Http::fake();
        DB::statement('PRAGMA foreign_keys=ON');
        $this->createMobileCustomerTables();
        (require database_path('migrations/2026_12_22_101000_create_mobile_watches.php'))->up();
        (require database_path('migrations/2026_12_22_150000_create_mobile_notifications.php'))->up();
        $this->auth = $this->tokenFor($this->customer());
        $this->token = bin2hex(random_bytes(32));
    }

    public function test_device_is_encrypted_scoped_and_revoked_with_the_bearer(): void
    {
        $data = ['token' => $this->token];
        $this->putJson(self::DEVICES, $data)->assertUnauthorized();
        $this->putJson(self::DEVICES, ['token' => 'invalid'], $this->auth)->assertStatus(422);
        $id = $this->putJson(self::DEVICES, $data, $this->auth)
            ->assertOk()->assertJsonPath('mode', 'fake')->assertDontSee($this->token)->json('deviceId');
        $this->putJson(self::DEVICES, ['token' => strtoupper($this->token)], $this->auth)
            ->assertOk()->assertJsonPath('deviceId', $id);
        $row = DB::table('mobile_devices')->first();
        $this->assertSame($this->token, Crypt::decryptString($row->encrypted_token));
        $this->assertStringNotContainsString($this->token, json_encode($row));
        $other = $this->tokenFor($this->customer('maja@example.test'));
        $this->putJson(self::DEVICES, $data, $other)->assertStatus(409)->assertJsonPath('code', 'device_conflict');
        $this->deleteJson(self::DEVICES, [], $other)->assertOk();
        $this->assertDatabaseCount('mobile_devices', 1);
        $this->putJson(self::DEVICES, ['token' => bin2hex(random_bytes(48))], $this->auth)->assertOk();
        $this->assertDatabaseCount('mobile_devices', 1);
        $this->postJson('/api/mobile/auth/logout', [], $this->auth)->assertOk();
        $this->assertDatabaseCount('mobile_devices', 0);
        $this->putJson(self::DEVICES, $data, $other)->assertOk();
        $this->deleteJson(self::DEVICES, [], $other)->assertOk();
        $this->assertDatabaseCount('mobile_devices', 0);
    }

    public function test_promotions_require_explicit_consent_and_can_be_switched_off_independently(): void
    {
        $this->getJson(self::PREFERENCES, $this->auth)
            ->assertExactJson(['preferences' => ['orders' => true, 'books' => true, 'promotions' => false]]);
        $this->patchJson(self::PREFERENCES, ['promotions' => true], $this->auth + ['Accept-Language' => 'en'])
            ->assertStatus(422)->assertJsonPath('code', 'promotion_consent_required')
            ->assertJsonPath('message', 'Explicit consent is required for promotions.');
        $this->patchJson(self::PREFERENCES, ['promotions' => true, 'promotionConsent' => 1], $this->auth)
            ->assertStatus(422);
        $this->patchJson(self::PREFERENCES, ['promotions' => true, 'promotionConsent' => true, 'orders' => false], $this->auth)
            ->assertJsonPath('preferences.promotions', true)->assertJsonPath('preferences.orders', false);
        $this->assertNotNull(DB::table('mobile_notification_preferences')->value('opted_in_at'));
        $this->patchJson(self::PREFERENCES, ['promotions' => false], $this->auth)
            ->assertExactJson(['preferences' => ['orders' => false, 'books' => true, 'promotions' => false]]);
        $this->assertNotNull(DB::table('mobile_notification_preferences')->value('opted_out_at'));
        $other = $this->tokenFor($this->customer('maja@example.test'));
        $this->getJson(self::PREFERENCES, $other)->assertJsonPath('preferences.orders', true);
    }

    public function test_follow_notifications_are_localized_and_filtered_and_never_sent_outside_the_app(): void
    {
        $this->putJson(self::DEVICES, ['token' => $this->token], $this->auth + ['Accept-Language' => 'en'])->assertOk();
        $this->postJson('/api/mobile/follows', ['type' => 'author', 'authorId' => 1], $this->auth)->assertCreated();
        $this->book(1);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->assertDatabaseCount('mobile_push_deliveries', 1);
        $payload = json_decode(DB::table('mobile_push_deliveries')->value('payload'), true);
        $this->assertSame(['type' => 'book', 'id' => 1], $payload['target']);
        $this->assertSame('A book you follow is available.', $payload['aps']['alert']['body']);
        $this->patchJson(self::PREFERENCES, ['books' => false], $this->auth)->assertOk();
        $this->book(2);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->assertDatabaseCount('mobile_push_deliveries', 1);
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_order_events_use_current_ownership_and_status_not_private_details(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('payment_email')->nullable();
            $table->integer('order_status_id');
            $table->boolean('shipped')->default(false);
            $table->string('tracking_code')->nullable();
            $table->timestamps();
        });
        $id = $this->putJson(self::DEVICES, ['token' => $this->token], $this->auth)->assertOk()->json('deviceId');
        $userId = DB::table('mobile_devices')->where('id', $id)->value('user_id');
        foreach ([
            ['id' => 1, 'user_id' => $userId, 'order_status_id' => 1],
            ['id' => 2, 'user_id' => 0, 'order_status_id' => 1],
            ['id' => 3, 'user_id' => $userId, 'order_status_id' => 8],
            ['id' => 4, 'user_id' => $userId + 1, 'order_status_id' => 1],
        ] as $order) {
            DB::table('orders')->insert($order + [
                'payment_email' => 'ana@example.test', 'tracking_code' => 'private',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->artisan('mobile:check-orders')->assertExitCode(0);
        $this->artisan('mobile:check-orders')->assertExitCode(0);
        $this->assertDatabaseCount('mobile_push_deliveries', 1);
        $payload = DB::table('mobile_push_deliveries')->value('payload');
        $this->assertStringNotContainsString('private', $payload);
        $this->assertStringNotContainsString('ana@example.test', $payload);
        $this->assertSame(['type' => 'order', 'id' => 1], json_decode($payload, true)['target']);

        DB::table('orders')->where('id', 1)->update(['order_status_id' => 2, 'updated_at' => now()]);
        $this->artisan('mobile:check-orders')->assertExitCode(0);
        $this->assertDatabaseCount('mobile_push_deliveries', 2);
        $this->patchJson(self::PREFERENCES, ['orders' => false], $this->auth)->assertOk();
        DB::table('orders')->where('id', 1)->update(['order_status_id' => 3, 'updated_at' => now()]);
        $this->artisan('mobile:check-orders')->assertExitCode(0);
        $this->assertDatabaseCount('mobile_push_deliveries', 2);
        $this->travel(31)->days();
        $this->assertFalse(app(MobilePush::class)->activeDevices()->exists());
        $this->artisan('mobile:check-orders')->assertExitCode(0);
        $this->assertDatabaseCount('mobile_devices', 0);
        Http::assertNothingSent();
    }
}
