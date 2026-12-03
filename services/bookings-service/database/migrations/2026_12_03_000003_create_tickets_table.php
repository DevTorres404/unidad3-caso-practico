<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->foreignUuid('booking_item_id')->unique()->constrained('booking_items')->cascadeOnDelete();
            $table->uuid('event_id');
            $table->uuid('user_id');
            $table->uuid('seat_id');
            $table->string('section_name', 120);
            $table->string('row_label', 10);
            $table->unsignedInteger('seat_number');
            $table->string('ticket_code', 32)->unique();
            $table->text('qr_payload');
            $table->string('status', 16)->default('ISSUED');
            $table->timestampTz('issued_at');

            $table->index(['event_id', 'status'], 'idx_tickets_event_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
    }
};
