<?php

return [
    'enabled' => env('STOREFRONT_PERFORMANCE_LOG_ENABLED', true),
    'request_ms' => (float) env('STOREFRONT_SLOW_REQUEST_MS', 1500),
    'total_sql_ms' => (float) env('STOREFRONT_SLOW_SQL_TOTAL_MS', 500),
    'query_ms' => (float) env('STOREFRONT_SLOW_QUERY_MS', 200),
    'settings_ttl' => 60,
    'facets_ttl' => 60,
];
