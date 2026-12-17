-- =============================================================================
-- Idempotent PostgreSQL Non-Superuser RLS Role Initialization Script
-- =============================================================================
-- Executed automatically via /docker-entrypoint-initdb.d/ on fresh containers
-- or manually via psql against any of the four service databases:
--   - events_db       -> role: events_app       (test db: events_test)
--   - availability_db -> role: availability_app (test db: availability_test)
--   - bookings_db     -> role: bookings_app     (test db: bookings_test)
--   - payments_db     -> role: payments_app     (test db: payments_test)
--
-- Requirements: REQ-TNT-06 (NOSUPERUSER, NOCREATEDB, NOCREATEROLE, NOBYPASSRLS)
-- =============================================================================

\set ON_ERROR_STOP on

\set env_app_user ''
\set env_app_password ''
\getenv env_app_user POSTGRES_APP_USER
\getenv env_app_password POSTGRES_APP_PASSWORD

SELECT
    regexp_replace(current_database(), '(_db|_test)$', '') AS svc,
    current_database() AS actual_db,
    current_user AS owner_role
\gset

SELECT
    COALESCE(NULLIF(:'env_app_user', ''), :'svc' || '_app') AS app_role,
    :'env_app_password' AS app_password,
    CASE
        WHEN :'actual_db' LIKE '%\_test' ESCAPE '\' THEN regexp_replace(:'actual_db', '_test$', '_db')
        ELSE :'actual_db'
    END AS main_db,
    CASE
        WHEN :'actual_db' LIKE '%\_test' ESCAPE '\' THEN :'actual_db'
        ELSE :'svc' || '_test'
    END AS test_db
\gset

-- 1. Create or harden the non-superuser application role (NOSUPERUSER NOBYPASSRLS)
SELECT format(
    $sql$
    DO $role_block$
    BEGIN
        IF %L = '' THEN
            RAISE EXCEPTION 'POSTGRES_APP_PASSWORD environment variable is required to initialize RLS role %%', %L;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = %L) THEN
            CREATE ROLE %I LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
        ELSE
            ALTER ROLE %I LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
        END IF;
    END
    $role_block$;
    $sql$,
    :'app_password',
    :'app_role',
    :'app_role',
    :'app_role',
    :'app_password',
    :'app_role',
    :'app_password'
) \gexec

-- 2. Ensure the companion *_test database exists for real PostgreSQL RLS test suites
SELECT format('CREATE DATABASE %I OWNER %I', :'test_db', :'owner_role')
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'test_db')
\gexec

-- 3. Grant minimal database-level CONNECT privileges on both main and test DBs
SELECT format('GRANT CONNECT ON DATABASE %I TO %I', :'main_db', :'app_role')
WHERE EXISTS (SELECT 1 FROM pg_database WHERE datname = :'main_db')
\gexec

SELECT format('GRANT CONNECT ON DATABASE %I TO %I', :'test_db', :'app_role')
WHERE EXISTS (SELECT 1 FROM pg_database WHERE datname = :'test_db')
\gexec

-- 4. Grant schema, DML, sequence, default, and SECURITY DEFINER function privileges on main DB
\connect :main_db

SELECT format('GRANT USAGE ON SCHEMA public TO %I', :'app_role') \gexec
SELECT format('REVOKE CREATE ON SCHEMA public FROM %I', :'app_role') \gexec
SELECT format('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO %I', :'app_role') \gexec
SELECT format('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO %I', :'app_role') \gexec
SELECT format(
    'ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO %I',
    :'owner_role',
    :'app_role'
) \gexec
SELECT format(
    'ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO %I',
    :'owner_role',
    :'app_role'
) \gexec

SELECT format(
    'GRANT EXECUTE ON FUNCTION %I.%I(%s) TO %I',
    n.nspname,
    p.proname,
    pg_get_function_identity_arguments(p.oid),
    :'app_role'
)
FROM pg_proc p
JOIN pg_namespace n ON n.oid = p.pronamespace
WHERE n.nspname = 'public'
  AND p.prosecdef = true
  AND (p.proname LIKE 'list_%_tenants' OR p.proname LIKE 'platform_%_metrics')
\gexec

-- 5. Grant identical minimal privileges on *_test DB
\connect :test_db

SELECT format('GRANT USAGE ON SCHEMA public TO %I', :'app_role') \gexec
SELECT format('REVOKE CREATE ON SCHEMA public FROM %I', :'app_role') \gexec
SELECT format('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO %I', :'app_role') \gexec
SELECT format('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO %I', :'app_role') \gexec
SELECT format(
    'ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO %I',
    :'owner_role',
    :'app_role'
) \gexec
SELECT format(
    'ALTER DEFAULT PRIVILEGES FOR ROLE %I IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO %I',
    :'owner_role',
    :'app_role'
) \gexec

SELECT format(
    'GRANT EXECUTE ON FUNCTION %I.%I(%s) TO %I',
    n.nspname,
    p.proname,
    pg_get_function_identity_arguments(p.oid),
    :'app_role'
)
FROM pg_proc p
JOIN pg_namespace n ON n.oid = p.pronamespace
WHERE n.nspname = 'public'
  AND p.prosecdef = true
  AND (p.proname LIKE 'list_%_tenants' OR p.proname LIKE 'platform_%_metrics')
\gexec
