<?php
return [
    'bookings_url' => rtrim((string) env('BOOKINGS_SERVICE_URL', 'http://bookings-service:8000'), '/'),
    'internal_token' => (string) env('INTERNAL_SERVICE_TOKEN', ''),
    'approval_rate' => (float) env('PAYMENT_SIMULATION_APPROVAL_RATE', 0.85),
    'latency_ms' => (int) env('PAYMENT_SIMULATION_LATENCY_MS', 0),
];
