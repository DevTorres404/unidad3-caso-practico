<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('processed_messages', function (Blueprint $table): void {
            $table->uuid('message_id')->primary();
            $table->string('event_type', 120);
            $table->timestampTz('processed_at');

            $table->index('processed_at', 'idx_processed_messages_processed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_messages');
    }
};
