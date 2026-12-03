<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('category', 32);
            $table->unsignedInteger('price_cents');
            $table->char('currency', 3)->default('USD');
            $table->unsignedInteger('rows_count');
            $table->unsignedInteger('seats_per_row');
            $table->integer('capacity')->storedAs('rows_count * seats_per_row');
            $table->timestamps();

            $table->unique(['event_id', 'name'], 'uq_sections_event_name');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE sections ADD CONSTRAINT chk_sections_positive_values CHECK (price_cents > 0 AND rows_count > 0 AND seats_per_row > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sections');
    }
};
