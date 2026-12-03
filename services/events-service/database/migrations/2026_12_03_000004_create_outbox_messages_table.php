<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('message_id')->unique();
            $table->string('event_type', 120);
            $table->string('routing_key', 120);
            $table->uuid('correlation_id');
            $table->jsonb('payload');
            $table->timestampTz('created_at');
            $table->timestampTz('published_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX idx_outbox_messages_unpublished ON outbox_messages (created_at) WHERE published_at IS NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_messages');
    }
};
