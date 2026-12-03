<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CompensationRecord extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'booking_id',
        'reason',
        'amount_cents',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
