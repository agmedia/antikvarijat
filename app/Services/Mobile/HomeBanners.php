<?php

namespace App\Services\Mobile;

use App\Helpers\LocaleHelper;
use App\Http\Controllers\Api\Mobile\MobileBook;
use App\Http\Controllers\Api\Mobile\MobileContent;
use App\Models\Front\Blog;
use App\Models\MobileBanner;

final class HomeBanners
{
    public static function active(): array
    {
        $at = now();
        $rows = MobileBanner::query()->where('active', true)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $at))
            ->orderBy('sort_order')->orderBy('id')->get();

        // Recheck target visibility when the home feed is requested. A book can sell
        // or a post can be unpublished between scheduling and the start date.
        $categories = $rows->pluck('category_path')->filter()->isNotEmpty() ? CategoryTree::labels() : [];
        $bookIds = $rows->pluck('book_id')->filter();
        $books = $bookIds->isEmpty() ? [] : MobileBook::reservable(MobileBook::query())->whereKey($bookIds->all())
            ->pluck('id')->flip()->all();
        $postIds = $rows->pluck('post_id')->filter();
        $posts = $postIds->isEmpty() ? [] : Blog::query()->active()->whereKey($postIds->all())
            ->where(fn ($query) => $query->whereNull('publish_date')->orWhere('publish_date', '<=', $at))
            ->pluck('id')->flip()->all();

        $result = [];
        foreach ($rows as $row) {
            $target = array_filter([
                'categoryPath' => isset($categories[$row->category_path]) ? $row->category_path : null,
                'bookId' => isset($books[$row->book_id]) ? $row->book_id : null,
                'postId' => isset($posts[$row->post_id]) ? $row->post_id : null,
            ]);
            $image = RichContent::url(LocaleHelper::localizedField($row, 'image_url'));
            $title = MobileContent::text((string) LocaleHelper::localizedField($row, 'title'));
            if (!$image || $title === '' || count($target) !== 1) {
                continue;
            }

            $result[] = [
                'id' => (int) $row->id,
                'title' => $title,
                'subtitle' => MobileContent::text((string) LocaleHelper::localizedField($row, 'subtitle')),
                'imageUrl' => $image,
            ] + $target;
        }

        return $result;
    }
}
