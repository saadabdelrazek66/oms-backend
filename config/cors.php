<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie', 'storage/*', 'broadcasting/auth'],

    'allowed_methods' => ['*'],

    // 'allowed_origins' => [
    //     'http://localhost:5173',
    //     'http://127.0.0.1:5173',
    //     'http://localhost:3000',
    //     'http://127.0.0.1:3000',
    //     'http://localhost',
    //     'http://127.0.0.1',
    // ],

   'allowed_origins' => ['https://management.octomedia.digital'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
