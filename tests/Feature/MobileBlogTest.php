<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileBlogTest extends MobileTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'blog_test',
            'database.connections.blog_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'settings.images_domain' => 'https://covers.test/',
            'price_lists.enabled' => false,
        ]);
        Schema::create('pages', function (Blueprint $table) {
            $table->id();
            $table->string('group')->default('blog');
            $table->string('title');
            $table->text('short_description')->nullable();
            $table->text('description')->nullable();
            $table->string('image')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamp('publish_date')->nullable();
            $table->timestamps();
        });
    }

    public function test_blog_and_details_show_only_published_articles_and_plain_text(): void
    {
        DB::table('pages')->insert([
            'id' => 1,
            'title' => 'Knjige &amp; grafike',
            'short_description' => '<em>Uvod u zbirku.</em>',
            'description' => '<h2>Početak</h2><p>O <a href="https://example.test/">knjigama</a>.</p>'
                . '<p>Drugi odlomak.</p><iframe src="https://example.test/">Video</iframe>',
            'image' => 'media/img/blog/test-article.jpg',
            'created_at' => '2024-01-02 12:00:00',
            'publish_date' => '2024-01-05 08:00:00',
        ]);
        foreach ([2 => ['status' => false], 3 => ['group' => 'page'], 4 => ['publish_date' => now()->addDay()]] as $id => $attributes) {
            DB::table('pages')->insert(['id' => $id, 'title' => 'Privatno'] + $attributes);
            $this->getJson('/api/mobile/blog/' . $id)->assertNotFound();
        }
        $this->getJson('/api/mobile/blog')->assertOk()->assertExactJson([
            'posts' => [[
                'id' => 1,
                'title' => 'Knjige & grafike',
                'image' => 'https://covers.test/media/img/blog/test-article.jpg',
                'excerpt' => 'Uvod u zbirku.',
                'date' => '05.01.2024.',
            ]],
            'hasMore' => false,
        ]);
        $this->getJson('/api/mobile/blog/1')->assertOk()->assertExactJson([
            'title' => 'Knjige & grafike',
            'sections' => [
                ['heading' => '', 'text' => 'Uvod u zbirku.'],
                ['heading' => 'Početak', 'text' => "O knjigama.\n\nDrugi odlomak."],
            ],
        ]);
    }

    public function test_blog_orders_by_publication_date_then_id_and_falls_back_to_creation_date(): void
    {
        DB::table('pages')->insert([
            ['id' => 1, 'title' => 'Novo', 'created_at' => '2023-01-01 10:00:00', 'publish_date' => '2024-06-10 10:00:00'],
            ['id' => 2, 'title' => 'Isti datum', 'created_at' => '2024-05-01 10:00:00', 'publish_date' => null],
            ['id' => 3, 'title' => 'Isti datum', 'created_at' => '2024-01-01 10:00:00', 'publish_date' => '2024-05-01 10:00:00'],
            ['id' => 4, 'title' => 'Arhiva', 'created_at' => '2024-07-01 10:00:00', 'publish_date' => '2024-02-01 10:00:00'],
        ]);

        $posts = $this->getJson('/api/mobile/blog')->assertOk()->json('posts');
        $this->assertSame([1, 3, 2, 4], array_column($posts, 'id'));
        $this->assertSame(['10.06.2024.', '01.05.2024.', '01.05.2024.', '01.02.2024.'], array_column($posts, 'date'));
    }

    public function test_blog_uses_nine_per_page_and_keeps_stable_order_with_ties(): void
    {
        $this->getJson('/api/mobile/blog')->assertOk()->assertExactJson(['posts' => [], 'hasMore' => false]);
        foreach (range(1, 10) as $id) {
            DB::table('pages')->insert(['id' => $id, 'title' => 'Tekst ' . $id, 'created_at' => '2024-01-02 12:00:00']);
        }
        $first = $this->getJson('/api/mobile/blog?page=1')->assertOk()->assertJsonPath('hasMore', true);
        $this->assertSame(range(10, 2), array_column($first->json('posts'), 'id'));
        $this->getJson('/api/mobile/blog?page=2')->assertOk()->assertExactJson([
            'posts' => [['id' => 1, 'title' => 'Tekst 1', 'image' => null, 'excerpt' => '', 'date' => '02.01.2024.']],
            'hasMore' => false,
        ]);
        $this->getJson('/api/mobile/blog?page=-1')->assertStatus(422);
        config(['app.debug' => true]);
        $this->get('/api/mobile/blog/999')->assertNotFound()
            ->assertExactJson(['message' => 'Traženi sadržaj nije pronađen.']);
    }

    public function test_article_lead_is_not_duplicated_when_it_already_starts_the_body(): void
    {
        DB::table('pages')->insert([
            'id' => 1, 'title' => 'Primjer', 'short_description' => 'Uvod.', 'description' => '<p>Uvod.</p><p>Tekst.</p>',
        ]);
        $this->getJson('/api/mobile/blog/1')->assertOk()->assertExactJson([
            'title' => 'Primjer',
            'sections' => [['heading' => '', 'text' => "Uvod.\n\nTekst."]],
        ]);
    }
}
