<?php

return [
    'enabled' => env('PRICE_LISTS_ENABLED', false),
    'cron_token' => env('PRICE_LISTS_CRON_TOKEN', ''),
    'directory' => storage_path('app/price-lists'),
    'batch_size' => 500,
    'max_seconds' => 10,
    'max_batches' => 20,
    'timezone' => 'Europe/Zagreb',
    'start_hour' => 2,
    'archive_days' => 30,
    'store_name' => 'Antikvarijat Biblos',
];
