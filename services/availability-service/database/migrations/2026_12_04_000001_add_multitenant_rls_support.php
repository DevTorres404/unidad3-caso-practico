<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEFAULT_TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private const TENANT_TABLES = [
        'seats',
        'processed_messages',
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

        // seats: tenant-scoped coordinate uniqueness and lookup indexes
        $schema->table('seats', function (Blueprint $table): void {
            $table->dropUnique('uq_seats_coordinates');
            $table->dropIndex('idx_seats_event_status');
            $table->dropIndex('idx_seats_event_section_status');

            $table->unique(
                ['tenant_id', 'event_id', 'section_id', 'row_label', 'seat_number'],
                'uq_seats_tenant_coordinates'
            );
            $table->index(['tenant_id', 'event_id', 'status'], 'idx_seats_tenant_event_status');
            $table->index(['tenant_id', 'event_id', 'section_id', 'status'], 'idx_seats_tenant_event_section_status');
        });

        // processed_messages: tenant-leading processed_at index
        $schema->table('processed_messages', function (Blueprint $table): void {
            $table->dropIndex('idx_processed_messages_processed_at');
            $table->index(['tenant_id', 'processed_at'], 'idx_processed_messages_tenant_processed_at');
        });

        if ($isPgsql) {
            // seats partial indexes with tenant_id leading
            $db->statement('DROP INDEX IF EXISTS idx_seats_current_booking');
            $db->statement('DROP INDEX IF EXISTS idx_seats_reserved_until');
            $db->statement(
                'CREATE INDEX idx_seats_tenant_current_booking '
                .'ON seats (tenant_id, current_booking_id) WHERE current_booking_id IS NOT NULL'
            );
            $db->statement(
                'CREATE INDEX idx_seats_tenant_reserved_until '
                ."ON seats (tenant_id, reserved_until) WHERE status = 'RESERVED'"
            );

            // processed_messages composite PK (tenant_id, message_id)
            $db->statement('ALTER TABLE processed_messages DROP CONSTRAINT processed_messages_pkey');
            $db->statement(
                'ALTER TABLE processed_messages ADD CONSTRAINT processed_messages_pkey '
                .'PRIMARY KEY (tenant_id, message_id)'
            );

            // Enable and force PostgreSQL Row-Level Security on all tenant-scoped tables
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
                CREATE OR REPLACE FUNCTION public.list_purgeable_message_tenants(p_cutoff timestamptz)
                RETURNS TABLE(tenant_id uuid)
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = public, pg_temp
                AS $$
                    SELECT DISTINCT pm.tenant_id
                    FROM public.processed_messages pm
                    WHERE pm.processed_at < p_cutoff;
                $$;
            SQL);

            $db->statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.platform_seats_metrics(p_tenant_id uuid DEFAULT NULL)
                RETURNS TABLE(tenant_id uuid, status text, total bigint)
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = public, pg_temp
                AS $$
                    SELECT s.tenant_id, s.status::text, COUNT(*)::bigint
                    FROM public.seats s
                    WHERE (p_tenant_id IS NULL OR s.tenant_id = p_tenant_id)
                    GROUP BY s.tenant_id, s.status;
                $$;
            SQL);

            $db->statement('REVOKE ALL ON FUNCTION public.list_purgeable_message_tenants(timestamptz) FROM PUBLIC');
            $db->statement('REVOKE ALL ON FUNCTION public.platform_seats_metrics(uuid) FROM PUBLIC');

            $db->statement(<<<'SQL'
                DO $$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'availability_app') THEN
                        GRANT EXECUTE ON FUNCTION public.list_purgeable_message_tenants(timestamptz) TO availability_app;
                        GRANT EXECUTE ON FUNCTION public.platform_seats_metrics(uuid) TO availability_app;
                    END IF;
                END
                $$;
            SQL);
        } else {
            $schema->table('processed_messages', function (Blueprint $table): void {
                $table->unique(['tenant_id', 'message_id'], 'uq_processed_messages_tenant_message');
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
            $db->statement('DROP FUNCTION IF EXISTS public.platform_seats_metrics(uuid)');
            $db->statement('DROP FUNCTION IF EXISTS public.list_purgeable_message_tenants(timestamptz)');

            foreach (array_reverse(self::TENANT_TABLES) as $tableName) {
                $db->statement("DROP POLICY IF EXISTS tenant_isolation_policy ON {$tableName}");
                $db->statement("ALTER TABLE {$tableName} NO FORCE ROW LEVEL SECURITY");
                $db->statement("ALTER TABLE {$tableName} DISABLE ROW LEVEL SECURITY");
            }

            $db->statement('ALTER TABLE processed_messages DROP CONSTRAINT processed_messages_pkey');
            $db->statement('ALTER TABLE processed_messages ADD CONSTRAINT processed_messages_pkey PRIMARY KEY (message_id)');

            $db->statement('DROP INDEX IF EXISTS idx_seats_tenant_current_booking');
            $db->statement('DROP INDEX IF EXISTS idx_seats_tenant_reserved_until');
            $db->statement('CREATE INDEX idx_seats_current_booking ON seats (current_booking_id) WHERE current_booking_id IS NOT NULL');
            $db->statement("CREATE INDEX idx_seats_reserved_until ON seats (reserved_until) WHERE status = 'RESERVED'");
        } else {
            $schema->table('processed_messages', function (Blueprint $table): void {
                $table->dropUnique('uq_processed_messages_tenant_message');
            });
        }

        $schema->table('processed_messages', function (Blueprint $table): void {
            $table->dropIndex('idx_processed_messages_tenant_processed_at');
            $table->index('processed_at', 'idx_processed_messages_processed_at');
        });

        $schema->table('seats', function (Blueprint $table): void {
            $table->dropUnique('uq_seats_tenant_coordinates');
            $table->dropIndex('idx_seats_tenant_event_status');
            $table->dropIndex('idx_seats_tenant_event_section_status');

            $table->unique(['event_id', 'section_id', 'row_label', 'seat_number'], 'uq_seats_coordinates');
            $table->index(['event_id', 'status'], 'idx_seats_event_status');
            $table->index(['event_id', 'section_id', 'status'], 'idx_seats_event_section_status');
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
