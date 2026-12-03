<?php

namespace App\Enums;

enum SectionCategory: string
{
    case VIP = 'VIP';
    case GENERAL = 'GENERAL';
    case TRIBUNA = 'TRIBUNA';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
