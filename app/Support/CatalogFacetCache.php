<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

class CatalogFacetCache
{
    public function remember(string $type, array $params, callable $resolver): array
    {
        ksort($params);
        $key = 'catalog.facets.v1.'.$type.'.'.app()->getLocale().'.'.hash('sha256', config('app.url').'|'.serialize($params));

        return Cache::remember($key, (int) config('storefront_performance.facets_ttl', 60), $resolver);
    }
}
