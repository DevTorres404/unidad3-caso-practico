<?php

namespace App\Models;

use App\Enums\SectionCategory;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Section extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'event_id',
        'name',
        'category',
        'price_cents',
        'currency',
        'rows_count',
        'seats_per_row',
    ];

    protected function casts(): array
    {
        return [
            'category' => SectionCategory::class,
            'price_cents' => 'integer',
            'rows_count' => 'integer',
            'seats_per_row' => 'integer',
            'capacity' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
