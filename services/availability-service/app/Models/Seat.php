<?php

namespace App\Models;

use App\Enums\SeatStatus;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Seat extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'event_id',
        'section_id',
        'section_name',
        'section_category',
        'price_cents',
        'row_label',
        'seat_number',
        'status',
        'current_booking_id',
        'reserved_by_user_id',
        'reserved_until',
        'event_cancelled',
    ];

    protected function casts(): array
    {
        return [
            'status' => SeatStatus::class,
            'price_cents' => 'integer',
            'seat_number' => 'integer',
            'reserved_until' => 'datetime',
            'event_cancelled' => 'boolean',
        ];
    }
}
