<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileInformationTest extends MobileTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'information_test',
            'database.connections.information_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'price_lists.enabled' => false,
        ]);
        Schema::create('pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug');
            $table->string('title');
            $table->string('group')->default('page');
            $table->text('description');
            $table->boolean('status')->default(true);
            $table->timestamp('publish_date')->nullable();
        });
        Schema::create('faq', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description');
            $table->string('lang')->default('hr');
            $table->boolean('status')->default(true);
        });
    }

    public function test_pages_keep_croatian_text_and_paragraphs_without_markup_or_links(): void
    {
        DB::table('pages')->insert([
            'slug' => 'o-nama', 'title' => 'O nama',
            'description' => '<style>p{color:red}</style><p>Čitajte&nbsp;s nama.</p>'
                . '<h2>O <em>knjigama</em></h2><p>Naslovi &amp; autori.</p>'
                . '<p><a href="https://example.test/">Izbor</a><br>Stari naslovi</p>'
                . '<script>privatno()</script><!-- nevidljivo -->'
                . '&lt;style&gt;skriveno&lt;/style&gt;',
        ]);

        $this->getJson('/api/mobile/information/o-nama')->assertOk()->assertJson([
            'title' => 'O nama',
            'sections' => [
                ['heading' => '', 'text' => 'Čitajte s nama.'],
                ['heading' => 'O knjigama', 'text' => "Naslovi & autori.\n\nIzbor\nStari naslovi"],
            ],
        ]);
    }

    public function test_terms_use_the_general_terms_page_from_the_sign_up_form(): void
    {
        DB::table('pages')->insert([
            'slug' => 'opci-uvjeti-kupnje',
            'title' => 'Opći uvjeti kupnje',
            'description' => '<p>Uvjeti</p>',
        ]);
        $this->getJson('/api/mobile/information/uvjeti-kupnje')->assertOk()
            ->assertJsonPath('title', 'Opći uvjeti kupnje')
            ->assertJsonPath('sections.0.text', 'Uvjeti');
    }

    public function test_only_public_whitelisted_pages_can_be_read(): void
    {
        foreach ([
            'homepage' => [],
            'dostava' => ['status' => false],
            'uvjeti-kupnje' => ['group' => 'blog'],
            'nacini-placanja' => ['publish_date' => now()->addDay()],
            'o-nama' => ['description' => '<img src="logo.png">'],
        ] as $slug => $data) {
            DB::table('pages')->insert($data + ['slug' => $slug, 'title' => 'Naslov', 'description' => 'Tekst']);
            $this->getJson('/api/mobile/information/' . $slug)->assertNotFound();
        }
    }

    public function test_faq_contains_only_enabled_croatian_questions_with_visible_answers(): void
    {
        foreach ([['status' => false], ['lang' => 'en'], ['description' => ''], []] as $data) {
            DB::table('faq')->insert($data + ['title' => 'Dostava?', 'description' => '<p>Odgovor</p> https://example.test/']);
        }

        $this->getJson('/api/mobile/information/faq')->assertOk()->assertJson([
            'title' => 'Česta pitanja',
            'sections' => [['heading' => 'Dostava?', 'text' => 'Odgovor']],
        ]);
    }

    public function test_book_purchase_uses_the_same_intro_as_the_croatian_shop(): void
    {
        $this->getJson('/api/mobile/information/otkup-knjiga')->assertOk()->assertJson([
            'title' => __('front.book_purchase.title'),
            'sections' => [[
                'heading' => __('front.book_purchase.section_title'),
                'text' => __('front.book_purchase.intro_1') . "\n\n" . __('front.book_purchase.intro_2'),
            ]],
        ]);
    }

    public function test_english_delivery_faq_and_book_purchase_keep_locale_and_hide_private_content(): void
    {
        $headers = ['Accept-Language' => 'en'];
        foreach (['pages', 'faq'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->text('description_en')->nullable();
                $table->string('title_en')->nullable();
            });
        }
        DB::table('pages')->insert([
            'slug' => 'dostava', 'title' => 'Dostava', 'title_en' => 'Shipping',
            'description' => '<p>Hrvatska</p><div hidden>private</div>',
            'description_en' => '<p>Croatia<br>GLS</p><span style="display: none">private</span>',
        ]);
        $path = '/api/mobile/information/';
        $this->getJson($path.'dostava', $headers)->assertHeader('Content-Language', 'en')
            ->assertJsonPath('title', 'Shipping')->assertJsonPath('contentLanguage', 'en')
            ->assertJsonPath('richContent.0.text', "Croatia\nGLS")->assertDontSee('private');
        DB::table('pages')->update(['description_en' => null]);
        $this->getJson($path.'dostava', $headers)->assertHeader('Content-Language', 'en')
            ->assertJsonPath('contentLanguage', 'hr')->assertJsonPath('sections.0.text', 'Hrvatska')->assertDontSee('private');
        DB::table('faq')->insert(['title' => 'Gdje?', 'title_en' => 'Where?', 'description' => 'Tu', 'description_en' => 'Here']);
        $this->getJson($path.'faq', $headers)->assertJsonPath('contentLanguage', 'en')
            ->assertJsonPath('sections.0.heading', 'Where?')->assertJsonPath('richContent.1.text', 'Here');
        DB::table('faq')->insert(['title' => 'When?', 'description' => 'Now', 'lang' => 'en']);
        $this->getJson($path.'faq', $headers)->assertJsonPath('sections.0.text', 'Now');
        $this->getJson($path.'otkup-knjiga', $headers)->assertOk()->assertJsonPath('contentLanguage', 'en')
            ->assertJsonPath('title', trans('front.book_purchase.title', [], 'en'));
    }
}
