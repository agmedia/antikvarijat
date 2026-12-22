<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Helpers\LocaleHelper;
use App\Http\Controllers\Controller;
use App\Models\Front\Catalog\Category;
use Illuminate\Http\JsonResponse;

class CategoryController extends Controller
{
    public function __invoke(): JsonResponse
    {
        // Fetch both public menus once. Only roots and their direct children are browseable.
        $byParent = Category::query()
            ->active()
            ->whereIn('group', ['Knjige', 'Zemljovidi i vedute'])
            ->where('slug', '!=', '')
            ->orderBy('group')
            ->sortByName()
            ->orderBy('id')
            ->get(['id', 'parent_id', 'group', 'title', 'slug'])
            ->filter(fn (Category $category) => trim($category->title) !== ''
                && preg_match('/^[\pL\pN_-]+$/uD', $category->slug))
            ->groupBy('parent_id');

        $categories = [];
        foreach ($byParent->get(0, []) as $parent) {
            $path = LocaleHelper::groupSlug($parent->group) . '/' . $parent->slug;
            if (isset($categories[$path]) || mb_strlen($path) > 255) {
                continue;
            }

            $categories[$path] = ['title' => trim($parent->title), 'path' => $path];
            $children = [];
            foreach ($byParent->get($parent->id, []) as $child) {
                $childPath = $path . '/' . $child->slug;
                if ($child->group !== $parent->group || isset($children[$childPath]) || mb_strlen($childPath) > 255) {
                    continue;
                }

                $children[$childPath] = ['title' => trim($child->title), 'path' => $childPath];
            }
            if ($children) {
                $categories[$path]['children'] = array_values($children);
            }
        }

        return response()->json(['categories' => array_values($categories)]);
    }
}
