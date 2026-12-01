<?php

// Mirrors Nest's CORS: explicit origin list (CORS_ORIGINS, comma separated) with credentials.
$origins = array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ORIGINS', env('PUBLIC_APP_URL', ''))))));

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $origins ?: ['http://localhost:3000'],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,
];
