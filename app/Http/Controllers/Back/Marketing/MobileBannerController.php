<?php

namespace App\Http\Controllers\Back\Marketing;

use App\Http\Controllers\Api\Mobile\MobileBook;
use App\Http\Controllers\Controller;
use App\Models\Front\Blog;
use App\Models\MobileBanner;
use App\Services\Mobile\CategoryTree;
use App\Services\Mobile\RichContent;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class MobileBannerController extends Controller
{
    public function __construct()
    {
        $this->middleware(function (Request $request, $next) {
            $user = $request->user();
            abort_unless($user && $user->isAdministrator() && optional($user->details)->status && !$request->bearerToken(), 403);

            return $next($request);
        });
    }

    public function index()
    {
        $banners = MobileBanner::query()->orderBy('sort_order')->orderBy('id')->paginate(30);

        return view('back.marketing.mobile-banners.index', compact('banners'));
    }

    public function create()
    {
        return $this->edit(new MobileBanner());
    }

    public function edit(MobileBanner $banner)
    {
        return view('back.marketing.mobile-banners.edit', ['banner' => $banner, 'categories' => CategoryTree::labels()]);
    }

    public function store(Request $request)
    {
        return $this->update($request, new MobileBanner());
    }

    public function update(Request $request, MobileBanner $banner)
    {
        $image = static function ($field, $value, $fail) {
            if (!preg_match('~^(https://|/?media/)~i', $value) || !RichContent::url($value)) {
                $fail('Upišite HTTPS adresu slike ili putanju koja počinje s media/.');
            }
        };
        $data = $request->validate([
            'title' => 'required|string|max:191',
            'title_en' => 'nullable|string|max:191',
            'subtitle' => 'nullable|string|max:255',
            'subtitle_en' => 'nullable|string|max:255',
            'image_url' => ['bail', 'required', 'string', 'max:2048', $image],
            'image_url_en' => ['bail', 'nullable', 'string', 'max:2048', $image],
            'category_path' => 'nullable|string|max:255',
            'book_id' => 'nullable|integer|min:1',
            'post_id' => 'nullable|integer|min:1',
            'active' => 'required|boolean',
            'sort_order' => 'required|integer|min:0|max:1000000',
            'starts_at' => 'nullable|date_format:Y-m-d\\TH:i',
            'ends_at' => ['nullable', 'date_format:Y-m-d\\TH:i', $request->filled('starts_at') ? 'after:starts_at' : 'nullable'],
        ], ['ends_at.after' => 'Završetak mora biti nakon početka prikazivanja.']);
        $data += ['category_path' => null, 'post_id' => null, 'book_id' => null];
        if (count(array_filter([$data['category_path'], $data['book_id'], $data['post_id']])) !== 1) {
            throw ValidationException::withMessages(['category_path' => 'Odaberite samo jednu kategoriju, knjigu ili članak.']);
        }
        if ($data['category_path'] && !isset(CategoryTree::labels()[$data['category_path']])) {
            throw ValidationException::withMessages(['category_path' => 'Odaberite postojeću kategoriju.']);
        }
        if ($data['book_id'] && !MobileBook::query()->whereKey($data['book_id'])->exists()) {
            throw ValidationException::withMessages(['book_id' => 'Knjiga nije dostupna u mobilnom katalogu.']);
        }
        if ($data['post_id'] && !Blog::query()->active()->whereKey($data['post_id'])->exists()) {
            throw ValidationException::withMessages(['post_id' => 'Navedite ID aktivnog članka s bloga.']);
        }

        $banner->fill($data)->save();

        return redirect()->route('mobile-banners.index')->with('success', 'Banner je spremljen.');
    }

    public function destroy(MobileBanner $banner)
    {
        $banner->delete();

        return redirect()->route('mobile-banners.index')->with('success', 'Banner je uklonjen.');
    }
}
