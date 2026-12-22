<?php

namespace Tests\Feature;

use App\Models\MobileBanner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileBannerTest extends MobileCatalogueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        (require database_path('migrations/2026_12_22_140000_create_mobile_banners.php'))->up();
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->integer('parent_id')->default(0);
            $table->string('group')->default('Knjige');
            $table->string('title');
            $table->string('slug');
            $table->string('slug_en');
            $table->boolean('status')->default(true);
        });
        Schema::create('pages', function (Blueprint $table) {
            $table->id();
            $table->string('group')->default('blog');
            $table->boolean('status')->default(true);
            $table->dateTime('publish_date')->nullable();
            $table->timestamps();
        });
        DB::table('categories')->insert(['title' => 'Povijest', 'slug' => 'povijest', 'slug_en' => 'history']);
        DB::table('pages')->insert(['id' => 3, 'publish_date' => now()->addHour()]);
        $this->book(1);
    }

    public function test_banners_obey_schedule_target_visibility_order_and_translation(): void
    {
        $base = [
            'title' => 'Povijest', 'title_en' => 'History', 'subtitle' => 'Izbor', 'subtitle_en' => 'Our pick',
            'active' => true, 'image_url' => 'media/test.jpg', 'image_url_en' => 'https://covers.test/test.jpg',
        ];
        $category = MobileBanner::create(['sort_order' => 5, 'category_path' => 'knjige/povijest'] + $base);
        $book = MobileBanner::create(['sort_order' => 1, 'book_id' => 1, 'title_en' => null] + $base);
        $post = MobileBanner::create(['sort_order' => 2, 'post_id' => 3] + $base);
        foreach ([
            ['active' => false], ['starts_at' => now()->addDay()], ['ends_at' => now()],
            ['image_url' => 'javascript:unsafe', 'image_url_en' => null],
        ] as $invalid) {
            MobileBanner::create($invalid + ['book_id' => 1] + $base);
        }
        MobileBanner::create(['category_path' => 'knjige/private'] + $base);

        $this->getJson('/api/mobile/home')->assertOk()->assertJsonCount(2, 'banners')
            ->assertJsonPath('banners.0.id', $book->id)->assertJsonPath('banners.0.bookId', 1)
            ->assertJsonPath('banners.1.id', $category->id)->assertJsonPath('banners.1.subtitle', 'Izbor')
            ->assertJsonPath('banners.1.imageUrl', 'https://www.antikvarijat-biblos.hr/media/test.jpg');
        $this->getJson('/api/mobile/home', ['Accept-Language' => 'en'])->assertOk()->assertJsonCount(2, 'banners')
            ->assertJsonPath('banners.0.title', 'Povijest')->assertJsonPath('banners.1.title', 'History')
            ->assertJsonPath('banners.1.subtitle', 'Our pick')->assertJsonPath('banners.1.categoryPath', 'knjige/povijest')
            ->assertJsonPath('banners.1.imageUrl', 'https://covers.test/test.jpg');
        DB::table('products')->update(['quantity' => 0]);
        DB::table('pages')->update(['publish_date' => now()->subMinute()]);
        $this->getJson('/api/mobile/home')->assertOk()->assertJsonCount(2, 'banners')
            ->assertJsonPath('banners.0.id', $post->id)->assertJsonPath('banners.0.postId', 3);
    }
}
