<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Models\ProductReview;
use Illuminate\Database\Eloquent\Builder;

final class MobileReview
{
    public static function query(): Builder
    {
        return ProductReview::query()->approved()
            ->select(['id', 'product_id', 'reviewer_name', 'rating', 'title', 'body', 'is_verified_purchase', 'approved_at', 'created_at'])
            ->orderByDesc('approved_at')->orderByDesc('id');
    }

    public static function card(ProductReview $review): array
    {
        $title = self::publicText($review->title);

        return [
            'id' => (int) $review->id,
            'name' => self::publicText($review->reviewer_name) ?: (app()->isLocale('en') ? 'Reader' : 'Čitatelj'),
            'rating' => $review->rating,
            'title' => $title === '' ? null : $title,
            'body' => self::publicText($review->body),
            'verified' => (bool) $review->is_verified_purchase,
            'date' => optional($review->approved_at ?: $review->created_at)->format('d.m.Y.'),
        ];
    }

    private static function publicText(?string $value): string
    {
        $text = MobileContent::text((string) $value);
        // A public comment or display name can itself contain an address or plain-text link.
        $text = preg_replace('~\S+@\S+|(?:\b(?:mailto:|tel:|ftp://)|(?<!\S)//)\S+|\b(?:[\pL\d-]+\.)+[\pL]{2,}(?:[/?#]\S*)?~iu', '', $text);

        return trim(preg_replace('/\h+/u', ' ', $text));
    }
}
