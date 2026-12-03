<?php

namespace App\Enums;

enum EventStatus: string
{
    case DRAFT = 'DRAFT';
    case PUBLISHED = 'PUBLISHED';
    case CANCELLED = 'CANCELLED';
    case COMPLETED = 'COMPLETED';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return true;
        }

        return match ($this) {
            self::DRAFT => in_array($next, [self::PUBLISHED, self::CANCELLED], true),
            self::PUBLISHED => in_array($next, [self::CANCELLED, self::COMPLETED], true),
            self::CANCELLED, self::COMPLETED => false,
        };
    }
}
