<?php

namespace App\Models;

use App\Enums\BookingStatus;
use App\Enums\CancellationReason;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Booking extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = [
        'id',
        'tenant_id',
        'user_id',
        'event_id',
        'status',
        'total_amount_cents',
        'currency',
        'expires_at',
        'confirmed_at',
        'cancelled_at',
        'cancellation_reason',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'status' => BookingStatus::class,
            'cancellation_reason' => CancellationReason::class,
            'total_amount_cents' => 'integer',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<BookingItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BookingItem::class);
    }

    /**
     * @return HasMany<Ticket, $this>
     */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }
}
