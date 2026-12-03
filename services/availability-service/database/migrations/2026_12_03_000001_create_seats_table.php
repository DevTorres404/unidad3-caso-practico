<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seats', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_id');
            $table->uuid('section_id');
            $table->string('section_name', 120);
            $table->string('section_category', 32);
            $table->unsignedInteger('price_cents');
            $table->string('row_label', 10);
            $table->unsignedInteger('seat_number');
            $table->string('status', 16)->default('AVAILABLE');
            $table->uuid('current_booking_id')->nullable();
            $table->uuid('reserved_by_user_id')->nullable();
            $table->timestampTz('reserved_until')->nullable();
            $table->boolean('event_cancelled')->default(false);
            $table->timestamps();

            $table->unique(['event_id', 'section_id', 'row_label', 'seat_number'], 'uq_seats_coordinates');
            $table->index(['event_id', 'status'], 'idx_seats_event_status');
            $table->index(['event_id', 'section_id', 'status'], 'idx_seats_event_section_status');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX idx_seats_current_booking ON seats (current_booking_id) WHERE current_booking_id IS NOT NULL');
            DB::statement("CREATE INDEX idx_seats_reserved_until ON seats (reserved_until) WHERE status = 'RESERVED'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('seats');
    }
};
