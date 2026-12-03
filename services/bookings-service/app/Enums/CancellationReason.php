<?php

namespace App\Enums;

enum CancellationReason: string
{
    case USER_CANCELLED = 'USER_CANCELLED';
    case PAYMENT_REJECTED = 'PAYMENT_REJECTED';
    case EVENT_CANCELLED = 'EVENT_CANCELLED';
    case SEAT_CONFIRMATION_FAILED = 'SEAT_CONFIRMATION_FAILED';
    case EXPIRED = 'EXPIRED';
}
