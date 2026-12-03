<?php
return [
    'services' => [
        'events' => env('EVENTS_SERVICE_URL', 'http://events-service:8000'),
        'availability' => env('AVAILABILITY_SERVICE_URL', 'http://availability-service:8000'),
        'bookings' => env('BOOKINGS_SERVICE_URL', 'http://bookings-service:8000'),
        'payments' => env('PAYMENTS_SERVICE_URL', 'http://payments-service:8000'),
    ],
    'token_ttl' => 3600,
    'users' => [
        ['id' => '00000000-0000-4000-8000-000000000001', 'email' => 'admin@ticketing.test', 'name' => 'Administrador', 'role' => 'ADMIN'],
        ['id' => '00000000-0000-4000-8000-000000000002', 'email' => 'user1@ticketing.test', 'name' => 'Usuario 1', 'role' => 'USER'],
        ['id' => '00000000-0000-4000-8000-000000000003', 'email' => 'user2@ticketing.test', 'name' => 'Usuario 2', 'role' => 'USER'],
        ['id' => '00000000-0000-4000-8000-000000000004', 'email' => 'user3@ticketing.test', 'name' => 'Usuario 3', 'role' => 'USER'],
        ['id' => '00000000-0000-4000-8000-000000000005', 'email' => 'user4@ticketing.test', 'name' => 'Usuario 4', 'role' => 'USER'],
    ],
];
