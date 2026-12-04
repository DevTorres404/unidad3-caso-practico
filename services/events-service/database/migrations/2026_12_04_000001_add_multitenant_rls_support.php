<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEFAULT_TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private const TENANT_TABLES = [
        'organizers',
        'events',
        'sections',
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

        // organizers: tenant-scoped unique email + composite unique key for FKs
        $schema->table('organizers', function (Blueprint $table): void {
            $table->dropUnique('organizers_contact_email_unique');
            $table->unique(['tenant_id', 'contact_email'], 'uq_organizers_tenant_email');
            $table->unique(['tenant_id', 'id'], 'uq_organizers_tenant_id');
        });

        // events: composite unique key for FKs + tenant-leading indexes
        $schema->table('events', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'uq_events_tenant_id');
            $table->dropIndex('idx_events_status_starts_at');
            $table->dropIndex('idx_events_category_status');
            $table->index(['tenant_id', 'status', 'starts_at'], 'idx_events_tenant_status_starts_at');
            $table->index(['tenant_id', 'category', 'status'], 'idx_events_tenant_category_status');
        });

        // sections: tenant-scoped unique name per event
        $schema->table('sections', function (Blueprint $table): void {
            $table->dropUnique('uq_sections_event_name');
            $table->unique(['tenant_id', 'event_id', 'name'], 'uq_sections_tenant_event_name');
        });

        if ($isPgsql) {
            // Composite FKs enforcing cross-tenant referential integrity at SQL level
            $db->statement('ALTER TABLE events DROP CONSTRAINT IF EXISTS events_organizer_id_foreign');
            $db->statement(
                'ALTER TABLE events ADD CONSTRAINT fk_events_tenant_organizer '
                .'FOREIGN KEY (tenant_id, organizer_id) REFERENCES organizers (tenant_id, id) ON DELETE RESTRICT'
            );

            $db->statement('ALTER TABLE sections DROP CONSTRAINT IF EXISTS sections_event_id_foreign');
            $db->statement(
                'ALTER TABLE sections ADD CONSTRAINT fk_sections_tenant_event '
                .'FOREIGN KEY (tenant_id, event_id) REFERENCES events (tenant_id, id) ON DELETE CASCADE'
            );

            // Partial index for unpublished outbox messages per tenant
            $db->statement('DROP INDEX IF EXISTS idx_outbox_messages_unpublished');
            $db->statement(
                'CREATE INDEX idx_outbox_messages_tenant_unpublished '
                .'ON outbox_messages (tenant_id, created_at) WHERE published_at IS NULL'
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
                CREATE OR REPLACE FUNCTION public.list_completable_event_tenants()
                RETURNS TABLE(tenant_id uuid)
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = public, pg_temp
                AS $$
                    SELECT DISTINCT e.tenant_id
                    FROM public.events e
                    WHERE e.status = 'PUBLISHED'
                      AND e.ends_at < NOW();
                $$;
            SQL);

            $db->statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.platform_events_metrics(p_tenant_id uuid DEFAULT NULL)
                RETURNS TABLE(tenant_id uuid, status text, total bigint)
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = public, pg_temp
                AS $$
                    SELECT e.tenant_id, e.status::text, COUNT(*)::bigint
                    FROM public.events e
                    WHERE (p_tenant_id IS NULL OR e.tenant_id = p_tenant_id)
                    GROUP BY e.tenant_id, e.status;
                $$;
            SQL);

            $db->statement('REVOKE ALL ON FUNCTION public.list_pending_outbox_tenants() FROM PUBLIC');
            $db->statement('REVOKE ALL ON FUNCTION public.list_completable_event_tenants() FROM PUBLIC');
            $db->statement('REVOKE ALL ON FUNCTION public.platform_events_metrics(uuid) FROM PUBLIC');

            $db->statement(<<<'SQL'
                DO $$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'events_app') THEN
                        GRANT EXECUTE ON FUNCTION public.list_pending_outbox_tenants() TO events_app;
                        GRANT EXECUTE ON FUNCTION public.list_completable_event_tenants() TO events_app;
                        GRANT EXECUTE ON FUNCTION public.platform_events_metrics(uuid) TO events_app;
                    END IF;
                END
                $$;
            SQL);
        } else {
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
            $db->statement('DROP FUNCTION IF EXISTS public.platform_events_metrics(uuid)');
            $db->statement('DROP FUNCTION IF EXISTS public.list_completable_event_tenants()');
            $db->statement('DROP FUNCTION IF EXISTS public.list_pending_outbox_tenants()');

            foreach (array_reverse(self::TENANT_TABLES) as $tableName) {
                $db->statement("DROP POLICY IF EXISTS tenant_isolation_policy ON {$tableName}");
                $db->statement("ALTER TABLE {$tableName} NO FORCE ROW LEVEL SECURITY");
                $db->statement("ALTER TABLE {$tableName} DISABLE ROW LEVEL SECURITY");
            }

            $db->statement('DROP INDEX IF EXISTS idx_outbox_messages_tenant_unpublished');
            $db->statement('CREATE INDEX idx_outbox_messages_unpublished ON outbox_messages (created_at) WHERE published_at IS NULL');

            $db->statement('ALTER TABLE sections DROP CONSTRAINT IF EXISTS fk_sections_tenant_event');
            $db->statement(
                'ALTER TABLE sections ADD CONSTRAINT sections_event_id_foreign '
                .'FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE'
            );

            $db->statement('ALTER TABLE events DROP CONSTRAINT IF EXISTS fk_events_tenant_organizer');
            $db->statement(
                'ALTER TABLE events ADD CONSTRAINT events_organizer_id_foreign '
                .'FOREIGN KEY (organizer_id) REFERENCES organizers (id) ON DELETE RESTRICT'
            );
        } else {
            $schema->table('outbox_messages', function (Blueprint $table): void {
                $table->dropIndex('idx_outbox_messages_tenant_unpublished');
            });
        }

        $schema->table('sections', function (Blueprint $table): void {
            $table->dropUnique('uq_sections_tenant_event_name');
            $table->unique(['event_id', 'name'], 'uq_sections_event_name');
        });

        $schema->table('events', function (Blueprint $table): void {
            $table->dropIndex('idx_events_tenant_status_starts_at');
            $table->dropIndex('idx_events_tenant_category_status');
            $table->dropUnique('uq_events_tenant_id');
            $table->index(['status', 'starts_at'], 'idx_events_status_starts_at');
            $table->index(['category', 'status'], 'idx_events_category_status');
        });

        $schema->table('organizers', function (Blueprint $table): void {
            $table->dropUnique('uq_organizers_tenant_id');
            $table->dropUnique('uq_organizers_tenant_email');
            $table->unique('contact_email', 'organizers_contact_email_unique');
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
