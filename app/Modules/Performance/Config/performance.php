<?php

return [
    'route_prefix' => 'api/performance',
    'route_middleware' => ['api', 'auth:sanctum'],

    /*
    |--------------------------------------------------------------------------
    | Default Evaluation Windows (Minutes)
    |--------------------------------------------------------------------------
    | Used as safe fallbacks alongside configurable DB rule thresholds.
    */
    'default_grace_minutes' => 30,
    'early_threshold_minutes' => 60,
    'minor_late_max_minutes' => 240,
    'moderate_late_max_minutes' => 1440,
];
