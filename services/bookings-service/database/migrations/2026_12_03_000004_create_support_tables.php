<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_records', function (Blueprint $table): void {
            $table->string('idempotency_key', 128)->primary();
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('response_status');
            $table->jsonb('response_body');
            $table->timestampTz('expires_at');
        });

        Schema::create('processed_messages', function (Blueprint $table): void {
            $table->uuid('message_id')->primary();
            $table->string('event_type', 120);
            $table->timestampTz('processed_at');
            $table->index('processed_at', 'idx_processed_messages_processed_at');
        });

        Schema::create('compensation_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('booking_id');
            $table->string('reason', 32);
            $table->unsignedInteger('amount_cents');
            $table->timestampTz('created_at');
            $table->index('booking_id', 'idx_compensation_booking_id');
        });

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
        Schema::dropIfExists('compensation_records');
        Schema::dropIfExists('processed_messages');
        Schema::dropIfExists('idempotency_records');
    }
};
