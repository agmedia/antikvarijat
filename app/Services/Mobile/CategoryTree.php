<?php

namespace App\Services\Mobile;

use App\Helpers\LocaleHelper;
use App\Models\Front\Catalog\Category;
use Illuminate\Support\Facades\Cache;

final class CategoryTree
{
    public static function categories(): array
    {
        $key = 'mobile.categories.v2.'.app()->getLocale();

        return Cache::remember($key, 60, fn () => self::build());
    }

    /** Canonical filter paths accepted by the mobile catalogue, with human-readable labels. */
    public static function labels(): array
    {
        $labels = [
            'knjige' => 'Sve knjige',
            'zemljovidi-i-vedute' => 'Zemljovidi i vedute',
            'snizenja' => 'Sniženja',
        ];
        foreach (self::categories() as $parent) {
            $labels[$parent['path']] = $parent['title'];
            foreach ($parent['children'] ?? [] as $child) {
                $labels[$child['path']] = $parent['title'] . ' / ' . $child['title'];
            }
        }

        return $labels;
    }

    private static function build(): array
    {
        // Fetch both public menus once. Only roots and their direct children are browseable.
        $byParent = Category::query()
            ->active()
            ->whereIn('group', ['Knjige', 'Zemljovidi i vedute'])
            ->where('slug', '!=', '')
            ->orderBy('group')
            ->sortByName()
            ->orderBy('id')
            ->get()
            ->filter(fn (Category $category) => trim($category->title) !== ''
                && preg_match('/^[\pL\pN_-]+$/uD', $category->getRawOriginal('slug')))
            ->groupBy('parent_id');

        $categories = [];
        foreach ($byParent->get(0, []) as $parent) {
            $path = LocaleHelper::groupSlug($parent->group, 'hr') . '/' . $parent->getRawOriginal('slug');
            if (isset($categories[$path]) || mb_strlen($path) > 255) {
                continue;
            }

            $categories[$path] = ['title' => trim($parent->title), 'path' => $path];
            $children = [];
            foreach ($byParent->get($parent->id, []) as $child) {
                $childPath = $path . '/' . $child->getRawOriginal('slug');
                if ($child->group !== $parent->group || isset($children[$childPath]) || mb_strlen($childPath) > 255) {
                    continue;
                }

                $children[$childPath] = ['title' => trim($child->title), 'path' => $childPath];
            }
            if ($children) {
                $categories[$path]['children'] = array_values($children);
            }
        }

        return array_values($categories);
    }
}
