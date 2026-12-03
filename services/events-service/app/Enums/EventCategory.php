<?php

namespace App\Enums;

enum EventCategory: string
{
    case CONCERT = 'CONCERT';
    case SPORTS = 'SPORTS';
    case SHOW = 'SHOW';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
