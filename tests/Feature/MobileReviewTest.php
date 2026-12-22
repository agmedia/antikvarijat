<?php

namespace Tests\Feature;

use App\Models\ProductReview;
use Illuminate\Support\Facades\DB;

class MobileReviewTest extends MobileCatalogueTestCase
{
    public function test_old_catalogue_without_reviews_and_empty_review_table_have_different_submission_flags(): void
    {
        $this->book(1);
        $empty = [
            'count' => 0, 'average' => 0.0, 'distribution' => [0, 0, 0, 0, 0],
            'reviews' => [], 'hasMore' => false, 'canSubmit' => false,
        ];
        $this->getJson('/api/mobile/books/1/reviews')->assertOk()->assertExactJson($empty);

        $this->installReviews();
        $empty['canSubmit'] = true;
        $this->getJson('/api/mobile/books/1/reviews')->assertOk()->assertExactJson($empty);
    }

    public function test_only_approved_public_fields_for_the_requested_book_are_returned(): void
    {
        $this->installReviews();
        $this->book(1);
        $this->book(2);
        $this->review(1, [
            'reviewer_name' => 'Ana <b>K.</b> ana@example.test',
            'reviewer_email' => 'private@example.test', 'order_id' => 8123, 'user_id' => 77,
            'order_product_id' => 100, 'invitation_id' => 101, 'approved_by' => 10,
            'title' => 'Odlično <script>alert(1)</script> https://example.test/x',
            'body' => '<b>Čitam &amp; uživam.</b> www.example.test test.hr/put kontakt@example.test',
            'is_verified_purchase' => true,
        ]);
        $this->review(2, ['status' => ProductReview::STATUS_PENDING, 'rating' => 1]);
        $this->review(3, ['status' => ProductReview::STATUS_REJECTED, 'rating' => 1]);
        $this->review(4, ['product_id' => 2, 'rating' => 1]);

        $this->getJson('/api/mobile/books/1/reviews')->assertOk()->assertExactJson([
            'count' => 1, 'average' => 5.0, 'distribution' => [1, 0, 0, 0, 0],
            'reviews' => [[
                'id' => 1, 'name' => 'Ana K.', 'rating' => 5, 'title' => 'Odlično',
                'body' => 'Čitam & uživam.', 'verified' => true, 'date' => '17.12.2026.',
            ]],
            'hasMore' => false, 'canSubmit' => true,
        ]);
    }

    public function test_statistics_cover_all_pages_and_latest_approval_wins_with_stable_ties(): void
    {
        $this->installReviews();
        $this->book(1);
        foreach ([1 => 5, 2 => 4, 3 => 4, 4 => 3, 5 => 2, 6 => 1, 7 => 5] as $id => $rating) {
            $this->review($id, ['rating' => $rating, 'approved_at' => $id === 1 ? '2026-12-18 00:00:00' : '2026-12-17 10:00:00']);
        }
        $this->review(8, ['approved_at' => null, 'created_at' => '2026-11-01 10:00:00', 'reviewer_name' => 'name@example.test']);

        $first = $this->getJson('/api/mobile/books/1/reviews?page=1')->assertOk()->assertJsonPath('hasMore', true);
        $this->assertSame([1, 7, 6, 5, 4, 3], array_column($first->json('reviews'), 'id'));
        $second = $this->getJson('/api/mobile/books/1/reviews?page=2')->assertOk()->assertJsonPath('hasMore', false);
        $this->assertSame([2, 8], array_column($second->json('reviews'), 'id'));
        $second->assertJsonPath('reviews.1.date', '01.11.2026.')->assertJsonPath('reviews.1.name', 'Čitatelj')
            ->assertJsonPath('reviews.1.title', null)->assertJsonPath('reviews.1.verified', false);
        $last = $this->getJson('/api/mobile/books/1/reviews?page=3')->assertOk()
            ->assertJsonPath('reviews', [])->assertJsonPath('hasMore', false);
        foreach ([$first, $second, $last] as $response) {
            $response->assertJsonPath('count', 8)->assertJsonPath('average', 3.63)
                ->assertJsonPath('distribution', [3, 2, 1, 1, 1]);
        }
    }

    public function test_unavailable_books_and_invalid_pages_do_not_fall_back_to_the_website(): void
    {
        $this->book(1, ['quantity' => 0]);
        $this->book(2, ['status' => false]);
        $this->book(3, ['price' => 0]);
        $this->book(4);
        foreach (['1', '2', '3', '999', 'invalid'] as $id) {
            $this->get("/api/mobile/books/$id/reviews")->assertNotFound()->assertJsonStructure(['message']);
        }
        $this->get('/api/mobile/books/4/reviews?page=0')->assertStatus(422)->assertJsonValidationErrors(['page']);
    }

    private function installReviews(): void
    {
        require_once database_path('migrations/2026_08_09_130000_add_product_reviews_and_isbn.php');
        (new \AddProductReviewsAndIsbn())->up();
    }

    private function review(int $id, array $attributes): void
    {
        DB::table('product_reviews')->insert($attributes + [
            'id' => $id, 'product_id' => 1, 'reviewer_name' => 'Ana', 'rating' => 5,
            'body' => 'Odlična knjiga.', 'status' => ProductReview::STATUS_APPROVED,
            'approved_at' => '2026-12-17 10:00:00',
        ]);
    }
}
