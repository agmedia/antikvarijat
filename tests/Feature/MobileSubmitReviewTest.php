<?php

namespace Tests\Feature;

use App\Models\ProductReview;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class MobileSubmitReviewTest extends MobileCatalogueTestCase
{
    private const URL = 'https://localhost/api/mobile/books/1/reviews';
    private const OTHER_BOOK = 'https://localhost/api/mobile/books/2/reviews';
    private const REVIEW = [
        'reviewer_name' => '  Ana  ',
        'reviewer_email' => ' Ana@Example.test ',
        'rating' => 5,
        'body' => '  Preporučujem ovu knjigu.  ',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.recaptcha.bypass_local' => false, 'app.key' => 'base64:' . base64_encode(random_bytes(32))]);

        require_once database_path('migrations/2026_08_09_130000_add_product_reviews_and_isbn.php');
        (new \AddProductReviewsAndIsbn())->up();
        $this->book(1);
        $this->book(2);
    }

    public function test_local_bypass_only_saves_public_fields_and_never_approves_or_verifies(): void
    {
        config(['services.recaptcha.bypass_local' => true]);
        Cache::put('admin.notification_counts', 8);
        $this->postJson(self::URL, self::REVIEW + [
            'product_id' => 2, 'title' => '  Odlično  ', 'status' => 'approved', 'is_verified_purchase' => true,
            'user_id' => 7, 'order_id' => 8, 'locale' => 'en', 'approved_by' => 4,
        ])->assertStatus(201)->assertExactJson(['status' => 'pending']);

        $this->assertDatabaseHas('product_reviews', [
            'product_id' => 1, 'reviewer_name' => 'Ana', 'reviewer_email' => 'ana@example.test',
            'rating' => 5, 'title' => 'Odlično', 'body' => 'Preporučujem ovu knjigu.', 'locale' => 'hr',
            'status' => 'pending', 'is_verified_purchase' => false, 'user_id' => null, 'order_id' => null,
            'approved_by' => null, 'approved_at' => null,
        ]);
        $this->assertFalse(Cache::has('admin.notification_counts'));
        $this->postJson(self::URL, ['reviewer_email' => 'ana@EXAMPLE.test'] + self::REVIEW)
            ->assertStatus(422)->assertJsonValidationErrors('reviewer_email');
        $this->postJson(self::OTHER_BOOK, self::REVIEW)->assertStatus(201);
        $this->assertDatabaseCount('product_reviews', 2);
        Mail::assertNothingSent();
    }

    public function test_invalid_fields_and_non_json_requests_cannot_send_mail_or_store_reviews(): void
    {
        $invalid = [
            'reviewer_name' => str_repeat('a', 192), 'reviewer_email' => 'not-an-email', 'rating' => 6,
            'title' => str_repeat('t', 192), 'body' => 'Prekratko', 'website' => 'spam', 'code' => null,
        ];
        $this->postJson(self::URL, $invalid)->assertStatus(422)->assertJsonValidationErrors(array_keys($invalid));
        $this->postJson(self::URL, ['body' => str_repeat('b', 5001), 'rating' => 0] + self::REVIEW)
            ->assertStatus(422)->assertJsonValidationErrors(['body', 'rating']);
        foreach ([123456, '12345', '12abc3', ''] as $code) {
            $this->postJson(self::URL, ['code' => $code] + self::REVIEW)
                ->assertStatus(422)->assertJsonValidationErrors('code');
        }
        $this->post(self::URL, self::REVIEW)->assertStatus(415);
        $this->postJson(str_replace('https:', 'http:', self::URL), self::REVIEW)->assertStatus(403);
        Mail::assertNothingSent();
        $this->assertDatabaseCount('product_reviews', 0);
    }

    public function test_reviews_are_disabled_for_missing_or_unavailable_books_and_old_catalogues(): void
    {
        $this->book(3, ['quantity' => 0]);
        $this->book(4, ['status' => false]);
        $this->book(5, ['price' => 0]);
        $this->book(6, ['image' => null]);
        foreach ([3, 4, 5, 6, 999] as $id) {
            $this->postJson("https://localhost/api/mobile/books/$id/reviews", self::REVIEW)->assertNotFound();
        }
        Schema::drop('product_reviews');
        $this->postJson(self::URL, self::REVIEW)->assertStatus(503);
        Mail::assertNothingSent();
    }

    public function test_code_is_bound_to_book_and_email_and_consumed_once(): void
    {
        $code = $this->requestCode();
        $this->assertDatabaseCount('product_reviews', 0);
        $this->postJson(self::OTHER_BOOK, ['code' => $code] + self::REVIEW)
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson(self::URL, ['code' => $code, 'reviewer_email' => 'drugi@example.test'] + self::REVIEW)
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson(self::URL, ['code' => $code, 'reviewer_email' => 'ana@example.test'] + self::REVIEW)
            ->assertStatus(201)->assertExactJson(['status' => 'pending']);
        $this->assertDatabaseHas('product_reviews', [
            'product_id' => 1, 'reviewer_email' => 'ana@example.test', 'status' => 'pending',
            'title' => null, 'is_verified_purchase' => false,
        ]);
        $this->postJson(self::URL, ['code' => $code] + self::REVIEW)
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertDatabaseCount('product_reviews', 1);
        Mail::assertSent(Mailable::class, 1);
    }

    public function test_development_bypass_is_ignored_outside_local_and_testing(): void
    {
        config(['services.recaptcha.bypass_local' => true]);
        $this->app['env'] = 'staging';
        try {
            $this->requestCode();
            $this->assertDatabaseCount('product_reviews', 0);
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_fifth_attempt_can_succeed_without_a_new_email(): void
    {
        $code = $this->requestCode();
        $wrong = $code === '000000' ? '000001' : '000000';
        for ($i = 0; $i < 4; $i++) {
            $this->postJson(self::URL, ['code' => $wrong] + self::REVIEW)
                ->assertStatus(422)->assertJsonValidationErrors('code');
        }
        $this->postJson(self::URL, ['code' => $code] + self::REVIEW)->assertStatus(201);
        $this->assertDatabaseCount('product_reviews', 1);
        Mail::assertSent(Mailable::class, 1);
    }

    public function test_duplicate_is_disclosed_only_after_verification_and_consumes_the_code(): void
    {
        ProductReview::query()->create([
            'product_id' => 1, 'reviewer_email' => 'ANA@example.test', 'status' => 'rejected',
        ] + self::REVIEW);
        $code = $this->requestCode();
        $this->postJson(self::URL, ['code' => $code] + self::REVIEW)
            ->assertStatus(422)->assertJsonValidationErrors('reviewer_email');
        $this->postJson(self::URL, ['code' => $code] + self::REVIEW)
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertDatabaseCount('product_reviews', 1);
    }

    public function test_five_wrong_attempts_invalidate_the_code(): void
    {
        $code = $this->requestCode();
        $wrong = $code === '000000' ? '000001' : '000000';
        foreach (array_merge(array_fill(0, 5, $wrong), [$code]) as $attempt) {
            $this->postJson(self::URL, ['code' => $attempt] + self::REVIEW)
                ->assertStatus(422)->assertJsonValidationErrors('code');
        }
        $this->assertDatabaseCount('product_reviews', 0);
        Mail::assertSent(Mailable::class, 1);
    }

    public function test_wrong_attempt_does_not_extend_ten_minute_expiration(): void
    {
        $code = $this->requestCode();
        $this->travel(9)->minutes();
        $wrong = $code === '000000' ? '000001' : '000000';
        $this->postJson(self::URL, ['code' => $wrong] + self::REVIEW)->assertStatus(422);
        $this->travel(61)->seconds();
        $this->postJson(self::URL, ['code' => $code] + self::REVIEW)
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertDatabaseCount('product_reviews', 0);
    }

    public function test_availability_is_rechecked_before_writing(): void
    {
        $code = $this->requestCode();
        DB::table('products')->where('id', 1)->update(['quantity' => 0]);
        $this->postJson(self::URL, ['code' => $code] + self::REVIEW)->assertNotFound();
        $this->assertDatabaseCount('product_reviews', 0);
    }

    public function test_mail_limits_apply_to_normalized_email_across_books_and_ips(): void
    {
        $this->requestCode();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
        $this->postJson(self::OTHER_BOOK, ['reviewer_email' => 'ana@example.test'] + self::REVIEW)
            ->assertStatus(429)->assertHeader('Retry-After');
        foreach ([202, 202, 429] as $status) {
            $this->travel(61)->seconds();
            $this->postJson(self::URL, self::REVIEW)->assertStatus($status);
        }
        Mail::assertSent(Mailable::class, 3);
    }

    public function test_ip_mail_limit_applies_across_different_email_addresses(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->postJson(self::URL, ['reviewer_email' => "reader$i@example.test"] + self::REVIEW)
                ->assertStatus($i === 11 ? 429 : 202);
        }
        Mail::assertSent(Mailable::class, 10);
    }

    private function requestCode(): string
    {
        $this->postJson(self::URL, self::REVIEW)->assertStatus(202)->assertExactJson(['status' => 'code_required']);
        $message = Mail::sent(Mailable::class)->last();
        $this->assertTrue($message->hasTo('ana@example.test'));
        $message->build();
        $this->assertSame(['code'], array_keys($message->viewData));
        $this->assertMatchesRegularExpression('/\A[0-9]{6}\z/', $message->viewData['code']);

        return $message->viewData['code'];
    }
}
