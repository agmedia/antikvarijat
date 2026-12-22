<?php

namespace Tests\Feature;

use App\Models\MobileBanner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

class MobileBannerAdminTest extends \Tests\TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = [
        'title' => 'Novi naslovi', 'title_en' => 'New titles', 'image_url' => 'media/test.jpg',
        'sort_order' => 2, 'active' => 1, 'category_path' => 'knjige',
        'starts_at' => '2026-12-01T10:00', 'ends_at' => '2026-12-22T12:30',
    ];

    public function test_only_an_active_administrator_can_create_edit_schedule_and_remove_banners(): void
    {
        $url = route('mobile-banners.store');
        $this->post($url, self::PAYLOAD)->assertRedirect();
        $this->actingAs(User::factory()->create())->post($url, self::PAYLOAD)->assertForbidden();
        $user = User::factory()->create();
        $user->details()->create(['fname' => 'Ana', 'lname' => 'Test', 'role' => 'admin', 'status' => true]);
        $this->actingAs($user->fresh('details'));
        $this->get(route('mobile-banners.create'))->assertOk()->assertSee('Engleski');
        $this->post($url, ['post_id' => 42] + self::PAYLOAD)->assertRedirect()->assertSessionHasErrors('category_path');
        $this->post($url, ['image_url' => 'javascript:fake'] + self::PAYLOAD)->assertSessionHasErrors('image_url');
        $this->post($url, ['ends_at' => '2026-11-15T10:00'] + self::PAYLOAD)->assertSessionHasErrors('ends_at');
        $this->assertDatabaseCount('mobile_banners', 0);
        $this->post($url, self::PAYLOAD)->assertRedirect(route('mobile-banners.index'));
        $banner = MobileBanner::firstOrFail();
        $this->get(route('mobile-banners.index'))->assertOk()->assertSee('Novi naslovi');
        $this->get(route('mobile-banners.edit', $banner))->assertOk()->assertSee('2026-12-22T12:30');
        $this->patch(route('mobile-banners.update', $banner), ['active' => 0] + self::PAYLOAD)
            ->assertRedirect(route('mobile-banners.index'));
        $this->assertFalse($banner->fresh()->active);
        $this->delete(route('mobile-banners.destroy', $banner))->assertRedirect(route('mobile-banners.index'));
        $this->assertDatabaseCount('mobile_banners', 0);
    }
}
