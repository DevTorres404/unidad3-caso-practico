<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEFAULT_TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private const TENANT_TABLES = [
        'bookings',
        'booking_items',
        'tickets',
        'idempotency_records',
        'processed_messages',
        'compensation_records',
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

        // bookings: tenant-scoped idempotency uniqueness, composite unique key for FKs, and indexes
        $schema->table('bookings', function (Blueprint $table): void {
            $table->dropUnique('bookings_idempotency_key_unique');
            $table->dropIndex('idx_bookings_user_created');
            $table->dropIndex('idx_bookings_event_status');

            $table->unique(['tenant_id', 'idempotency_key'], 'uq_bookings_tenant_idempotency_key');
            $table->unique(['tenant_id', 'id'], 'uq_bookings_tenant_id');
            $table->index(['tenant_id', 'user_id', 'created_at'], 'idx_bookings_tenant_user_created');
            $table->index(['tenant_id', 'event_id', 'status'], 'idx_bookings_tenant_event_status');
            $table->index(['tenant_id', 'created_at'], 'idx_bookings_tenant_created_at');
        });

        // booking_items: composite unique key for FKs
        $schema->table('booking_items', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'uq_booking_items_tenant_id');
        });

        // tickets: tenant-scoped uniqueness and event/status index
        $schema->table('tickets', function (Blueprint $table): void {
            $table->dropUnique('tickets_booking_item_id_unique');
            $table->dropUnique('tickets_ticket_code_unique');
            $table->dropIndex('idx_tickets_event_status');

            $table->unique(['tenant_id', 'booking_item_id'], 'uq_tickets_tenant_booking_item');
            $table->unique(['tenant_id', 'ticket_code'], 'uq_tickets_tenant_code');
            $table->index(['tenant_id', 'event_id', 'status'], 'idx_tickets_tenant_event_status');
        });

        // processed_messages: tenant-leading processed_at index
        $schema->table('processed_messages', function (Blueprint $table): void {
            $table->dropIndex('idx_processed_messages_processed_at');
            $table->index(['tenant_id', 'processed_at'], 'idx_processed_messages_tenant_processed_at');
        });

        // compensation_records: tenant-leading booking_id index
        $schema->table('compensation_records', function (Blueprint $table): void {
            $table->dropIndex('idx_compensation_booking_id');
            $table->index(['tenant_id', 'booking_id'], 'idx_compensation_tenant_booking_id');
        });

        if ($isPgsql) {
            // Partial indexes with tenant_id leading
            $db->statement('DROP INDEX IF EXISTS idx_bookings_pending_expires');
            $db->statement(
                'CREATE INDEX idx_bookings_tenant_pending_expires '
                ."ON bookings (tenant_id, expires_at) WHERE status = 'PENDING'"
            );

            $db->statement('DROP INDEX IF EXISTS uq_booking_items_active_seat');
            $db->statement(
                'CREATE UNIQUE INDEX uq_booking_items_tenant_active_seat '
                .'ON booking_items (tenant_id, seat_id) WHERE is_active = TRUE'
            );

            $db->statement('DROP INDEX IF EXISTS idx_outbox_messages_unpublished');
            $db->statement(
                'CREATE INDEX idx_outbox_messages_tenant_unpublished '
                .'ON outbox_messages (tenant_id, created_at) WHERE published_at IS NULL'
            );

            // Composite FKs enforcing cross-tenant referential integrity
            $db->statement('ALTER TABLE booking_items DROP CONSTRAINT IF EXISTS booking_items_booking_id_foreign');
            $db->statement(
                'ALTER TABLE booking_items ADD CONSTRAINT fk_booking_items_tenant_booking '
                .'FOREIGN KEY (tenant_id, booking_id) REFERENCES bookings (tenant_id, id) ON DELETE CASCADE'
            );

            $db->statement('ALTER TABLE tickets DROP CONSTRAINT IF EXISTS tickets_booking_id_foreign');
            $db->statement('ALTER TABLE tickets DROP CONSTRAINT IF EXISTS tickets_booking_item_id_foreign');
            $db->statement(
                'ALTER TABLE tickets ADD CONSTRAINT fk_tickets_tenant_booking '
                .'FOREIGN KEY (tenant_id, booking_id) REFERENCES bookings (tenant_id, id) ON DELETE CASCADE'
            );
            $db->statement(
                'ALTER TABLE tickets ADD CONSTRAINT fk_tickets_tenant_booking_item '
                .'FOREIGN KEY (tenant_id, booking_item_id) REFERENCES booking_items (tenant_id, id) ON DELETE CASCADE'
            );

            // Composite PKs for idempotency_records and processed_messages
            $db->statement('ALTER TABLE idempotency_records DROP CONSTRAINT idempotency_records_pkey');
            $db->statement(
                'ALTER TABLE idempotency_records ADD CONSTRAINT idempotency_records_pkey '
                .'PRIMARY KEY (tenant_id, idempotency_key)'
            );

            $db->statement('ALTER TABLE processed_messages DROP CONSTRAINT processed_messages_pkey');
            $db->statement(
                'ALTER TABLE processed_messages ADD CONSTRAINT processed_messages_pkey '
                .'PRIMARY KEY (tenant_id, message_id)'
            );

            // Enable and force PostgreSQL Row-Level Security on all 7 tenant-scoped tables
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
                CREATE OR REPLACE FUNCTION public.list_expirable_booking_tenants()
                RETURNS TABLE(tenant_id uuid)
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = public, pg_temp
                AS $$
                    SELECT DISTINCT b.tenant_id
                    FROM public.bookings b
                    WHERE b.status = 'PENDING'
                      AND b.expires_at <= NOW();
                $$;
            SQL);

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
                CREATE OR REPLACE FUNCTION public.platform_bookings_metrics(p_tenant_id uuid DEFAULT NULL)
                RETURNS TABLE(tenant_id uuid, status text, total bigint)
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = public, pg_temp
                AS $$
                    SELECT b.tenant_id, b.status::text, COUNT(*)::bigint
                    FROM public.bookings b
                    WHERE (p_tenant_id IS NULL OR b.tenant_id = p_tenant_id)
                    GROUP BY b.tenant_id, b.status;
                $$;
            SQL);

            $db->statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.platform_tickets_metrics(p_tenant_id uuid DEFAULT NULL)
                RETURNS TABLE(tenant_id uuid, status text, total bigint)
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = public, pg_temp
                AS $$
                    SELECT t.tenant_id, t.status::text, COUNT(*)::bigint
                    FROM public.tickets t
                    WHERE (p_tenant_id IS NULL OR t.tenant_id = p_tenant_id)
                    GROUP BY t.tenant_id, t.status;
                $$;
            SQL);

            $db->statement('REVOKE ALL ON FUNCTION public.list_expirable_booking_tenants() FROM PUBLIC');
            $db->statement('REVOKE ALL ON FUNCTION public.list_pending_outbox_tenants() FROM PUBLIC');
            $db->statement('REVOKE ALL ON FUNCTION public.list_purgeable_message_tenants(timestamptz) FROM PUBLIC');
            $db->statement('REVOKE ALL ON FUNCTION public.platform_bookings_metrics(uuid) FROM PUBLIC');
            $db->statement('REVOKE ALL ON FUNCTION public.platform_tickets_metrics(uuid) FROM PUBLIC');

            $db->statement(<<<'SQL'
                DO $$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'bookings_app') THEN
                        GRANT EXECUTE ON FUNCTION public.list_expirable_booking_tenants() TO bookings_app;
                        GRANT EXECUTE ON FUNCTION public.list_pending_outbox_tenants() TO bookings_app;
                        GRANT EXECUTE ON FUNCTION public.list_purgeable_message_tenants(timestamptz) TO bookings_app;
                        GRANT EXECUTE ON FUNCTION public.platform_bookings_metrics(uuid) TO bookings_app;
                        GRANT EXECUTE ON FUNCTION public.platform_tickets_metrics(uuid) TO bookings_app;
                    END IF;
                END
                $$;
            SQL);
        } else {
            $schema->table('idempotency_records', function (Blueprint $table): void {
                $table->unique(['tenant_id', 'idempotency_key'], 'uq_idempotency_records_tenant_key');
            });
            $schema->table('processed_messages', function (Blueprint $table): void {
                $table->unique(['tenant_id', 'message_id'], 'uq_processed_messages_tenant_message');
            });
            $schema->table('outbox_messages', function (Blueprint $table): void {
                $table->index(['tenant_id', 'published_at', 'created_at'], 'idx_outbox_messages_tenant_unpublished');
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
            $db->statement('DROP FUNCTION IF EXISTS public.platform_tickets_metrics(uuid)');
            $db->statement('DROP FUNCTION IF EXISTS public.platform_bookings_metrics(uuid)');
            $db->statement('DROP FUNCTION IF EXISTS public.list_purgeable_message_tenants(timestamptz)');
            $db->statement('DROP FUNCTION IF EXISTS public.list_pending_outbox_tenants()');
            $db->statement('DROP FUNCTION IF EXISTS public.list_expirable_booking_tenants()');

            foreach (array_reverse(self::TENANT_TABLES) as $tableName) {
                $db->statement("DROP POLICY IF EXISTS tenant_isolation_policy ON {$tableName}");
                $db->statement("ALTER TABLE {$tableName} NO FORCE ROW LEVEL SECURITY");
                $db->statement("ALTER TABLE {$tableName} DISABLE ROW LEVEL SECURITY");
            }

            $db->statement('ALTER TABLE processed_messages DROP CONSTRAINT processed_messages_pkey');
            $db->statement('ALTER TABLE processed_messages ADD CONSTRAINT processed_messages_pkey PRIMARY KEY (message_id)');

            $db->statement('ALTER TABLE idempotency_records DROP CONSTRAINT idempotency_records_pkey');
            $db->statement('ALTER TABLE idempotency_records ADD CONSTRAINT idempotency_records_pkey PRIMARY KEY (idempotency_key)');

            $db->statement('ALTER TABLE tickets DROP CONSTRAINT IF EXISTS fk_tickets_tenant_booking_item');
            $db->statement('ALTER TABLE tickets DROP CONSTRAINT IF EXISTS fk_tickets_tenant_booking');
            $db->statement(
                'ALTER TABLE tickets ADD CONSTRAINT tickets_booking_id_foreign '
                .'FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE CASCADE'
            );
            $db->statement(
                'ALTER TABLE tickets ADD CONSTRAINT tickets_booking_item_id_foreign '
                .'FOREIGN KEY (booking_item_id) REFERENCES booking_items (id) ON DELETE CASCADE'
            );

            $db->statement('ALTER TABLE booking_items DROP CONSTRAINT IF EXISTS fk_booking_items_tenant_booking');
            $db->statement(
                'ALTER TABLE booking_items ADD CONSTRAINT booking_items_booking_id_foreign '
                .'FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE CASCADE'
            );

            $db->statement('DROP INDEX IF EXISTS idx_outbox_messages_tenant_unpublished');
            $db->statement('CREATE INDEX idx_outbox_messages_unpublished ON outbox_messages (created_at) WHERE published_at IS NULL');

            $db->statement('DROP INDEX IF EXISTS uq_booking_items_tenant_active_seat');
            $db->statement('CREATE UNIQUE INDEX uq_booking_items_active_seat ON booking_items (seat_id) WHERE is_active = TRUE');

            $db->statement('DROP INDEX IF EXISTS idx_bookings_tenant_pending_expires');
            $db->statement("CREATE INDEX idx_bookings_pending_expires ON bookings (expires_at) WHERE status = 'PENDING'");
        } else {
            $schema->table('outbox_messages', function (Blueprint $table): void {
                $table->dropIndex('idx_outbox_messages_tenant_unpublished');
            });
            $schema->table('processed_messages', function (Blueprint $table): void {
                $table->dropUnique('uq_processed_messages_tenant_message');
            });
            $schema->table('idempotency_records', function (Blueprint $table): void {
                $table->dropUnique('uq_idempotency_records_tenant_key');
            });
        }

        $schema->table('compensation_records', function (Blueprint $table): void {
            $table->dropIndex('idx_compensation_tenant_booking_id');
            $table->index('booking_id', 'idx_compensation_booking_id');
        });

        $schema->table('processed_messages', function (Blueprint $table): void {
            $table->dropIndex('idx_processed_messages_tenant_processed_at');
            $table->index('processed_at', 'idx_processed_messages_processed_at');
        });

        $schema->table('tickets', function (Blueprint $table): void {
            $table->dropUnique('uq_tickets_tenant_booking_item');
            $table->dropUnique('uq_tickets_tenant_code');
            $table->dropIndex('idx_tickets_tenant_event_status');

            $table->unique('booking_item_id', 'tickets_booking_item_id_unique');
            $table->unique('ticket_code', 'tickets_ticket_code_unique');
            $table->index(['event_id', 'status'], 'idx_tickets_event_status');
        });

        $schema->table('booking_items', function (Blueprint $table): void {
            $table->dropUnique('uq_booking_items_tenant_id');
        });

        $schema->table('bookings', function (Blueprint $table): void {
            $table->dropUnique('uq_bookings_tenant_idempotency_key');
            $table->dropUnique('uq_bookings_tenant_id');
            $table->dropIndex('idx_bookings_tenant_user_created');
            $table->dropIndex('idx_bookings_tenant_event_status');
            $table->dropIndex('idx_bookings_tenant_created_at');

            $table->unique('idempotency_key', 'bookings_idempotency_key_unique');
            $table->index(['user_id', 'created_at'], 'idx_bookings_user_created');
            $table->index(['event_id', 'status'], 'idx_bookings_event_status');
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
