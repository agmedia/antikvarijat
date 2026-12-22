<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Models\Front\Catalog\Author;
use App\Models\Front\Catalog\Publisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ContributorController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'kind' => ['required', 'string', 'in:authors,publishers'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
        ]);
        $authors = $filters['kind'] === 'authors';
        $available = MobileBook::query()->select($authors ? 'author_id' : 'publisher_id');
        $names = MobileBook::publicContributors($authors ? Author::query() : Publisher::query())
            ->whereIn('id', $available);
        if (isset($filters['q'])) {
            foreach (MobileSearch::words($filters['q']) as $word) {
                $names->whereRaw(MobileSearch::match('title', $word), ['%' . Helper::escapeLike($word) . '%']);
            }
        }

        $page = $names->orderBy('title')->orderBy('id')
            ->simplePaginate(30, ['id', 'title'], 'page', (int) ($filters['page'] ?? 1));

        return response()->json([
            'items' => $page->getCollection()->map(fn ($item) => [
                'id' => (int) $item->id,
                'title' => trim($item->title),
            ]),
            'hasMore' => $page->hasMorePages(),
        ]);
    }
}
