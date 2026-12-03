<?php

return [
    'route_prefix' => env('PRICING_ROUTE_PREFIX', 'api/pricing'),
    'route_middleware' => ['api', 'auth:sanctum'],

    'defaults' => [
        'currency' => env('PRICING_DEFAULT_CURRENCY', 'EGP'),
        'quotation_validity_days' => 14,
        'supported_currencies' => ['EGP', 'USD', 'SAR', 'AED', 'EUR', 'GBP'],
    ],

    'validation' => [
        'max_unit_price' => 999999999.99,
        'max_quantity' => 99999.99,
        'max_deliverables_count' => 30,
        'max_deliverable_length' => 255,
        'max_percentage_adjustment' => 500.0,
        'max_fixed_adjustment' => 99999999.99,
        'max_items_per_quotation' => 100,
    ],

    'cache' => [
        'ttl_seconds' => 3600,
        'catalog_key' => 'pricing_active_catalog_v1',
        'options_key' => 'pricing_service_options_v1',
        'categories_key' => 'pricing_active_categories_v1',
    ],
];
