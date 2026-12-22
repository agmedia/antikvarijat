<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Front\Faq;
use App\Models\Front\Page;
use App\Services\BookPurchaseContentService;
use Illuminate\Http\JsonResponse;

final class InformationController extends Controller
{
    private const PAGE_SLUGS = [
        'o-nama' => ['o-nama'],
        'dostava' => ['dostava'],
        'uvjeti-kupnje' => ['opci-uvjeti-kupnje', 'uvjeti-kupnje'],
        'nacini-placanja' => ['nacini-placanja', 'nacin-placanja', 'placanje'],
    ];

    public function __invoke(string $slug): JsonResponse
    {
        if ($slug === 'faq') {
            $title = __('front.faq.title');
            $sections = Faq::query()->where('status', 1)->where('lang', 'hr')
                ->orderBy('id')->get(['title', 'description'])
                ->map(fn (Faq $faq) => [
                    'heading' => MobileContent::text((string) $faq->title),
                    'text' => MobileContent::text((string) $faq->description),
                ])->filter(fn ($section) => $section['text'] !== '')->values()->all();
        } elseif ($slug === 'otkup-knjiga') {
            $content = app(BookPurchaseContentService::class)->forLocale('hr');
            $title = $content['title'];
            $sections = [[
                'heading' => MobileContent::text($content['section_title']),
                'text' => MobileContent::text($content['intro_1'] . "\n\n" . $content['intro_2']),
            ]];
        } else {
            abort_unless(isset(self::PAGE_SLUGS[$slug]), 404);
            $page = Page::query()->where('group', 'page')->where('status', 1)
                ->whereIn('slug', self::PAGE_SLUGS[$slug])
                ->where(fn ($query) => $query->whereNull('publish_date')->orWhere('publish_date', '<=', now()))
                ->firstOrFail(['title', 'description']);
            $title = $page->title;
            $sections = MobileContent::sections((string) $page->description);
        }

        abort_if(empty($sections), 404);

        return response()->json(['title' => MobileContent::text($title), 'sections' => $sections]);
    }
}
