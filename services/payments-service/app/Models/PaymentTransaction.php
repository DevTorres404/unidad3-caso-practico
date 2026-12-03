<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
class PaymentTransaction extends Model {
    use HasUuids;
    protected $guarded = [];
    protected function casts(): array { return ['amount_cents' => 'integer', 'processed_at' => 'datetime']; }
}
