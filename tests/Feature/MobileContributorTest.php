<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class MobileContributorTest extends MobileCatalogueTestCase
{
    public function test_browse_and_search_include_only_public_names_with_sellable_books(): void
    {
        DB::table('authors')->insert([
            ['id' => 2, 'title' => 'Đuro Šišić', 'status' => 1],
            ['id' => 3, 'title' => 'Tajni', 'status' => 0],
            ['id' => 4, 'title' => ' --- ', 'status' => 1],
            ['id' => 5, 'title' => 'Bez naslova', 'status' => 1],
            ['id' => 6, 'title' => 'Nepoznat autor', 'status' => 1],
        ]);
        DB::table('publishers')->insert([
            ['id' => 1, 'title' => '  Školska knjiga  ', 'status' => 1],
            ['id' => 2, 'title' => 'Prazno', 'status' => 1],
            ['id' => 3, 'title' => 'Skriveno', 'status' => 0],
        ]);
        $this->book(1, ['publisher_id' => 1]);
        $this->book(2, ['author_id' => 2, 'publisher_id' => 1]);
        $this->book(3, ['author_id' => 3, 'publisher_id' => 3]);
        $this->book(4, ['author_id' => 4]);
        $this->book(5, ['author_id' => 5, 'publisher_id' => 2, 'quantity' => 0]);
        $this->book(6, ['author_id' => 6, 'publisher_id' => 2, 'image' => null]);
        $this->book(7, ['author_id' => 6]);

        $authors = $this->getJson('/api/mobile/contributors?kind=authors')->assertOk()->json('items');
        $this->assertEqualsCanonicalizing([1, 2], array_column($authors, 'id'));
        $this->getJson('/api/mobile/contributors?kind=authors&q=sisic+djuro')->assertOk()
            ->assertExactJson(['items' => [['id' => 2, 'title' => 'Đuro Šišić']], 'hasMore' => false]);
        $this->getJson('/api/mobile/contributors?kind=publishers&q=skolska')->assertOk()
            ->assertExactJson(['items' => [['id' => 1, 'title' => 'Školska knjiga']], 'hasMore' => false]);
        $this->getJson('/api/mobile/contributors?kind=publishers')->assertOk()->assertJsonCount(1, 'items');
        $this->getJson('/api/mobile/contributors?kind=authors&q=%25')->assertOk()
            ->assertExactJson(['items' => [], 'hasMore' => false]);
    }

    public function test_paging_and_stable_name_ties_need_one_select_per_page(): void
    {
        foreach (range(1, 32) as $id) {
            DB::table('publishers')->insert(['id' => $id, 'title' => 'Nakladnik']);
            $this->book($id, ['publisher_id' => $id]);
        }
        DB::enableQueryLog();
        $first = $this->getJson('/api/mobile/contributors?kind=publishers')->assertOk()->assertJsonPath('hasMore', true);
        $second = $this->getJson('/api/mobile/contributors?kind=publishers&page=2')->assertOk()->assertJsonPath('hasMore', false);
        $this->assertCount(2, DB::getQueryLog());
        $this->assertSame(range(1, 30), array_column($first->json('items'), 'id'));
        $this->assertSame([31, 32], array_column($second->json('items'), 'id'));
    }

    public function test_exact_author_and_publisher_filters_intersect_with_the_other_filters(): void
    {
        DB::table('authors')->insert(['id' => 2, 'title' => 'Drugi autor']);
        DB::table('publishers')->insert([
            ['id' => 2, 'title' => 'Prvi'],
            ['id' => 3, 'title' => 'Drugi'],
        ]);
        $this->book(1, ['author_id' => 1, 'publisher_id' => 2]);
        $this->book(2, ['author_id' => 2, 'publisher_id' => 2]);
        $this->book(3, ['author_id' => 1, 'publisher_id' => 3]);
        $this->book(4, ['author_id' => 1, 'publisher_id' => 2, 'status' => false]);
        $ids = fn (string $query) => array_column($this->getJson('/api/mobile/books?' . $query)->assertOk()->json('books'), 'id');
        $this->assertSame([3, 1], $ids('authorId=1'));
        $this->assertSame([2, 1], $ids('publisherId=2'));
        $this->assertSame([1], $ids('authorId=1&publisherId=2&sort=priceAsc&q=knjiga'));
        $this->assertSame([], $ids('publisherId=9999'));
        DB::table('authors')->where('id', 1)->update(['status' => false]);
        $this->assertSame([], $ids('authorId=1'));
    }

    public function test_filters_validate_kind_ids_page_and_text_as_json(): void
    {
        $this->get('/api/mobile/contributors')->assertStatus(422)->assertJsonValidationErrors(['kind']);
        $this->get('/api/mobile/contributors?kind=invalid&page=0&q[]=x')
            ->assertStatus(422)->assertJsonValidationErrors(['kind', 'page', 'q']);
        $this->get('/api/mobile/books?authorId=-1&publisherId=0')
            ->assertStatus(422)->assertJsonValidationErrors(['authorId', 'publisherId']);
    }
}
