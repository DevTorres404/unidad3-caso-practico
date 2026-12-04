<?php

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => explode(',', env('FRONTEND_ORIGINS', 'http://localhost:4200,http://127.0.0.1:4200')),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'Accept', 'Authorization', 'Idempotency-Key', 'X-Correlation-Id', 'X-Tenant-Slug'],
    'exposed_headers' => ['X-Correlation-Id', 'Retry-After'],
    'max_age' => 600,
    'supports_credentials' => false,
];
