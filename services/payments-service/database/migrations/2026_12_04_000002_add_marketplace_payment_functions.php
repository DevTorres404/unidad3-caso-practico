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

        // Hardened read-only SECURITY DEFINER function for auto-resolving a payment's tenant.
        $db->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.marketplace_payment_owner_tenant(p_payment_id uuid)
            RETURNS TABLE(
                payment_id uuid,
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
                    p.id AS payment_id,
                    p.booking_id,
                    p.tenant_id,
                    p.user_id,
                    p.status::text
                FROM public.payment_transactions p
                WHERE p.id = p_payment_id
                LIMIT 1;
            $$;
        SQL);

        $db->statement('REVOKE ALL ON FUNCTION public.marketplace_payment_owner_tenant(uuid) FROM PUBLIC');

        $db->statement(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'payments_app') THEN
                    GRANT EXECUTE ON FUNCTION public.marketplace_payment_owner_tenant(uuid) TO payments_app;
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

        $db->statement('DROP FUNCTION IF EXISTS public.marketplace_payment_owner_tenant(uuid)');
    }
};
