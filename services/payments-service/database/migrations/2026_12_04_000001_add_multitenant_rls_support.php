<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEFAULT_TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private const TENANT_TABLES = [
        'payment_booking_locks',
        'payment_transactions',
        'idempotency_records',
        'outbox_messages',
    ];

    public function up(): void
    {
        $connection = $this->getConnection();
        $schema = Schema::connection($connection);
        $db = DB::connection($connection);
        $isPgsql = $db->getDriverName() === 'pgsql';

        foreach (self::TENANT_TABLES as $tableName) {
            $this->addTenantIdColumn($schema, $db, $tableName, $isPgsql);
        }

        // payment_transactions: tenant-scoped uniqueness and lookup indexes
        $schema->table('payment_transactions', function (Blueprint $table): void {
            $table->dropUnique('payment_transactions_idempotency_key_unique');
            $table->dropUnique('payment_transactions_provider_reference_unique');
            $table->dropIndex('payment_transactions_booking_id_index');
            $table->dropIndex('payment_transactions_user_id_index');

            $table->unique(['tenant_id', 'idempotency_key'], 'uq_payment_tenant_idempotency_key');
            $table->unique(['tenant_id', 'provider_reference'], 'uq_payment_tenant_provider_ref');
            $table->index(['tenant_id', 'booking_id'], 'idx_payment_transactions_tenant_booking');
            $table->index(['tenant_id', 'user_id'], 'idx_payment_transactions_tenant_user');
        });

        // Partial unique index for approved payment per booking scoped to tenant (works on pgsql and sqlite)
        $db->statement('DROP INDEX IF EXISTS uq_payment_approved_per_booking');
        $db->statement(
            'CREATE UNIQUE INDEX uq_payment_tenant_approved_per_booking '
            ."ON payment_transactions (tenant_id, booking_id) WHERE status = 'APPROVED'"
        );

        // outbox_messages: tenant-leading unpublished index
        $schema->table('outbox_messages', function (Blueprint $table): void {
            $table->dropIndex('outbox_messages_published_at_created_at_index');
            $table->index(['tenant_id', 'published_at', 'created_at'], 'idx_payments_outbox_tenant_unpublished');
        });

        if ($isPgsql) {
            // Composite PKs for payment_booking_locks and idempotency_records
            $db->statement('ALTER TABLE payment_booking_locks DROP CONSTRAINT payment_booking_locks_pkey');
            $db->statement(
                'ALTER TABLE payment_booking_locks ADD CONSTRAINT payment_booking_locks_pkey '
                .'PRIMARY KEY (tenant_id, booking_id)'
            );

            $db->statement('ALTER TABLE idempotency_records DROP CONSTRAINT idempotency_records_pkey');
            $db->statement(
                'ALTER TABLE idempotency_records ADD CONSTRAINT idempotency_records_pkey '
                .'PRIMARY KEY (tenant_id, idempotency_key)'
            );

            // Enable and force PostgreSQL Row-Level Security on all 4 tenant-scoped tables
            foreach (self::TENANT_TABLES as $tableName) {
                $db->statement("ALTER TABLE {$tableName} ENABLE ROW LEVEL SECURITY");
                $db->statement("ALTER TABLE {$tableName} FORCE ROW LEVEL SECURITY");
                $db->statement("DROP POLICY IF EXISTS tenant_isolation_policy ON {$tableName}");
                $db->statement(
                    "CREATE POLICY tenant_isolation_policy ON {$tableName} "
                    .'AS PERMISSIVE FOR ALL TO PUBLIC '
                    ."USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid) "
                    ."WITH CHECK (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)"
                );
            }

            // Hardened read-only SECURITY DEFINER functions for schedulers and platform metrics
            $db->statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.list_pending_outbox_tenants()
                RETURNS TABLE(tenant_id uuid)
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = public, pg_temp
                AS $$
                    SELECT DISTINCT o.tenant_id
                    FROM public.outbox_messages o
                    WHERE o.published_at IS NULL;
                $$;
            SQL);

            $db->statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.platform_payments_metrics(p_tenant_id uuid DEFAULT NULL)
                RETURNS TABLE(
                    tenant_id uuid,
                    status text,
                    currency text,
                    total_count bigint,
                    approved_amount_cents bigint
                )
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = public, pg_temp
                AS $$
                    SELECT
                        p.tenant_id,
                        p.status::text,
                        p.currency::text,
                        COUNT(*)::bigint AS total_count,
                        COALESCE(SUM(CASE WHEN p.status = 'APPROVED' THEN p.amount_cents ELSE 0 END), 0)::bigint AS approved_amount_cents
                    FROM public.payment_transactions p
                    WHERE (p_tenant_id IS NULL OR p.tenant_id = p_tenant_id)
                    GROUP BY p.tenant_id, p.status, p.currency;
                $$;
            SQL);

            $db->statement('REVOKE ALL ON FUNCTION public.list_pending_outbox_tenants() FROM PUBLIC');
            $db->statement('REVOKE ALL ON FUNCTION public.platform_payments_metrics(uuid) FROM PUBLIC');

            $db->statement(<<<'SQL'
                DO $$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'payments_app') THEN
                        GRANT EXECUTE ON FUNCTION public.list_pending_outbox_tenants() TO payments_app;
                        GRANT EXECUTE ON FUNCTION public.platform_payments_metrics(uuid) TO payments_app;
                    END IF;
                END
                $$;
            SQL);
        } else {
            $schema->table('payment_booking_locks', function (Blueprint $table): void {
                $table->unique(['tenant_id', 'booking_id'], 'uq_payment_booking_locks_tenant_booking');
            });
            $schema->table('idempotency_records', function (Blueprint $table): void {
                $table->unique(['tenant_id', 'idempotency_key'], 'uq_idempotency_records_tenant_key');
            });
        }
    }

    public function down(): void
    {
        $connection = $this->getConnection();
        $schema = Schema::connection($connection);
        $db = DB::connection($connection);
        $isPgsql = $db->getDriverName() === 'pgsql';

        if ($isPgsql) {
            $db->statement('DROP FUNCTION IF EXISTS public.platform_payments_metrics(uuid)');
            $db->statement('DROP FUNCTION IF EXISTS public.list_pending_outbox_tenants()');

            foreach (array_reverse(self::TENANT_TABLES) as $tableName) {
                $db->statement("DROP POLICY IF EXISTS tenant_isolation_policy ON {$tableName}");
                $db->statement("ALTER TABLE {$tableName} NO FORCE ROW LEVEL SECURITY");
                $db->statement("ALTER TABLE {$tableName} DISABLE ROW LEVEL SECURITY");
            }

            $db->statement('ALTER TABLE idempotency_records DROP CONSTRAINT idempotency_records_pkey');
            $db->statement('ALTER TABLE idempotency_records ADD CONSTRAINT idempotency_records_pkey PRIMARY KEY (idempotency_key)');

            $db->statement('ALTER TABLE payment_booking_locks DROP CONSTRAINT payment_booking_locks_pkey');
            $db->statement('ALTER TABLE payment_booking_locks ADD CONSTRAINT payment_booking_locks_pkey PRIMARY KEY (booking_id)');
        } else {
            $schema->table('idempotency_records', function (Blueprint $table): void {
                $table->dropUnique('uq_idempotency_records_tenant_key');
            });
            $schema->table('payment_booking_locks', function (Blueprint $table): void {
                $table->dropUnique('uq_payment_booking_locks_tenant_booking');
            });
        }

        $schema->table('outbox_messages', function (Blueprint $table): void {
            $table->dropIndex('idx_payments_outbox_tenant_unpublished');
            $table->index(['published_at', 'created_at'], 'outbox_messages_published_at_created_at_index');
        });

        $db->statement('DROP INDEX IF EXISTS uq_payment_tenant_approved_per_booking');
        $db->statement(
            'CREATE UNIQUE INDEX uq_payment_approved_per_booking '
            ."ON payment_transactions (booking_id) WHERE status = 'APPROVED'"
        );

        $schema->table('payment_transactions', function (Blueprint $table): void {
            $table->dropUnique('uq_payment_tenant_idempotency_key');
            $table->dropUnique('uq_payment_tenant_provider_ref');
            $table->dropIndex('idx_payment_transactions_tenant_booking');
            $table->dropIndex('idx_payment_transactions_tenant_user');

            $table->unique('idempotency_key', 'payment_transactions_idempotency_key_unique');
            $table->unique('provider_reference', 'payment_transactions_provider_reference_unique');
            $table->index('booking_id', 'payment_transactions_booking_id_index');
            $table->index('user_id', 'payment_transactions_user_id_index');
        });

        foreach (array_reverse(self::TENANT_TABLES) as $tableName) {
            $schema->table($tableName, function (Blueprint $table): void {
                $table->dropColumn('tenant_id');
            });
        }
    }

    private function addTenantIdColumn($schema, $db, string $tableName, bool $isPgsql): void
    {
        if ($isPgsql) {
            $schema->table($tableName, function (Blueprint $table): void {
                $table->uuid('tenant_id')->nullable();
            });
            $db->table($tableName)->whereNull('tenant_id')->update(['tenant_id' => self::DEFAULT_TENANT_ID]);
            $db->statement("ALTER TABLE {$tableName} ALTER COLUMN tenant_id SET NOT NULL");
        } else {
            $schema->table($tableName, function (Blueprint $table): void {
                $table->uuid('tenant_id')->default(self::DEFAULT_TENANT_ID);
            });
        }
    }
};
