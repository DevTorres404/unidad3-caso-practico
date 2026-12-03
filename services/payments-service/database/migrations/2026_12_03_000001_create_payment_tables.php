<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void {
        Schema::create('payment_booking_locks', function (Blueprint $table): void { $table->uuid('booking_id')->primary(); });
        Schema::create('payment_transactions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('booking_id')->index();
            $table->uuid('user_id')->index();
            $table->unsignedInteger('amount_cents');
            $table->string('currency', 3)->default('USD');
            $table->string('payment_method', 32);
            $table->string('status', 12);
            $table->string('provider_reference')->unique();
            $table->string('failure_reason')->nullable();
            $table->string('idempotency_key', 128)->unique();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("CREATE UNIQUE INDEX uq_payment_approved_per_booking ON payment_transactions (booking_id) WHERE status = 'APPROVED'");
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE payment_transactions ADD CONSTRAINT chk_payment_amount CHECK (amount_cents > 0), ADD CONSTRAINT chk_payment_status CHECK (status IN ('PENDING','APPROVED','REJECTED')), ADD CONSTRAINT chk_payment_currency CHECK (currency = 'USD')");
        }
        Schema::create('idempotency_records', function (Blueprint $table): void {
            $table->string('idempotency_key', 128)->primary(); $table->char('request_hash', 64);
            $table->unsignedSmallInteger('response_status'); $table->jsonb('response_body'); $table->timestampTz('expires_at');
        });
        Schema::create('outbox_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary(); $table->uuid('message_id')->unique();
            $table->string('event_type', 120); $table->string('routing_key', 120); $table->uuid('correlation_id');
            $table->jsonb('payload'); $table->timestampTz('created_at'); $table->timestampTz('published_at')->nullable();
            $table->unsignedInteger('attempts')->default(0); $table->index(['published_at', 'created_at']);
        });
    }
    public function down(): void {
        foreach (['outbox_messages','idempotency_records','payment_transactions','payment_booking_locks'] as $table) Schema::dropIfExists($table);
    }
};
