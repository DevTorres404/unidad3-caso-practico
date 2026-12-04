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

        // Hardened read-only SECURITY DEFINER functions for cross-tenant buyer history and tenant resolution.
        $db->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.marketplace_user_bookings(p_user_id uuid)
            RETURNS TABLE(
                id uuid,
                tenant_id uuid,
                user_id uuid,
                event_id uuid,
                status text,
                total_amount_cents integer,
                currency text,
                expires_at timestamptz,
                confirmed_at timestamptz,
                cancelled_at timestamptz,
                cancellation_reason text,
                items_json jsonb,
                created_at timestamptz,
                updated_at timestamptz
            )
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT
                    b.id,
                    b.tenant_id,
                    b.user_id,
                    b.event_id,
                    b.status::text,
                    b.total_amount_cents::integer,
                    b.currency::text,
                    b.expires_at,
                    b.confirmed_at,
                    b.cancelled_at,
                    b.cancellation_reason::text,
                    COALESCE(
                        (
                            SELECT jsonb_agg(
                                jsonb_build_object(
                                    'id', bi.id,
                                    'seat_id', bi.seat_id,
                                    'section_id', bi.section_id,
                                    'section_name', bi.section_name,
                                    'row_label', bi.row_label,
                                    'seat_number', bi.seat_number,
                                    'unit_price_cents', bi.unit_price_cents,
                                    'is_active', bi.is_active
                                )
                                ORDER BY bi.row_label ASC, bi.seat_number ASC
                            )
                            FROM public.booking_items bi
                            WHERE bi.tenant_id = b.tenant_id
                              AND bi.booking_id = b.id
                        ),
                        '[]'::jsonb
                    ) AS items_json,
                    b.created_at,
                    b.updated_at
                FROM public.bookings b
                WHERE b.user_id = p_user_id
                ORDER BY b.created_at DESC, b.id DESC;
            $$;
        SQL);

        $db->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.marketplace_booking_owner_tenant(p_booking_id uuid)
            RETURNS TABLE(
                booking_id uuid,
                tenant_id uuid,
                user_id uuid,
                status text
            )
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT b.id AS booking_id, b.tenant_id, b.user_id, b.status::text
                FROM public.bookings b
                WHERE b.id = p_booking_id
                LIMIT 1;
            $$;
        SQL);

        $db->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.marketplace_ticket_owner_tenant(p_ticket_code text)
            RETURNS TABLE(
                ticket_id uuid,
                ticket_code text,
                booking_id uuid,
                tenant_id uuid,
                user_id uuid,
                status text
            )
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT
                    t.id AS ticket_id,
                    t.ticket_code::text,
                    t.booking_id,
                    t.tenant_id,
                    t.user_id,
                    t.status::text
                FROM public.tickets t
                WHERE t.ticket_code = p_ticket_code
                LIMIT 1;
            $$;
        SQL);

        $db->statement('REVOKE ALL ON FUNCTION public.marketplace_user_bookings(uuid) FROM PUBLIC');
        $db->statement('REVOKE ALL ON FUNCTION public.marketplace_booking_owner_tenant(uuid) FROM PUBLIC');
        $db->statement('REVOKE ALL ON FUNCTION public.marketplace_ticket_owner_tenant(text) FROM PUBLIC');

        $db->statement(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'bookings_app') THEN
                    GRANT EXECUTE ON FUNCTION public.marketplace_user_bookings(uuid) TO bookings_app;
                    GRANT EXECUTE ON FUNCTION public.marketplace_booking_owner_tenant(uuid) TO bookings_app;
                    GRANT EXECUTE ON FUNCTION public.marketplace_ticket_owner_tenant(text) TO bookings_app;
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

        $db->statement('DROP FUNCTION IF EXISTS public.marketplace_ticket_owner_tenant(text)');
        $db->statement('DROP FUNCTION IF EXISTS public.marketplace_booking_owner_tenant(uuid)');
        $db->statement('DROP FUNCTION IF EXISTS public.marketplace_user_bookings(uuid)');
    }
};
