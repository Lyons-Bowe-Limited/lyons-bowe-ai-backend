<?php

use App\Support\CorsOrigins;
use App\Support\StaffRealtimeOrigins;

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values(array_unique([
        ...CorsOrigins::build(env('FRONTEND_URL'), env('CORS_ALLOWED_ORIGINS')),
        ...StaffRealtimeOrigins::forEnvironment(env('APP_ENV', 'production')),
    ])),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
