<?php

namespace App\Enums;

enum ReleaseReason: string
{
    case PAYMENT_REJECTED = 'PAYMENT_REJECTED';
    case BOOKING_EXPIRED = 'BOOKING_EXPIRED';
    case BOOKING_CANCELLED = 'BOOKING_CANCELLED';
    case EVENT_CANCELLED = 'EVENT_CANCELLED';
    case COMPENSATION = 'COMPENSATION';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
