<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        // Hardened read-only SECURITY DEFINER functions for unified marketplace reads (no PII).
        $db->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.marketplace_published_events(
                p_tenant_ids uuid[] DEFAULT NULL,
                p_category text DEFAULT NULL,
                p_search text DEFAULT NULL
            )
            RETURNS TABLE(
                id uuid,
                tenant_id uuid,
                organizer_id uuid,
                organizer_name text,
                title text,
                description text,
                image_url text,
                category text,
                venue_name text,
                venue_address text,
                starts_at timestamptz,
                ends_at timestamptz,
                status text,
                total_capacity bigint,
                created_at timestamptz,
                updated_at timestamptz
            )
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT
                    e.id,
                    e.tenant_id,
                    e.organizer_id,
                    o.name::text AS organizer_name,
                    e.title::text,
                    e.description::text,
                    e.image_url::text,
                    e.category::text,
                    e.venue_name::text,
                    e.venue_address::text,
                    e.starts_at,
                    e.ends_at,
                    e.status::text,
                    COALESCE(SUM(s.rows_count * s.seats_per_row), 0)::bigint AS total_capacity,
                    e.created_at,
                    e.updated_at
                FROM public.events e
                INNER JOIN public.organizers o
                    ON o.tenant_id = e.tenant_id AND o.id = e.organizer_id
                LEFT JOIN public.sections s
                    ON s.tenant_id = e.tenant_id AND s.event_id = e.id
                WHERE e.status = 'PUBLISHED'
                  AND (p_tenant_ids IS NULL OR e.tenant_id = ANY(p_tenant_ids))
                  AND (p_category IS NULL OR LOWER(e.category) = LOWER(p_category))
                  AND (
                      p_search IS NULL
                      OR e.title ILIKE '%' || p_search || '%'
                      OR e.venue_name ILIKE '%' || p_search || '%'
                      OR o.name ILIKE '%' || p_search || '%'
                  )
                GROUP BY
                    e.id, e.tenant_id, e.organizer_id, o.name, e.title, e.description,
                    e.image_url, e.category, e.venue_name, e.venue_address,
                    e.starts_at, e.ends_at, e.status, e.created_at, e.updated_at
                ORDER BY e.starts_at ASC, e.id ASC;
            $$;
        SQL);

        $db->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.marketplace_event_sections(p_event_id uuid)
            RETURNS TABLE(
                id uuid,
                tenant_id uuid,
                event_id uuid,
                name text,
                category text,
                price_cents integer,
                currency text,
                rows_count integer,
                seats_per_row integer,
                capacity integer,
                created_at timestamptz,
                updated_at timestamptz
            )
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT
                    s.id,
                    s.tenant_id,
                    s.event_id,
                    s.name::text,
                    s.category::text,
                    s.price_cents::integer,
                    s.currency::text,
                    s.rows_count::integer,
                    s.seats_per_row::integer,
                    (s.rows_count * s.seats_per_row)::integer AS capacity,
                    s.created_at,
                    s.updated_at
                FROM public.sections s
                INNER JOIN public.events e
                    ON e.tenant_id = s.tenant_id AND e.id = s.event_id
                WHERE s.event_id = p_event_id
                  AND e.status = 'PUBLISHED'
                ORDER BY s.price_cents DESC, s.name ASC;
            $$;
        SQL);

        $db->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.marketplace_event_tenant(p_event_id uuid)
            RETURNS TABLE(
                event_id uuid,
                tenant_id uuid,
                status text
            )
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT e.id AS event_id, e.tenant_id, e.status::text
                FROM public.events e
                WHERE e.id = p_event_id
                LIMIT 1;
            $$;
        SQL);

        $db->statement('REVOKE ALL ON FUNCTION public.marketplace_published_events(uuid[], text, text) FROM PUBLIC');
        $db->statement('REVOKE ALL ON FUNCTION public.marketplace_event_sections(uuid) FROM PUBLIC');
        $db->statement('REVOKE ALL ON FUNCTION public.marketplace_event_tenant(uuid) FROM PUBLIC');

        $db->statement(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'events_app') THEN
                    GRANT EXECUTE ON FUNCTION public.marketplace_published_events(uuid[], text, text) TO events_app;
                    GRANT EXECUTE ON FUNCTION public.marketplace_event_sections(uuid) TO events_app;
                    GRANT EXECUTE ON FUNCTION public.marketplace_event_tenant(uuid) TO events_app;
                END IF;
            END
            $$;
        SQL);
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        $db->statement('DROP FUNCTION IF EXISTS public.marketplace_event_tenant(uuid)');
        $db->statement('DROP FUNCTION IF EXISTS public.marketplace_event_sections(uuid)');
        $db->statement('DROP FUNCTION IF EXISTS public.marketplace_published_events(uuid[], text, text)');
    }
};
