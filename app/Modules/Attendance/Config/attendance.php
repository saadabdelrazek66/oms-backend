<?php

return [
    'route_prefix' => env('ATTENDANCE_ROUTE_PREFIX', 'api/attendance'),
    'route_middleware' => ['api', 'auth:sanctum'],

    'defaults' => [
        'office_name' => 'المقر الرئيسي للشركة',
        'office_radius_meters' => 150,
        'max_gps_accuracy_meters' => 250,
        'onsite_verification_mode' => 'either',
        'grace_minutes' => 15,
        'require_device_binding' => true,
        'auto_approve_first_device' => true,
        'require_webauthn_for_remote' => false,
        'heartbeat_interval_seconds' => 300,
        'idle_threshold_minutes' => 10,
        'remote_presence_checks_enabled' => true,
        'remote_presence_checks_count' => 2,
        'presence_check_timeout_minutes' => 10,
        'auto_close_incomplete_after_hours' => 14,
        'monthly_forgot_checkout_allowance' => 2,
        'checkout_reminder_enabled' => true,
        'checkout_reminder_delay_minutes' => 20,
    ],

    'validation' => [
        'max_radius_meters' => 5000,
        'min_radius_meters' => 20,
        'max_grace_minutes' => 120,
        'max_presence_checks_per_day' => 6,
        'min_presence_timeout_minutes' => 2,
        'max_presence_timeout_minutes' => 60,
        'max_forgot_checkout_allowance' => 10,
        'min_checkout_reminder_delay_minutes' => 5,
        'max_checkout_reminder_delay_minutes' => 180,
    ],
];
