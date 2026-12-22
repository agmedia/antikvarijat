<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Front\Blog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class BlogController extends Controller
{
    public function index(): JsonResponse
    {
        $filters = request()->validate(['page' => ['nullable', 'integer', 'between:1,10000']]);
        $page = $this->published()->reorder()
            ->orderByRaw('COALESCE(publish_date, created_at) DESC')
            ->orderByDesc('id')
            ->simplePaginate(
                9,
                ['id', 'title', 'image', 'short_description', 'publish_date', 'created_at'],
                'page',
                (int) ($filters['page'] ?? 1)
            );

        return response()->json([
            'posts' => $page->getCollection()->map(fn (Blog $post) => [
                'id' => (int) $post->id,
                'title' => MobileContent::text((string) $post->title),
                'image' => $post->image,
                'excerpt' => $this->lead($post),
                'date' => optional(Carbon::make($post->publish_date ?: $post->created_at))->format('d.m.Y.'),
            ]),
            'hasMore' => $page->hasMorePages(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $post = $this->published()->findOrFail($id, ['title', 'short_description', 'description']);
        $sections = MobileContent::sections((string) $post->description);
        $lead = $this->lead($post);
        if ($lead !== '' && !Str::startsWith($sections[0]['text'] ?? '', $lead)) {
            array_unshift($sections, ['heading' => '', 'text' => $lead]);
        }

        return response()->json([
            'title' => MobileContent::text((string) $post->title),
            'sections' => $sections,
        ]);
    }

    private function published(): Builder
    {
        return Blog::query()->active()
            ->where(fn ($query) => $query->whereNull('publish_date')->orWhere('publish_date', '<=', now()));
    }

    private function lead(Blog $post): string
    {
        return Str::limit(MobileContent::text((string) $post->short_description), 280, '…');
    }
}
