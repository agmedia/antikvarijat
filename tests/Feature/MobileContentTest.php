<?php

namespace Tests\Feature;

use App\Services\Mobile\RichContent;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileContentTest extends MobileCatalogueTestCase
{
    public function test_paragraphs_runs_images_lists_tables_and_untrusted_input(): void
    {
        $this->book(19);
        $html = "<h3>Naslov</h3><p>Prvi\n    red <b>važan</b><br>još "
            . '<a href="/knjige/roman/19"><i>jedan</i></a></p>'
            . '<blockquote><p>Citat</p></blockquote><ol start="4"><li>Četiri</li><li>Pet</li></ol>'
            . '<figure><img onerror="bad" src="/foto 1.jpg" alt="Foto"><figcaption>Opis</figcaption></figure>'
            . '<table><tr><th>Naslov</th><th>Broj</th></tr><tr><td>Test</td><td>20</td></tr></table>'
            . '<script>bad</script><div hidden>bad</div><iframe>bad</iframe><svg>bad</svg>'
            . '<form>bad</form><i style="display:none">bad</i><img src="data:bad">'
            . '<p><a href="javascript:bad">OK</a></p><img src="http://user:bad@example.com/a">';
        $blocks = RichContent::blocks($html);
        $this->assertSame(['heading','paragraph','quote','listItem','listItem','image','table','paragraph'], array_column($blocks, 'type'));
        $this->assertSame(3, $blocks[0]['level']);
        $this->assertSame("Prvi red važan\njoš jedan", $blocks[1]['text']);
        $this->assertTrue($blocks[1]['runs'][1]['bold']);
        $this->assertTrue($blocks[1]['runs'][3]['italic']);
        $this->assertSame(19, $blocks[1]['runs'][3]['bookId']);
        $this->assertSame(5, $blocks[4]['number']);
        $this->assertSame('https://www.antikvarijat-biblos.hr/foto%201.jpg', $blocks[5]['imageUrl']);
        $this->assertSame('Opis', $blocks[5]['caption']);
        $this->assertSame(['Test', '20'], $blocks[6]['rows'][1]);
        $this->assertTrue($blocks[6]['hasHeader']);
        $this->assertStringNotContainsString('bad', json_encode($blocks));
        $this->assertArrayNotHasKey('url', $blocks[7]['runs'][0]);
    }

    public function test_post_preserves_web_selection_and_dates_in_both_languages(): void
    {
        Schema::create('pages', function (Blueprint $table) {
            $table->id();
            foreach (['title','title_en','description','description_en','slug','group','recommendation_type',
                'recommendation_product_ids','recommendation_author_id','short_description'] as $name) {
                $table->text($name)->nullable();
            }
            $table->boolean('status')->default(true);
            $table->timestamp('publish_date')->nullable();
            $table->timestamps();
        });
        DB::table('pages')->insert(['id' => 1, 'group' => 'blog', 'title' => 'Salinger', 'title_en' => 'J. D. Salinger',
            'slug' => 'jerome-david-salinger', 'description' => '<p>Tekst</p>', 'description_en' => '<p>Text</p>',
            'recommendation_type' => 'products', 'recommendation_product_ids' => '[1,3,1,2]', 'publish_date' => '2025-08-03']);
        $this->book(1);
        $this->book(2, ['quantity' => 0]);
        $this->book(3);
        $this->getJson('/api/mobile/blog', ['Accept-Language' => 'en'])->assertOk()
            ->assertJsonPath('posts.0.dateISO','2025-08-03')->assertJsonPath('posts.0.title', 'J. D. Salinger');
        $post = $this->getJson('/api/mobile/blog/1', ['Accept-Language' => 'en'])->assertOk()
            ->assertJsonPath('webUrl','https://www.antikvarijat-biblos.hr/en/blog/jerome-david-salinger')
            ->assertJsonPath('sections.0.text', 'Text')->assertJsonPath('richContent.0.text', 'Text')
            ->assertJsonPath('contentLanguage', 'en');
        $this->assertSame([1, 3], array_column($post->json('relatedBooks'), 'id'));
        DB::table('pages')->update(['recommendation_type' => 'author', 'recommendation_author_id' => 1, 'description_en' => null]);
        $post = $this->getJson('/api/mobile/blog/1', ['Accept-Language' => 'en'])->assertOk()
            ->assertJsonPath('contentLanguage', 'hr')->assertJsonPath('richContent.0.text', 'Tekst');
        $this->assertSame([3, 1], array_column($post->json('relatedBooks'), 'id'));
    }

    public function test_errors_are_localized_and_no_debug_output_escapes(): void
    {
        config(['app.debug' => true]);
        $this->getJson('/api/mobile/unknown', ['Accept-Language' => 'en'])->assertNotFound()
            ->assertHeader('Content-Language', 'en')->assertExactJson(['message' => 'The requested content was not found.']);
        $this->getJson('/api/mobile/books?page=0', ['Accept-Language' => 'en'])->assertStatus(422)
            ->assertJsonValidationErrors('page')->assertJsonPath('message', 'Please check the submitted data.');
        $this->getJson('/api/mobile/unknown', ['Accept-Language' => 'de'])->assertNotFound()
            ->assertHeader('Content-Language', 'hr')->assertExactJson(['message' => 'Traženi sadržaj nije pronađen.']);
    }
}
