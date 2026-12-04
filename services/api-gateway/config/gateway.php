<?php

return [
    'services' => [
        'events' => env('EVENTS_SERVICE_URL', 'http://events-service:8000'),
        'availability' => env('AVAILABILITY_SERVICE_URL', 'http://availability-service:8000'),
        'bookings' => env('BOOKINGS_SERVICE_URL', 'http://bookings-service:8000'),
        'payments' => env('PAYMENTS_SERVICE_URL', 'http://payments-service:8000'),
    ],
    'token_ttl' => (int) env('GATEWAY_TOKEN_TTL', 3600),
    'tenant_base_domains' => array_values(array_filter(array_map(
        static fn (string $domain): string => strtolower(trim($domain)),
        explode(',', (string) env('TENANT_BASE_DOMAINS', 'localhost,ticketing.local')),
    ))),
    'reserved_subdomains' => ['www', 'api', 'admin', 'localhost', 'platform'],
    'tenants' => [
        [
            'id' => '10000000-0000-4000-8000-000000000001',
            'slug' => 'luna-live',
            'name' => 'Luna Live Entertainment',
            'status' => 'ACTIVE',
            'branding' => [
                'primary_color' => '#6366f1',
                'logo_url' => null,
                'tagline' => 'Concerts and live shows',
            ],
        ],
        [
            'id' => '20000000-0000-4000-8000-000000000002',
            'slug' => 'arena-pro',
            'name' => 'Arena Pro Deportes & Shows',
            'status' => 'ACTIVE',
            'branding' => [
                'primary_color' => '#0ea5e9',
                'logo_url' => null,
                'tagline' => 'Sports events and festivals',
            ],
        ],
    ],
    'tenant_users' => [
        'luna-live' => [
            [
                'id' => '10000000-0000-4000-8000-000000000101',
                'email' => 'admin@luna-live.test',
                'name' => 'Luna Live Admin',
                'role' => 'ADMIN',
                'password' => 'password',
            ],
            [
                'id' => '10000000-0000-4000-8000-000000000102',
                'email' => 'user1@luna-live.test',
                'name' => 'Luna Live User 1',
                'role' => 'USER',
                'password' => 'password',
            ],
            [
                'id' => '10000000-0000-4000-8000-000000000103',
                'email' => 'user2@luna-live.test',
                'name' => 'Luna Live User 2',
                'role' => 'USER',
                'password' => 'password',
            ],
        ],
        'arena-pro' => [
            [
                'id' => '20000000-0000-4000-8000-000000000201',
                'email' => 'admin@arena-pro.test',
                'name' => 'Arena Pro Admin',
                'role' => 'ADMIN',
                'password' => 'password',
            ],
            [
                'id' => '20000000-0000-4000-8000-000000000202',
                'email' => 'user1@arena-pro.test',
                'name' => 'Arena Pro User 1',
                'role' => 'USER',
                'password' => 'password',
            ],
            [
                'id' => '20000000-0000-4000-8000-000000000203',
                'email' => 'user2@arena-pro.test',
                'name' => 'Arena Pro User 2',
                'role' => 'USER',
                'password' => 'password',
            ],
        ],
    ],
    'platform_users' => [
        [
            'id' => '90000000-0000-4000-8000-000000000001',
            'email' => 'superadmin@platform.local',
            'name' => 'Platform Super Admin',
            'role' => 'SUPER_ADMIN',
            'password' => 'password',
        ],
    ],
];
