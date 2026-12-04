<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class OutboxMessage extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'message_id',
        'event_type',
        'routing_key',
        'correlation_id',
        'payload',
        'created_at',
        'published_at',
        'attempts',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'created_at' => 'datetime',
            'published_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toEnvelope(): array
    {
        return [
            'message_id' => $this->message_id,
            'tenant_id' => $this->tenant_id,
            'event_type' => $this->event_type,
            'occurred_at' => $this->created_at->utc()->toIso8601String(),
            'correlation_id' => $this->correlation_id,
            'producer' => 'payments-service',
            'payload' => $this->payload,
        ];
    }
}
