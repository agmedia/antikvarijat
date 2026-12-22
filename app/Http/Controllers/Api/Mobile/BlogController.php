<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Front\Blog;
use App\Models\Front\Catalog\Author;
use App\Services\Mobile\RichContent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Schema;

final class BlogController extends Controller
{
    public function index(): JsonResponse
    {
        $filters = request()->validate(['page' => ['nullable', 'integer', 'between:1,10000']]);
        $columns = array_values(array_intersect(['id', 'slug', 'slug_en', 'title', 'title_en', 'image',
            'short_description', 'short_description_en', 'publish_date', 'created_at'], Schema::getColumnListing('pages')));
        $page = $this->published()->reorder()
            ->orderByRaw('COALESCE(publish_date, created_at) DESC')
            ->orderByDesc('id')
            ->simplePaginate(9, $columns, 'page', (int) ($filters['page'] ?? 1));

        return response()->json([
            'posts' => $page->getCollection()->map(fn (Blog $post) => $this->summary($post)),
            'hasMore' => $page->hasMorePages(),
        ]);
    }

    private function summary(Blog $post): array
    {
        $date = Carbon::make($post->publish_date ?: $post->created_at);
        $path = (app()->isLocale('en') ? 'en/' : '').'blog/'.$post->slug;

        return [
            'id' => (int) $post->id,
            'title' => MobileContent::text((string) $post->title),
            'image' => RichContent::url($post->image),
            'excerpt' => Str::limit(MobileContent::text((string) $post->short_description), 280, '…'),
            'date' => optional($date)->format('d.m.Y.'),
            'dateISO' => optional($date)->toDateString(),
            'webUrl' => $post->slug ? RichContent::url($path) : null,
        ];
    }

    public function show(int $id): JsonResponse
    {
        $post = $this->published()->findOrFail($id);
        $summary = $this->summary($post);
        $html = (string) $post->description;
        $sections = MobileContent::sections($html);
        $lead = $summary['excerpt'];
        if ($lead !== '' && !Str::startsWith($sections[0]['text'] ?? '', rtrim($lead, '…'))) {
            array_unshift($sections, ['heading' => '', 'text' => $lead]);
            $html = '<div>'.$post->short_description.'</div>'.$html;
        }

        return response()->json($summary + [
            'sections' => $sections,
            'contentLanguage' => MobileContent::language($post),
            'richContent' => RichContent::blocks($html),
            'relatedBooks' => $this->relatedBooks($post),
        ]);
    }

    private function published(): Builder
    {
        return Blog::query()->active()
            ->where(fn ($query) => $query->whereNull('publish_date')->orWhere('publish_date', '<=', now()));
    }

    private function relatedBooks(Blog $post): array
    {
        if ($post->recommendation_type === 'author' && $post->recommendation_author_id) {
            $author = MobileBook::publicContributors(Author::query())->find($post->recommendation_author_id);
            if (!$author) {
                return [];
            }
            $books = MobileBook::query()->where('author_id', $author->id)->latest()->orderByDesc('id')->limit(20)->get();
        } elseif ($post->recommendation_type === 'products') {
            $ids = collect($post->recommendation_product_ids)->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)->unique()->take(20)->values();
            $books = MobileBook::query()->whereKey($ids)->get()->sortBy(fn ($book) => $ids->search($book->id))->values();
        } else {
            return [];
        }
        MobileBook::checkCurrency();

        return $books->map([MobileBook::class, 'card'])->all();
    }
}
