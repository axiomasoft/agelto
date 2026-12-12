<?php

declare(strict_types=1);

use BrowseHub\Database\BrowseHubSchemaSets;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = true;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '300s';

-- 1. Guards (fail-closed)
DO $$ BEGIN
  IF to_regclass('bh_workstations') IS NOT NULL
     OR to_regclass('bh_tasks') IS NOT NULL
     OR to_regclass('bh_profile_bindings') IS NOT NULL
     OR to_regclass('bh_control_outbox') IS NOT NULL
     OR to_regclass('prc_browsehub_task_links') IS NOT NULL THEN
    RAISE EXCEPTION 'browsehub: bh_* already exists';
  END IF;
  IF EXISTS (SELECT 1 FROM prc_desktop_download_tasks WHERE status = 'leased') THEN
    RAISE EXCEPTION 'browsehub: leased tasks present - drain first';
  END IF;
  IF EXISTS (
    SELECT 1 FROM prc_desktop_download_tasks
    WHERE status IN ('pending', 'leased', 'uploaded')
    GROUP BY work_id
    HAVING count(*) > 1
  ) THEN
    RAISE EXCEPTION 'browsehub: >1 active task per work_id';
  END IF;
  IF EXISTS (
    SELECT 1 FROM prc_desktop_download_tasks
    WHERE (task_kind = 'document') <> (document_id IS NOT NULL)
  ) THEN
    RAISE EXCEPTION 'browsehub: violates prc_bh_links_doc_kind_check';
  END IF;
  IF EXISTS (
    SELECT 1 FROM prc_desktop_download_tasks
    WHERE transport_tier IS NOT NULL
      AND transport_tier NOT IN ('session_broker', 'browser_fetch', 'browser_download', 'mv3_loopback', 'chrome_downloads')
  ) THEN
    RAISE EXCEPTION 'browsehub: unknown transport_tier';
  END IF;
  IF EXISTS (
    SELECT 1 FROM prc_desktop_profile_bindings
    WHERE platform_code IS NOT NULL
      AND platform_code !~ '^[a-z0-9_-]{1,32}$'
  ) THEN
    RAISE EXCEPTION 'browsehub: platform_code not namespace-compatible';
  END IF;
END $$;

-- 2. Drop FK constraints crossing legacy desktop boundaries
DO $$ DECLARE r record; BEGIN
  FOR r IN SELECT c.conrelid::regclass AS tbl, c.conname
    FROM pg_constraint c
    WHERE c.contype = 'f' AND (
      c.conrelid IN ('prc_desktop_download_tasks'::regclass, 'prc_desktop_captures'::regclass)
      OR (c.conrelid = 'prc_desktop_profile_bindings'::regclass AND c.confrelid <> 'prc_desktop_workstations'::regclass)
      OR (c.confrelid IN (
            'prc_desktop_workstations'::regclass,
            'prc_desktop_profile_bindings'::regclass,
            'prc_desktop_download_tasks'::regclass,
            'prc_desktop_centrifugo_outbox'::regclass
          )
          AND c.conrelid NOT IN ('prc_desktop_workstations'::regclass, 'prc_desktop_profile_bindings'::regclass))
    )
  LOOP
    RAISE NOTICE 'browsehub: drop FK %.%', r.tbl, r.conname;
    EXECUTE format('ALTER TABLE %s DROP CONSTRAINT %I', r.tbl, r.conname);
  END LOOP;
END $$;

-- 3. Workstations
ALTER TABLE prc_desktop_workstations RENAME TO bh_workstations;
ALTER TABLE bh_workstations RENAME COLUMN route_profile_key TO route_pool_key;
ALTER TABLE bh_workstations ADD COLUMN capabilities jsonb NOT NULL DEFAULT '{}'::jsonb;
UPDATE bh_workstations
SET created_at = COALESCE(created_at, clock_timestamp()),
    updated_at = COALESCE(updated_at, clock_timestamp())
WHERE created_at IS NULL OR updated_at IS NULL;
ALTER TABLE bh_workstations
  ALTER COLUMN last_seen_at TYPE timestamptz(6),
  ALTER COLUMN created_at TYPE timestamptz(6),
  ALTER COLUMN created_at SET DEFAULT clock_timestamp(),
  ALTER COLUMN created_at SET NOT NULL,
  ALTER COLUMN updated_at TYPE timestamptz(6),
  ALTER COLUMN updated_at SET DEFAULT clock_timestamp(),
  ALTER COLUMN updated_at SET NOT NULL;

-- 4. Profile bindings
ALTER TABLE prc_desktop_profile_bindings RENAME TO bh_profile_bindings;
UPDATE bh_profile_bindings SET metadata = '{}'::jsonb WHERE metadata IS NULL;
ALTER TABLE bh_profile_bindings
  ALTER COLUMN metadata TYPE jsonb USING metadata::jsonb,
  ALTER COLUMN metadata SET DEFAULT '{}'::jsonb,
  ALTER COLUMN metadata SET NOT NULL;
ALTER TABLE bh_profile_bindings RENAME COLUMN platform_code TO namespace;
UPDATE bh_profile_bindings SET namespace = 'default' WHERE namespace IS NULL;
ALTER TABLE bh_profile_bindings
  ALTER COLUMN namespace TYPE varchar(32),
  ALTER COLUMN namespace SET DEFAULT 'default',
  ALTER COLUMN namespace SET NOT NULL;
ALTER TABLE bh_profile_bindings RENAME COLUMN route_id TO route_ref;
ALTER TABLE bh_profile_bindings
  ALTER COLUMN route_ref TYPE varchar(191) USING route_ref::text;
UPDATE bh_profile_bindings
SET created_at = COALESCE(created_at, clock_timestamp()),
    updated_at = COALESCE(updated_at, clock_timestamp())
WHERE created_at IS NULL OR updated_at IS NULL;
ALTER TABLE bh_profile_bindings
  ALTER COLUMN binding_revision SET DEFAULT 1,
  ALTER COLUMN applied_at TYPE timestamptz(6),
  ALTER COLUMN last_seen_at TYPE timestamptz(6),
  ALTER COLUMN created_at TYPE timestamptz(6),
  ALTER COLUMN created_at SET DEFAULT clock_timestamp(),
  ALTER COLUMN created_at SET NOT NULL,
  ALTER COLUMN updated_at TYPE timestamptz(6),
  ALTER COLUMN updated_at SET DEFAULT clock_timestamp(),
  ALTER COLUMN updated_at SET NOT NULL;

-- 5. Outbox
ALTER TABLE prc_desktop_centrifugo_outbox RENAME TO bh_control_outbox;
ALTER SEQUENCE IF EXISTS prc_desktop_centrifugo_outbox_id_seq RENAME TO bh_control_outbox_id_seq;
ALTER TABLE bh_control_outbox
  ALTER COLUMN created_at TYPE timestamptz(6),
  ALTER COLUMN created_at SET DEFAULT clock_timestamp();
CREATE INDEX IF NOT EXISTS bh_control_outbox_partition_id_idx ON bh_control_outbox (partition, id);

-- 6. Rename constraints and indexes to match bh_* schema
DO $$ DECLARE
  r record;
  pairs text[][] := ARRAY[
    ['prc_desktop_centrifugo_outbox', 'bh_control_outbox'],
    ['prc_desktop_profile_bindings', 'bh_profile_bindings'],
    ['prc_desktop_workstations', 'bh_workstations']
  ];
  i int;
BEGIN
  FOR i IN 1..array_length(pairs, 1) LOOP
    FOR r IN SELECT conname FROM pg_constraint
             WHERE conrelid = pairs[i][2]::regclass
               AND left(conname, length(pairs[i][1])) = pairs[i][1] LOOP
      EXECUTE format(
        'ALTER TABLE %I RENAME CONSTRAINT %I TO %I',
        pairs[i][2],
        r.conname,
        pairs[i][2] || substr(r.conname, length(pairs[i][1]) + 1)
      );
    END LOOP;
    FOR r IN SELECT ic.relname FROM pg_index x
             JOIN pg_class ic ON ic.oid = x.indexrelid
             WHERE x.indrelid = pairs[i][2]::regclass
               AND left(ic.relname, length(pairs[i][1])) = pairs[i][1] LOOP
      EXECUTE format(
        'ALTER INDEX %I RENAME TO %I',
        r.relname,
        pairs[i][2] || substr(r.relname, length(pairs[i][1]) + 1)
      );
    END LOOP;
  END LOOP;

  IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'bh_workstations'::regclass AND conname = 'bh_workstations_name_unique') THEN
    ALTER TABLE bh_workstations RENAME CONSTRAINT bh_workstations_name_unique TO bh_workstations_name_key;
  END IF;
  IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'bh_workstations'::regclass AND conname = 'bh_workstations_token_hash_unique') THEN
    ALTER TABLE bh_workstations RENAME CONSTRAINT bh_workstations_token_hash_unique TO bh_workstations_token_hash_key;
  END IF;
  IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'bh_profile_bindings'::regclass AND conname = 'bh_profile_bindings_workstation_id_foreign') THEN
    ALTER TABLE bh_profile_bindings RENAME CONSTRAINT bh_profile_bindings_workstation_id_foreign TO bh_profile_bindings_workstation_id_fkey;
  END IF;
END $$;

ALTER INDEX IF EXISTS bh_profile_bindings_route_id_index RENAME TO bh_profile_bindings_route_ref_index;
SQL);

        // 7. Create bh_tasks using canonical package migration + host prc_browsehub_task_links
        $tasksMigration = require BrowseHubSchemaSets::migrationsPath().'/2026_12_12_000002_create_browsehub_tasks_table.php';
        $tasksMigration->up();

        DB::unprepared(<<<'SQL'
CREATE TABLE prc_browsehub_task_links (
    task_id          uuid PRIMARY KEY,
    work_id          uuid NOT NULL REFERENCES prc_process_work(id) ON DELETE RESTRICT,
    document_id      bigint NULL REFERENCES prc_documents(id) ON DELETE RESTRICT,
    task_kind        text NOT NULL CHECK (task_kind IN ('document', 'listing_csv', 'detail_part')),
    uploaded_blob_id uuid NULL REFERENCES prc_document_blobs(id) ON DELETE SET NULL,
    is_active        boolean NOT NULL DEFAULT true,
    created_at       timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at       timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT prc_bh_links_doc_kind_check CHECK ((task_kind = 'document') = (document_id IS NOT NULL))
);
CREATE UNIQUE INDEX prc_bh_links_active_work_unique ON prc_browsehub_task_links (work_id) WHERE is_active = true;
CREATE INDEX prc_bh_links_blob_idx ON prc_browsehub_task_links (uploaded_blob_id) WHERE uploaded_blob_id IS NOT NULL;

-- 8. Migrate all 31 columns from prc_desktop_download_tasks preserving id
INSERT INTO bh_tasks (
    id, consumer_key, consumer_ref, idempotency_key, operation_kind, namespace,
    target_url, referer_url, expected_filename, route_pool_key, allow_html, max_bytes, context_payload,
    assigned_workstation_id, assigned_profile_name, status, transport_tier, attempts,
    lease_until, last_heartbeat_at, bytes_transferred,
    artifact_ref, artifact_filename, artifact_mime, artifact_size_bytes, artifact_sha256,
    error_code, error_detail, multipart_upload, created_at, updated_at
)
SELECT t.id,
       'agelto:' || t.task_kind,
       t.work_id::text,
       CASE WHEN t.status IN ('pending', 'leased', 'uploaded') THEN t.work_id::text ELSE t.work_id::text || ':' || t.id::text END,
       CASE t.task_kind WHEN 'document' THEN 'fetch_binary' ELSE 'fetch_text' END,
       t.platform_code,
       t.source_url, t.referer_url, t.expected_filename, t.route_profile_key,
       (t.task_kind = 'detail_part'),
       t.max_bytes, COALESCE(t.context_payload, '{}'::jsonb),
       t.assigned_workstation_id, t.assigned_profile_name, t.status, t.transport_tier, t.attempts,
       t.lease_until, t.last_heartbeat_at, t.bytes_transferred,
       t.uploaded_blob_id::text, t.uploaded_filename, t.uploaded_mime, t.uploaded_size_bytes, t.uploaded_sha256,
       CASE t.error_code
           WHEN 'anubis_blocked' THEN 'challenge_blocked'
           WHEN 'eis_error_page' THEN 'upstream_error_page'
           WHEN 'varnish_empty' THEN 'upstream_empty_body'
           WHEN 'anubis_or_html_payload' THEN 'challenge_or_html_payload'
           ELSE t.error_code
       END,
       t.error_detail, t.multipart_upload, t.created_at, t.updated_at
FROM prc_desktop_download_tasks t;

INSERT INTO prc_browsehub_task_links (task_id, work_id, document_id, task_kind, uploaded_blob_id, is_active, created_at, updated_at)
SELECT id, work_id, document_id, task_kind, uploaded_blob_id, status IN ('pending', 'leased', 'uploaded'), created_at, updated_at
FROM prc_desktop_download_tasks;

ALTER TABLE prc_desktop_download_tasks RENAME TO prc_desktop_download_tasks_legacy;

-- 9. Post-assertions (fail-closed)
DO $$ DECLARE
  bh oid[] := ARRAY[
    'bh_workstations'::regclass,
    'bh_profile_bindings'::regclass,
    'bh_tasks'::regclass,
    'bh_control_outbox'::regclass
  ]::oid[];
BEGIN
  IF (SELECT count(*) FROM bh_tasks) <> (SELECT count(*) FROM prc_desktop_download_tasks_legacy)
     OR (SELECT count(*) FROM prc_browsehub_task_links) <> (SELECT count(*) FROM bh_tasks) THEN
    RAISE EXCEPTION 'browsehub: row count mismatch';
  END IF;
  IF EXISTS (SELECT 1 FROM pg_constraint WHERE contype = 'f' AND conrelid = ANY(bh) AND NOT (confrelid = ANY(bh))) THEN
    RAISE EXCEPTION 'browsehub: FK from bh_* to foreign table';
  END IF;
  IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = ANY(bh) AND left(conname, 3) <> 'bh_')
     OR EXISTS (SELECT 1 FROM pg_index x JOIN pg_class ic ON ic.oid = x.indexrelid
                WHERE x.indrelid = ANY(bh) AND left(ic.relname, 3) <> 'bh_') THEN
    RAISE EXCEPTION 'browsehub: unrenamed constraint/index on bh_*';
  END IF;
END $$;
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('irreversible: restore pg_dump storage/backups/browsehub-pre-migrate.dump');
    }
};
