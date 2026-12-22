<?php

namespace App\Http\Controllers\Api\Mobile;

final class MobileSearch
{
    private const FOLD = ['č' => 'c', 'ć' => 'c', 'š' => 's', 'ž' => 'z', 'đ' => 'dj'];

    public static function words(string $text): array
    {
        $text = strtr(mb_strtolower(trim($text)), self::FOLD);
        $words = preg_split('/[\s,.;:\p{Pd}]+/u', $text, 8, PREG_SPLIT_NO_EMPTY);

        return array_unique($words ?: [$text]);
    }

    public static function match(string $column, string $word): string
    {
        // Only fold letters needed by this word. The input itself is always bound.
        foreach (self::FOLD as $letter => $replacement) {
            if (strpos($word, $replacement) !== false) {
                $upper = mb_strtoupper($letter);
                $column = "REPLACE(REPLACE($column, '$letter', '$replacement'), '$upper', '$replacement')";
            }
        }

        return "$column LIKE ? ESCAPE '!'";
    }
}
