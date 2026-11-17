<?php

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Services\PriceLists\PriceListService;

class PriceListController extends Controller
{
    public function index(PriceListService $service)
    {
        abort_unless(config('price_lists.enabled'), 404);
        return view('front.price-lists', [
            'publications' => $service->visiblePublications()->orderByDesc('publication_date')->get(),
        ]);
    }

    public function download(PriceListService $service, string $date)
    {
        abort_unless(config('price_lists.enabled'), 404);
        $publication = $service->visiblePublications()->where('publication_date', $date)->first();
        abort_unless($publication, 404);
        $path = $service->path($publication);
        abort_unless(is_file($path) && filesize($path) === (int) $publication->bytes_written, 404);

        // BinaryFileResponse streams the existing file; downloads never rebuild the catalogue.
        return response()->download($path, $publication->filename, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=3600',
            'ETag' => '"' . $publication->sha256 . '"',
        ]);
    }
}
