<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Services\Mobile\RichContent;

final class MobileContent
{
    public static function language($model): string
    {
        return app()->isLocale('en') && trim((string) $model->getRawOriginal('description_en')) !== '' ? 'en' : 'hr';
    }

    public static function sections(string $html): array
    {
        $parts = preg_split('~<h[1-6]\b[^>]*>(.*?)</h[1-6]>~is', self::visible($html), -1, PREG_SPLIT_DELIM_CAPTURE);
        $sections = [['heading' => '', 'text' => self::text($parts[0])]];
        for ($i = 1; $i < count($parts); $i += 2) {
            $sections[] = ['heading' => self::text($parts[$i]), 'text' => self::text($parts[$i + 1])];
        }

        return array_values(array_filter($sections, fn ($section) => $section['text'] !== ''));
    }

    private static function visible(string $html): string
    {
        if (!preg_match('~<!--|<(?:head|script|style|iframe|template|object|svg|form|noscript|button|textarea|math|embed|input)\b|<[^>]+(?:hidden|style\s*=)~i', $html)) {
            return $html;
        }
        $doc = RichContent::visibleDocument($html);
        $body = $doc->getElementsByTagName('body')->item(0);

        return $body ? $doc->saveHTML($body) : '';
    }

    public static function text(string $html): string
    {
        $html = preg_replace('~</(?:p|blockquote)>~i', "\n\n", self::visible($html));
        $html = preg_replace('~<br\b[^>]*>|</(?:li|div|tr|figcaption|h[1-6])>~i', "\n", $html);
        $html = preg_replace('~</(?:td|th)>~i', ' ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = html_entity_decode(strip_tags(self::visible($text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strip_tags($text);
        $text = preg_replace('~\b(?:https?://|www\.)[^\s<>]+~iu', '', $text);
        $text = preg_replace('/\h+/u', ' ', $text);
        $text = preg_replace('/ *\R */u', "\n", $text);

        return trim(preg_replace('/\n{3,}/', "\n\n", $text));
    }
}
