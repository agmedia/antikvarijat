<?php

// Keep Frame credentials separate from the web checkout. This release cannot
// activate production Frame payments, even when production keys are present.
return [
    'enabled' => env('MOBILE_CORVUS_ENABLED', false),
    'test' => [
        // Set only to a guaranteed upper bound supplied by CorvusPay.
        'payment_ttl_seconds' => (int) env('MOBILE_CORVUS_TEST_PAYMENT_TTL_SECONDS', 0),
        'store_id' => env('MOBILE_CORVUS_TEST_STORE_ID'),
        'public_key' => env('MOBILE_CORVUS_TEST_PUBLIC_KEY'),
        'secret' => env('MOBILE_CORVUS_TEST_SECRET'),
        'certificate' => env('MOBILE_CORVUS_TEST_CERT'),
        'private_key' => env('MOBILE_CORVUS_TEST_KEY'),
        'password' => env('MOBILE_CORVUS_TEST_PASSWORD'),
    ],
    'production' => [
        'store_id' => env('MOBILE_CORVUS_PRODUCTION_STORE_ID'),
        'public_key' => env('MOBILE_CORVUS_PRODUCTION_PUBLIC_KEY'),
        'secret' => env('MOBILE_CORVUS_PRODUCTION_SECRET'),
        'certificate' => env('MOBILE_CORVUS_PRODUCTION_CERT'),
        'private_key' => env('MOBILE_CORVUS_PRODUCTION_KEY'),
        'password' => env('MOBILE_CORVUS_PRODUCTION_PASSWORD'),
    ],

    // The existing web channel uses the merchant selected in the admin.
    // Certificates for its status checks are never used by the app.
    'web' => [
        'test' => [
            'certificate' => env('WEB_CORVUS_TEST_CERT'),
            'private_key' => env('WEB_CORVUS_TEST_KEY'),
            'password' => env('WEB_CORVUS_TEST_PASSWORD'),
        ],
        'production' => [
            'certificate' => env('WEB_CORVUS_PRODUCTION_CERT'),
            'private_key' => env('WEB_CORVUS_PRODUCTION_KEY'),
            'password' => env('WEB_CORVUS_PRODUCTION_PASSWORD'),
        ],
    ],
];
