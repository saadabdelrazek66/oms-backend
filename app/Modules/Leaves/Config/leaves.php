<?php

return [
    'route_prefix' => env('LEAVES_ROUTE_PREFIX', 'api/leaves'),
    'route_middleware' => ['api', 'auth:sanctum'],

    'defaults' => [
        'annual_days' => 21,
        'casual_days' => 7,
        'sick_days' => 15,
        'annual_min_notice_days' => 3,
        'probation_months' => 3,
    ],

    'validation' => [
        'max_days_per_request' => 180,
        'max_annual_allocation' => 365,
        'max_notice_days' => 90,
        'max_backdated_days' => 60,
        'max_attachment_kb' => 5120,
        'allowed_attachment_mimes' => ['pdf', 'jpg', 'jpeg', 'png', 'webp'],
    ],

    'weekdays' => [
        'saturday' => 'السبت',
        'sunday' => 'الأحد',
        'monday' => 'الإثنين',
        'tuesday' => 'الثلاثاء',
        'wednesday' => 'الأربعاء',
        'thursday' => 'الخميس',
        'friday' => 'الجمعة',
    ],
];
