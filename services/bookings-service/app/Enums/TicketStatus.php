<?php

namespace App\Enums;

enum TicketStatus: string
{
    case ISSUED = 'ISSUED';
    case VOIDED = 'VOIDED';
}
