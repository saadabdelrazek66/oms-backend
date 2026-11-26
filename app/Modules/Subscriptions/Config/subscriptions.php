<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Route Configuration
    |--------------------------------------------------------------------------
    */
    'route_prefix' => env('SUBSCRIPTIONS_ROUTE_PREFIX', 'api/subscriptions'),
    'route_middleware' => ['api', 'auth:sanctum'],

    /*
    |--------------------------------------------------------------------------
    | Default Subscription & Reminder Settings
    |--------------------------------------------------------------------------
    */
    'defaults' => [
        'currency' => env('SUBSCRIPTIONS_DEFAULT_CURRENCY', 'USD'),
        'reminder_days_before' => [30, 14, 7, 3, 1, 0],
        'channels' => ['email', 'system', 'browser'],
        'grace_period_days' => 7,
        'expiring_soon_threshold_days' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Validation Boundaries
    |--------------------------------------------------------------------------
    */
    'validation' => [
        'max_amount' => 99999999.99,
        'max_reminder_offsets' => 12,
        'max_reminder_days_before' => 365,
        'max_external_emails' => 20,
        'max_custom_cycle_days' => 3650,
        'supported_currencies' => ['EGP', 'USD', 'SAR', 'AED', 'EUR', 'GBP'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Mail & Queue Configuration
    |--------------------------------------------------------------------------
    */
    'mail' => [
        'queue_enabled' => env('SUBSCRIPTIONS_MAIL_QUEUE', true),
        'queue_name' => env('SUBSCRIPTIONS_MAIL_QUEUE_NAME', 'default'),
        'retry_tries' => 3,
        'retry_backoff_seconds' => [60, 300, 900],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduler Configuration
    |--------------------------------------------------------------------------
    */
    'scheduler' => [
        'daily_check_time' => env('SUBSCRIPTIONS_CHECK_TIME', '08:00'),
        'timezone' => env('SUBSCRIPTIONS_TIMEZONE', 'Africa/Cairo'),
    ],
];
