<?php

namespace App\Http\Controllers\Api\Mobile;

final class MobileContent
{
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
        return preg_replace('~<!--.*?-->|<(script|style|iframe|template)\b[^>]*>.*?</\1>~is', '', $html);
    }

    public static function text(string $html): string
    {
        $html = preg_replace('~</(?:p|blockquote)>~i', "\n\n", self::visible($html));
        $html = preg_replace('~<br\b[^>]*>|</(?:li|div|tr|h[1-6])>~i', "\n", $html);
        $html = preg_replace('~</(?:td|th)>~i', ' ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strip_tags(self::visible($text));
        $text = preg_replace('~\b(?:https?://|www\.)[^\s<>]+~iu', '', $text);
        $text = preg_replace('/\h+/u', ' ', $text);
        $text = preg_replace('/ *\R */u', "\n", $text);

        return trim(preg_replace('/\n{3,}/', "\n\n", $text));
    }
}
