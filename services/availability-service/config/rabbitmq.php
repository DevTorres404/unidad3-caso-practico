<?php

return [
    'host' => env('RABBITMQ_HOST', 'rabbitmq'),
    'port' => (int) env('RABBITMQ_PORT', 5672),
    'user' => env('RABBITMQ_USER', 'ticketing'),
    'password' => env('RABBITMQ_PASSWORD', 'ticketing_secret'),
    'vhost' => env('RABBITMQ_VHOST', '/'),
    'exchange' => env('RABBITMQ_EXCHANGE', 'ticketing.events'),
    'queues' => [
        'events' => 'availability.events.q',
        'bookings' => 'availability.bookings.q',
    ],
];
