<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('event_id');
            $table->string('status', 16)->default('PENDING');
            $table->unsignedInteger('total_amount_cents');
            $table->char('currency', 3)->default('USD');
            $table->timestampTz('expires_at');
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->string('cancellation_reason', 32)->nullable();
            $table->string('idempotency_key', 128)->unique();
            $table->timestamps();

            $table->index(['user_id', 'created_at'], 'idx_bookings_user_created');
            $table->index(['event_id', 'status'], 'idx_bookings_event_status');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("CREATE INDEX idx_bookings_pending_expires ON bookings (expires_at) WHERE status = 'PENDING'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
