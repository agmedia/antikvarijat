<?php

namespace Tests\Feature;

use App\Services\Mobile\MobilePush;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class MobileFollowsTest extends MobileCatalogueTestCase
{
    use CreatesMobileCustomers;

    private array $auth;
    private object $push;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->createMobileCustomerTables();
        (require database_path('migrations/2026_12_22_101000_create_mobile_watches.php'))->up();
        $this->auth = $this->tokenFor($this->customer());
        $this->push = new class {
            public array $events = [];
            public bool $fail = false;

            public function book(int $userId, int $bookId, string $eventKey): void
            {
                $this->events[] = compact('userId', 'bookId', 'eventKey');
                if ($this->fail) {
                    throw new \RuntimeException('Temporary queue failure');
                }
            }
        };
        $this->app->instance(MobilePush::class, $this->push);
    }

    public function test_saved_search_uses_catalogue_filters_and_is_private_and_idempotent(): void
    {
        $this->book(1, ['price' => 10, 'name' => 'Priče iz davnine']);
        $this->book(2, ['price' => 30, 'name' => 'Priče iz davnine']);
        $filters = ['q' => 'price', 'maxPrice' => 1200, 'sort' => 'priceAsc'];
        $this->postJson('/api/mobile/searches', ['filters' => ['sort' => 'newest']], $this->auth + ['Accept-Language' => 'en'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_filters')->assertJsonPath('message', 'Choose valid search filters.');
        $this->postJson('/api/mobile/searches', ['filters' => ['q' => 'x', 'customerId' => 2]], $this->auth)
            ->assertStatus(422)->assertJsonPath('code', 'invalid_filters');
        $item = $this->postJson('/api/mobile/searches', ['name' => 'Priče', 'filters' => $filters], $this->auth)
            ->assertCreated()->assertJsonPath('item.notify', true)->json('item');
        $id = $item['id'];
        $this->postJson('/api/mobile/searches', ['filters' => array_reverse($filters)], $this->auth)
            ->assertOk()->assertJsonPath('item.id', $id);
        $this->getJson('/api/mobile/searches', $this->auth)->assertOk()->assertJsonPath('items.0.name', 'Priče');
        $this->getJson('/api/mobile/follows', $this->auth)->assertOk()->assertJsonPath('items', []);
        $this->getJson('/api/mobile/favorites', $this->auth)->assertOk()->assertJsonPath('ids', []);
        $this->getJson("/api/mobile/searches/$id/books", $this->auth)
            ->assertOk()->assertJsonCount(1, 'books')->assertJsonPath('books.0.id', 1);

        $another = $this->tokenFor($this->customer('maja@example.test'));
        $this->getJson("/api/mobile/searches/$id/books", $another)->assertNotFound();
        $this->patchJson("/api/mobile/searches/$id", ['notify' => false], $another)->assertNotFound();
        $this->deleteJson("/api/mobile/searches/$id", [], $another)->assertNotFound();
        $this->deleteJson("/api/mobile/follows/$id", [], $this->auth)->assertNotFound();
        DB::table('products')->where('id', 2)->update(['price' => 10]);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->assertSame([2], array_column($this->push->events, 'bookId'));
        $this->patchJson("/api/mobile/searches/$id", ['notify' => false], $this->auth)
            ->assertOk()->assertJsonPath('item.notify', false);
        $this->book(3, ['name' => 'Priče', 'price' => 10]);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->patchJson("/api/mobile/searches/$id", ['notify' => true], $this->auth)->assertOk();
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->assertCount(1, $this->push->events);
        $this->deleteJson("/api/mobile/searches/$id", [], $this->auth)->assertOk();
        $this->assertDatabaseCount('mobile_watch_books', 0);
    }

    public function test_author_any_edition_and_exact_edition_overlap_without_duplicate_events(): void
    {
        $book = ['name' => 'Priče iz davnine', 'isbn' => '978-0-306-40615-7'];
        $this->book(1, $book);
        $this->book(2, ['isbn' => null] + $book);
        $this->book(3, ['name' => 'Druga knjiga']);
        $this->book(4, ['author_id' => 2, 'isbn' => null] + $book);
        $this->postJson('/api/mobile/follows', ['type' => 'author', 'authorId' => 999], $this->auth)->assertNotFound();
        $author = $this->follow(['type' => 'author', 'authorId' => 1]);
        $any = $this->follow(['type' => 'anyEdition', 'bookId' => 1]);
        $exact = $this->follow(['type' => 'exactEdition', 'bookId' => 1]);
        $fallback = $this->follow(['type' => 'exactEdition', 'bookId' => 2]);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->assertSame([], $this->push->events);

        $this->book(5, ['isbn' => '9780306406157'] + $book);
        $this->getJson("/api/mobile/follows/$author/books", $this->auth)->assertOk()->assertJsonCount(4, 'books');
        $this->getJson("/api/mobile/follows/$any/books", $this->auth)->assertOk()->assertJsonCount(3, 'books');
        $this->getJson("/api/mobile/follows/$exact/books", $this->auth)->assertOk()->assertJsonCount(2, 'books');
        $this->getJson("/api/mobile/follows/$fallback/books", $this->auth)->assertOk()->assertJsonCount(1, 'books');
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->assertSame([5], array_column($this->push->events, 'bookId'));
        Notification::assertNothingSent();
    }

    public function test_held_copy_is_not_announced_before_payment_is_resolved(): void
    {
        DB::statement('CREATE TABLE checkout_reservations (order_id INTEGER, product_id INTEGER, quantity INTEGER, expires_at TEXT)');
        $this->book(1);
        DB::table('checkout_reservations')->insert(['order_id' => 12, 'product_id' => 1,
            'quantity' => 1, 'expires_at' => now()->subMinutes(20)]);
        $id = $this->follow(['type' => 'restock', 'bookId' => 1]);
        $this->postJson('/api/mobile/searches', ['filters' => ['maxPrice' => 3000]], $this->auth)->assertCreated();
        $this->getJson("/api/mobile/follows/$id/books", $this->auth)->assertOk()->assertJsonCount(0, 'books');
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->assertSame([], $this->push->events);

        DB::table('checkout_reservations')->where('order_id', 12)->delete();
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->assertSame([1], array_column($this->push->events, 'bookId'));
    }

    public function test_restock_and_retry_use_stable_event_keys_until_stock_runs_out_again(): void
    {
        $this->book(1, ['quantity' => 0]);
        $this->follow(['type' => 'restock', 'bookId' => 1]);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->assertSame([], $this->push->events);
        DB::table('products')->where('id', 1)->update(['quantity' => 1]);
        $this->push->fail = true;
        $this->artisan('mobile:check-follows')->assertExitCode(1);
        $this->push->fail = false;
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        DB::table('products')->where('id', 1)->update(['quantity' => 0]);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        DB::table('products')->where('id', 1)->update(['quantity' => 2]);
        $this->artisan('mobile:check-follows')->assertExitCode(0);
        $this->assertCount(3, $this->push->events);
        $this->assertSame($this->push->events[0], $this->push->events[1]);
        $this->assertNotSame($this->push->events[1]['eventKey'], $this->push->events[2]['eventKey']);
    }

    private function follow(array $payload): int
    {
        return $this->postJson('/api/mobile/follows', $payload, $this->auth)->assertCreated()->json('item.id');
    }
}
