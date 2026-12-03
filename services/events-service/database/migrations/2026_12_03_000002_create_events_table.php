<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organizer_id')->constrained('organizers')->restrictOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('category', 32);
            $table->string('venue_name', 150);
            $table->string('venue_address', 255);
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->string('status', 32)->default('DRAFT');
            $table->timestamps();

            $table->index(['status', 'starts_at'], 'idx_events_status_starts_at');
            $table->index(['category', 'status'], 'idx_events_category_status');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE events ADD CONSTRAINT chk_events_ends_after_starts CHECK (ends_at > starts_at)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
