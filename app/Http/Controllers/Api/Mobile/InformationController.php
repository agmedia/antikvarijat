<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Front\Faq;
use App\Models\Front\Page;
use App\Services\BookPurchaseContentService;
use App\Services\Mobile\RichContent;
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
        $language = app()->getLocale();
        if ($slug === 'faq') {
            $title = __('front.faq.title');
            $rows = Faq::query()->where('status', 1)->whereIn('lang', array_unique(['hr', $language]))
                ->orderBy('id')->get()->groupBy('lang');
            $questions = $rows->get($language) ?: $rows->get('hr', collect());
            $sections = [];
            $html = '';
            foreach ($questions as $question) {
                $text = MobileContent::text((string) $question->description);
                if ($text === '') {
                    continue;
                }
                if ($question->lang === 'hr' && MobileContent::language($question) === 'hr') {
                    $language = 'hr';
                }
                $heading = MobileContent::text($question->title);
                $sections[] = compact('heading', 'text');
                $html .= '<h2>'.e($heading).'</h2><div>'.$question->description.'</div>';
            }
        } elseif ($slug === 'otkup-knjiga') {
            $content = app(BookPurchaseContentService::class)->forLocale($language);
            $title = $content['title'];
            $sections = [[
                'heading' => MobileContent::text($content['section_title']),
                'text' => MobileContent::text($content['intro_1'] . "\n\n" . $content['intro_2']),
            ]];
            $html = '<h2>'.$content['section_title'].'</h2><div>'.$content['intro_1'].'</div><div>'.$content['intro_2'].'</div>';
        } else {
            abort_unless(isset(self::PAGE_SLUGS[$slug]), 404);
            $page = Page::query()->where('group', 'page')->where('status', 1)
                ->whereIn('slug', self::PAGE_SLUGS[$slug])
                ->where(fn ($query) => $query->whereNull('publish_date')->orWhere('publish_date', '<=', now()))
                ->firstOrFail();
            $title = $page->title;
            $language = MobileContent::language($page);
            $html = (string) $page->description;
            $sections = MobileContent::sections($html);
        }
        abort_if(empty($sections), 404);

        return response()->json(['title' => MobileContent::text($title), 'sections' => $sections,
            'contentLanguage' => $language, 'richContent' => RichContent::blocks($html)]);
    }
}
