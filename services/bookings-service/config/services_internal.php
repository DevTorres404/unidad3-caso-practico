<?php

return [
    'availability_url' => rtrim((string) env('AVAILABILITY_SERVICE_URL', 'http://availability-service:8000'), '/'),
    'events_url' => rtrim((string) env('EVENTS_SERVICE_URL', 'http://events-service:8000'), '/'),
    'internal_token' => (string) env('INTERNAL_SERVICE_TOKEN', ''),
    'booking_ttl_seconds' => (int) env('BOOKING_TTL_SECONDS', 600),
    'max_seats_per_booking' => (int) env('MAX_SEATS_PER_BOOKING', 10),
    'ticket_signing_secret' => (string) env('TICKET_SIGNING_SECRET', 'change-me-ticket-hmac-secret-2026'),
];
