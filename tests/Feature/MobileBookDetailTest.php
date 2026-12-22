<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileBookDetailTest extends MobileTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'book_detail_test',
            'database.connections.book_detail_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'price_lists.enabled' => false,
            'settings.images_domain' => 'https://covers.test/',
        ]);
        Cache::forever('currency_main', (object) [
            'code' => 'EUR', 'value' => 1, 'decimal_places' => 2,
            'symbol_left' => '', 'symbol_right' => '€',
        ]);

        require_once database_path('migrations/2020_01_02_223921_create_products_table.php');
        (new \CreateProductsTable())->up();
        $migration = require database_path('migrations/2026_08_27_120000_create_translators_and_product_translator_tables.php');
        $migration->up();

        Schema::table('products', fn (Blueprint $table) => $table->string('isbn')->nullable());
        Schema::table('product_actions', fn (Blueprint $table) => $table->string('coupon')->nullable());
        foreach (['authors', 'publishers'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('title');
                $table->boolean('status')->default(true);
            });
        }
    }

    public function test_book_details_only_expose_public_information_and_published_images(): void
    {
        DB::table('authors')->insert(['id' => 1, 'title' => 'Robert']);
        DB::table('publishers')->insert(['id' => 2, 'title' => 'Matica']);
        DB::table('translators')->insert(['id' => 3, 'title' => 'Ana', 'normalized_title' => 'ana']);
        DB::table('product_translator')->insert(['product_id' => 7, 'translator_id' => 3]);
        DB::table('products')->insert([
            'id' => 7, 'author_id' => 1, 'publisher_id' => 2, 'status' => true, 'quantity' => 2,
            'name' => 'Naslov', 'slug' => 'naslov', 'url' => 'knjige/naslov', 'image' => 'cover.jpg',
            'price' => 20, 'special' => 15, 'skl' => 123456, 'year' => '2002',
            'dimensions' => '12 x 20', 'isbn' => '9781234567897',
            'description' => '<p>Prvi &amp; drugi.</p><script>hidden</script><div>Treći&nbsp;red.</div>',
        ]);
        foreach (['cover.jpg', 'end.jpg', 'first.jpg', 'hidden.jpg'] as $index => $image) {
            DB::table('product_images')->insert([
                'product_id' => 7, 'image' => $image, 'published' => $index !== 3, 'sort_order' => 4 - $index,
            ]);
        }

        $this->getJson('/api/mobile/books/7')->assertOk()->assertJsonMissing(['skl' => 123456])->assertJson([
            'book' => [
                'id' => 7, 'title' => 'Naslov', 'author' => 'Robert',
                'image' => 'https://covers.test/cover.webp',
                'price' => '15,00 €', 'priceCents' => 1500, 'oldPrice' => '20,00 €',
            ],
            'authorId' => 1,
            'publisherId' => 2,
            'description' => "Prvi & drugi.\nTreći red.",
            'content' => [
                ['type' => 'paragraph', 'text' => 'Prvi & drugi.'],
                ['type' => 'paragraph', 'text' => 'Treći red.'],
            ],
            'linkedBooks' => [],
            'moreByAuthor' => [],
            'images' => [
                'https://covers.test/cover.webp', 'https://covers.test/first.webp', 'https://covers.test/end.webp',
            ],
            'specs' => [
                ['label' => 'Nakladnik', 'value' => 'Matica'],
                ['label' => 'Prevoditelj', 'value' => 'Ana'],
                ['label' => 'Godina izdanja', 'value' => '2002'],
                ['label' => 'Dimenzije', 'value' => '12 x 20 cm'],
                ['label' => 'ISBN', 'value' => '9781234567897'],
            ],
            'quantity' => 2,
        ]);

        DB::table('authors')->where('id', 1)->update(['status' => false]);
        DB::table('publishers')->where('id', 2)->update(['title' => '---']);
        $this->getJson('/api/mobile/books/7')->assertOk()
            ->assertJsonStructure(['authorId', 'publisherId'])
            ->assertJsonPath('authorId', null)->assertJsonPath('publisherId', null);

        DB::table('products')->where('id', 7)->update(['quantity' => 0]);
        $this->getJson('/api/mobile/books/7')->assertNotFound();
        DB::table('products')->where('id', 7)->update(['quantity' => 2, 'status' => false]);
        $this->getJson('/api/mobile/books/7')->assertNotFound();
        config(['app.debug' => true]);
        $this->getJson('/api/mobile/books/8')->assertNotFound()
            ->assertExactJson(['message' => 'Traženi sadržaj nije pronađen.']);
    }

    public function test_pending_card_holds_reduce_available_quantity_without_breaking_detail_links(): void
    {
        Schema::create('orders', fn (Blueprint $table) => $table->id());
        (require database_path('migrations/2026_12_22_110000_create_checkout_reservations.php'))->up();
        $this->book(1, 'prva', ['quantity' => 3]);
        $this->book(2, 'druga');
        DB::table('checkout_reservations')->insert([
            ['order_id' => 1, 'product_id' => 1, 'quantity' => 1, 'expires_at' => now()->subHour()],
            ['order_id' => 2, 'product_id' => 1, 'quantity' => 2, 'expires_at' => now()->addMinute()],
        ]);
        $this->getJson('/api/mobile/books/1')->assertOk()->assertJsonPath('quantity', 0);
        $this->getJson('/api/mobile/availability?ids=1,2')->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.book.id', 2);

        // The expired hold still counts until reconciliation resolves its payment.
        DB::table('checkout_reservations')->where('order_id', 2)->delete();
        $this->getJson('/api/mobile/books/1')->assertOk()->assertJsonPath('quantity', 2);
        $this->getJson('/api/mobile/availability?ids=1,2')->assertOk()
            ->assertJsonCount(2, 'items')->assertJsonPath('items.0.quantity', 2);
        DB::table('checkout_reservations')->delete();
        $this->getJson('/api/mobile/books/1')->assertOk()->assertJsonPath('quantity', 3);
    }

    public function test_biblos_links_become_available_books_in_text_order_without_raw_urls(): void
    {
        $description = <<<'HTML'
<p>Komplet&nbsp;&nbsp; knjiga Mitologija+</p>
<p>https://www.antikvarijat-biblos.hr/knjige/religija/obredne-gomile-ante-skobalj</p>
<p><a href="https://antikvarijat-biblos.hr/knjige/religija/druga/?a=1&amp;b=2#opis">Druga knjiga</a></p>
<p>www.antikvarijat-biblos.hr/knjige/religija/obredne-gomile-ante-skobalj</p>
<p>Treća&nbsp; knjiga (<a href="/knjige/religija/treca">/knjige/religija/treca</a>)</p>
<a href="knjige/religija/komplet-mitologija">Komplet</a>
<p>https://www.antikvarijat-biblos.hr/knjige/religija/rasprodano</p>
<p>https://www.antikvarijat-biblos.hr/knjige/religija/neaktivno</p>
<p>https://www.antikvarijat-biblos.hr/knjige/religija/nema</p>
<a href="https://www.antikvarijat-biblos.hr.example.org/knjige/religija/strana"></a>
<p>https://example.org/knjige/religija/strana</p>
<script>https://www.antikvarijat-biblos.hr/knjige/religija/strana</script>
<div hidden><a href="/knjige/religija/strana">Skriveno</a></div>
HTML;
        $this->book(1, 'komplet-mitologija', ['description' => $description]);
        $this->book(2, 'druga');
        $this->book(3, 'treca');
        $this->book(4, 'obredne-gomile-ante-skobalj', ['special' => 8]);
        $this->book(5, 'strana');
        $this->book(6, 'rasprodano', ['quantity' => 0]);
        $this->book(7, 'neaktivno', ['status' => false]);

        $response = $this->getJson('/api/mobile/books/1')->assertOk()
            ->assertJsonPath('description', "Komplet knjiga Mitologija+\nDruga knjiga\nTreća knjiga\nKomplet")
            ->assertJsonPath('linkedBooks.0.priceCents', 800)
            ->assertJsonPath('linkedBooks.0.image', 'https://covers.test/4.webp')
            ->assertJsonPath('moreByAuthor', []);
        $this->assertSame([4, 2, 3], array_column($response->json('linkedBooks'), 'id'));
    }

    public function test_moved_books_only_match_an_unambiguous_slug_in_the_same_catalogue_group(): void
    {
        $this->book(1, 'komplet', ['description' => implode("\n", [
            'https://www.antikvarijat-biblos.hr/knjige/stara/prva',
            'https://www.antikvarijat-biblos.hr/knjige/stara/druga',
            'https://www.antikvarijat-biblos.hr/knjige/stara/treca',
            'https://www.antikvarijat-biblos.hr/knjige/stara/cetvrta',
            'https://www.antikvarijat-biblos.hr/knjige/religija/prva',
        ])]);
        $this->book(2, 'prva');
        $this->book(3, 'druga');
        $this->book(4, 'druga', ['url' => 'knjige/znanost/druga']);
        $this->book(5, 'treca', ['url' => 'zemljovidi-i-vedute/karte/treca']);
        $this->book(6, 'cetvrta', ['url' => 'knjige/stara/cetvrta', 'quantity' => 0]);
        $this->book(7, 'cetvrta');

        $response = $this->getJson('/api/mobile/books/1')->assertOk()->assertJsonPath('description', '');
        $this->assertSame([2], array_column($response->json('linkedBooks'), 'id'));
    }

    public function test_article_and_table_keep_their_structure_with_a_readable_plain_text_fallback(): void
    {
        $this->book(1, 'komplet', ['description' => '<h2>Sadržaj</h2>'
            . '<table><tr><th>Naslov</th><th>Godina</th></tr>'
            . '<tr><td><a href="/knjige/religija/prva">Prva knjiga</a></td><td>1980.</td></tr></table>']);
        $this->book(2, 'prva');

        $this->getJson('/api/mobile/books/1')->assertOk()
            ->assertJsonPath('content.0.type', 'heading')
            ->assertJsonPath('content.1.type', 'table')
            ->assertJsonPath('content.1.hasHeader', true)
            ->assertJsonPath('content.1.rows.1', ['Prva knjiga', '1980.'])
            ->assertJsonPath('description', "Sadržaj\nNaslov Godina\nPrva knjiga 1980.")
            ->assertJsonPath('linkedBooks.0.id', 2);
    }

    public function test_more_by_author_excludes_unavailable_books_and_placeholders_and_limits_to_eight(): void
    {
        DB::table('authors')->insert(['id' => 1, 'title' => 'Jagoda Truhelka']);
        foreach (range(1, 10) as $id) {
            $this->book($id, 'knjiga-' . $id, ['author_id' => 1, 'created_at' => '2025-01-01']);
        }
        $this->book(11, 'drugi-autor', ['author_id' => 2, 'created_at' => '2026-01-01']);
        $this->book(12, 'nema-na-stanju', ['author_id' => 1, 'created_at' => '2026-01-01', 'quantity' => 0]);
        DB::table('products')->where('id', 1)->update(['created_at' => '2025-06-01']);

        $response = $this->getJson('/api/mobile/books/10')->assertOk();
        $this->assertSame([1, 9, 8, 7, 6, 5, 4, 3], array_column($response->json('moreByAuthor'), 'id'));
        DB::table('authors')->where('id', 1)->update(['title' => 'Nepoznati autor']);
        $this->getJson('/api/mobile/books/10')->assertOk()->assertJsonPath('moreByAuthor', []);
    }

    public function test_english_specs_content_and_publication_fallback(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('description_en')->nullable();
            $table->string('name_en')->nullable();
        });
        $this->book(1, 'prva', ['description' => '<p>Opis</p>', 'year' => '1990', 'binding' => 'Tvrdi']);
        $headers = ['Accept-Language' => 'en'];
        $this->getJson('/api/mobile/books/1', $headers)->assertOk()->assertHeader('Content-Language', 'en')
            ->assertJsonPath('contentLanguage', 'hr')->assertJsonPath('book.title', 'Knjiga 1')
            ->assertJsonPath('specs.0.key', 'year')->assertJsonPath('specs.0.label', 'Year of publication')
            ->assertJsonPath('specs.1.key', 'binding')->assertJsonPath('specs.1.value', 'Hardcover')
            ->assertJsonPath('richContent.0.text', 'Opis');
        DB::table('products')->where('id', 1)->update(['description_en' => '<p><i>Description</i></p>']);
        $this->getJson('/api/mobile/books/1', $headers)->assertOk()->assertJsonPath('contentLanguage', 'en')
            ->assertJsonPath('description', 'Description')->assertJsonPath('richContent.0.runs.0.italic', true);
        $this->getJson('/api/mobile/books/1')->assertHeader('Content-Language', 'hr')->assertJsonPath('description', 'Opis');
    }

    private function book(int $id, string $slug, array $fields = []): void
    {
        DB::table('products')->insert($fields + [
            'id' => $id, 'status' => true, 'quantity' => 1, 'price' => 20,
            'name' => 'Knjiga ' . $id, 'slug' => $slug, 'url' => 'knjige/religija/' . $slug, 'image' => "$id.jpg",
        ]);
    }

    public function test_delivery_notice_and_reference_price_match_the_public_product_page(): void
    {
        require_once database_path('migrations/2026_08_26_090000_add_delivery_in_7_days_to_products_table.php');
        (new \AddDeliveryIn7DaysToProductsTable())->up();
        require_once database_path('migrations/2026_11_17_100000_create_price_lists.php');
        (new \CreatePriceLists())->up();
        DB::table('products')->insert([
            'id' => 8, 'status' => true, 'quantity' => 1, 'price' => 20, 'delivery_in_7_days' => true,
            'name' => 'Naslov', 'slug' => 'naslov', 'url' => 'knjige/naslov', 'image' => 'cover.jpg',
        ]);
        DB::table('product_anchor_prices')->insert([
            'product_id' => 8, 'reference_date' => '2026-11-16', 'price' => 22.50,
            'captured_at' => '2026-11-16 08:00:00', 'source' => 'baseline',
        ]);

        $delivery = ['key' => 'delivery', 'label' => 'Dostava', 'value' => 'Rok isporuke za ovaj artikl je 7 dana.'];
        $this->getJson('/api/mobile/books/8')->assertOk()->assertJsonPath('specs', [$delivery]);

        config(['price_lists.enabled' => true]);
        DB::enableQueryLog();
        $this->getJson('/api/mobile/books/8')->assertOk()
            ->assertJsonPath('book.priceCents', 2000)
            ->assertJsonPath('specs', [$delivery, ['key' => 'anchorPrice', 'label' => 'Cijena na 16.11.2026.', 'value' => '22,50 €']]);
        $this->assertCount(1, array_filter(DB::getQueryLog(), fn ($query) =>
            strpos($query['query'], 'from "product_anchor_prices"') !== false
        ));
        DB::disableQueryLog();

        DB::table('product_anchor_prices')->delete();
        $this->getJson('/api/mobile/books/8')->assertOk()->assertJsonPath('specs', [$delivery]);
    }
}
