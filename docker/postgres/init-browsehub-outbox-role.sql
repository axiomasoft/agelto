-- Least-privilege PostgreSQL role template for Centrifugo outbox consumer (docker/compose.desktop-control.yml).
-- Grants ONLY USAGE on schema public and SELECT, DELETE on public.bh_control_outbox
-- (no INSERT, UPDATE, TRUNCATE, no CREATE on public, no access to any other tables).
--
-- Apply to the application database after migrations have created public.bh_control_outbox:
--   1. Replace CHANGE_ME_OUTBOX_PASSWORD with a strong generated password (or set it afterwards via ALTER ROLE).
--   2. Run: psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f docker/postgres/init-browsehub-outbox-role.sql
--   3. Put postgres://bh_control_outbox_reader:<password>@postgres:5432/<db>?sslmode=disable into local/secrets/desktop_outbox_dsn.

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'bh_control_outbox_reader') THEN
        CREATE ROLE bh_control_outbox_reader
            WITH LOGIN
            PASSWORD 'CHANGE_ME_OUTBOX_PASSWORD'
            NOSUPERUSER
            NOCREATEDB
            NOCREATEROLE
            NOINHERIT
            NOREPLICATION
            NOBYPASSRLS;
    END IF;
END
$$;

REVOKE ALL ON SCHEMA public FROM bh_control_outbox_reader;
GRANT USAGE ON SCHEMA public TO bh_control_outbox_reader;

REVOKE ALL ON ALL TABLES IN SCHEMA public FROM bh_control_outbox_reader;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM bh_control_outbox_reader;
REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM bh_control_outbox_reader;

GRANT SELECT, DELETE ON TABLE public.bh_control_outbox TO bh_control_outbox_reader;
