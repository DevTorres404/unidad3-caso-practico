<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->uuid('seat_id');
            $table->uuid('section_id');
            $table->string('section_name', 120);
            $table->string('row_label', 10);
            $table->unsignedInteger('seat_number');
            $table->unsignedInteger('unit_price_cents');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX uq_booking_items_active_seat ON booking_items (seat_id) WHERE is_active = TRUE');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_items');
    }
};
