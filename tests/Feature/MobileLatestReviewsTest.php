<?php

namespace Tests\Feature;

use App\Models\ProductReview;
use Illuminate\Support\Facades\DB;

class MobileLatestReviewsTest extends MobileCatalogueTestCase
{
    public function test_missing_and_empty_review_tables_return_empty_arrays(): void
    {
        $this->getJson('/api/mobile/reviews/latest')->assertOk()->assertExactJson(['items' => []]);
        $this->getJson('/api/mobile/reviews')->assertOk()->assertExactJson(['items' => [], 'hasMore' => false]);
        $this->installReviews();
        $this->getJson('/api/mobile/reviews/latest')->assertOk()->assertExactJson(['items' => []]);
        $this->getJson('/api/mobile/reviews')->assertOk()->assertExactJson(['items' => [], 'hasMore' => false]);
    }

    public function test_only_public_cards_and_clean_approved_review_fields_are_exposed(): void
    {
        $this->installReviews();
        $this->book(1, ['special' => 12.5]);
        $this->review(1, [
            'reviewer_name' => 'Ana <b>K.</b> ana@example.test',
            'reviewer_email' => 'private@example.test', 'order_id' => 283, 'user_id' => 567,
            'order_product_id' => 32, 'invitation_id' => 46, 'approved_by' => 87,
            'title' => 'Odlično https://example.test/x', 'is_verified_purchase' => true,
            'body' => '<b>Čitam &amp; uživam.</b> www.example.test test.hr/put kontakt@example.test',
        ]);
        $this->review(2, ['status' => ProductReview::STATUS_PENDING]);
        $this->review(3, ['status' => ProductReview::STATUS_REJECTED]);

        $items = [[
            'book' => [
                'id' => 1, 'title' => 'Knjiga 1', 'author' => 'Ivana Brlić-Mažuranić',
                'image' => 'https://covers.test/books/1.webp', 'webUrl' => 'https://www.antikvarijat-biblos.hr/knjige/roman/1', 'price' => '12,50 €',
                'priceCents' => 1250, 'oldPrice' => '20,00 €',
            ],
            'review' => [
                'id' => 1, 'name' => 'Ana K.', 'rating' => 5, 'title' => 'Odlično',
                'body' => 'Čitam & uživam.', 'verified' => true, 'date' => '17.12.2026.',
            ],
        ]];
        $this->getJson('/api/mobile/reviews/latest')->assertOk()->assertExactJson(['items' => $items]);
        $this->getJson('/api/mobile/reviews')->assertOk()->assertExactJson(['items' => $items, 'hasMore' => false]);
    }

    public function test_five_most_recent_eligible_reviews_are_loaded_in_one_batch(): void
    {
        $this->installReviews();
        foreach (range(1, 6) as $id) {
            $this->book($id);
            $this->review($id, ['product_id' => $id]);
        }
        $this->review(7, ['product_id' => 1, 'approved_at' => '2026-12-18 00:00:00']);
        foreach ([8 => ['status' => false], 9 => ['quantity' => 0], 10 => ['price' => 0],
            11 => ['image' => null], 12 => ['url' => '']] as $id => $attributes) {
            $this->book($id, $attributes);
            $this->review($id, ['product_id' => $id]);
        }
        $this->review(13, ['product_id' => 999]);

        DB::enableQueryLog();
        $items = $this->getJson('/api/mobile/reviews/latest?limit=999')->assertOk()->json('items');
        $this->assertLessThanOrEqual(5, count(DB::getQueryLog()));
        $this->assertSame([7, 6, 5, 4, 3], array_column(array_column($items, 'review'), 'id'));
        $this->assertSame([1, 6, 5, 4, 3], array_column(array_column($items, 'book'), 'id'));
    }

    public function test_all_reviews_are_paged_after_moderation_and_availability_filtering(): void
    {
        $this->installReviews();
        $this->book(1);
        $this->book(2, ['quantity' => 0]);
        $this->book(3, ['status' => false]);
        foreach (range(1, 17) as $id) {
            $this->review($id, ['approved_at' => $id === 1 ? '2026-12-18 00:00:00' : '2026-12-17 10:00:00']);
        }
        $this->review(18, ['product_id' => 2]);
        $this->review(19, ['product_id' => 3]);
        $this->review(20, ['status' => ProductReview::STATUS_PENDING]);
        $this->review(21, ['status' => ProductReview::STATUS_REJECTED]);

        DB::enableQueryLog();
        $first = $this->getJson('/api/mobile/reviews?limit=999')->assertOk()
            ->assertJsonPath('hasMore', true)->assertJsonCount(15, 'items')->json('items');
        $this->assertLessThanOrEqual(5, count(DB::getQueryLog()));
        $second = $this->getJson('/api/mobile/reviews?page=2')->assertOk()
            ->assertJsonPath('hasMore', false)->assertJsonCount(2, 'items')->json('items');
        $ids = array_column(array_column(array_merge($first, $second), 'review'), 'id');
        $this->assertSame(array_merge([1], range(17, 2)), $ids);
        $this->getJson('/api/mobile/reviews?page=3')->assertOk()->assertExactJson(['items' => [], 'hasMore' => false]);
        $this->getJson('/api/mobile/reviews/latest?page=2')->assertOk()
            ->assertExactJson(['items' => array_slice($first, 0, 5)]);
    }

    public function test_invalid_page_numbers_return_json_validation_errors(): void
    {
        foreach (['0', '-1', '1.2', 'abc', '10001'] as $page) {
            $this->get('/api/mobile/reviews?page=' . $page)->assertStatus(422)->assertJsonValidationErrors(['page']);
        }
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
