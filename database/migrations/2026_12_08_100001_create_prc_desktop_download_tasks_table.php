<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE prc_desktop_download_tasks (
    id                      uuid PRIMARY KEY,
    work_id                 uuid NOT NULL REFERENCES prc_process_work(id) ON DELETE RESTRICT,
    document_id             bigint NOT NULL REFERENCES prc_documents(id) ON DELETE RESTRICT,
    source_url              text NOT NULL,
    referer_url             text NULL,
    expected_filename       text NULL,
    route_profile_key       text NOT NULL,
    max_bytes               bigint NOT NULL DEFAULT 268435456 CHECK (max_bytes > 0),
    assigned_workstation_id uuid NULL REFERENCES prc_desktop_workstations(id) ON DELETE SET NULL,
    assigned_profile_name   text NULL,
    status                  text NOT NULL DEFAULT 'pending',
    transport_tier          text NULL,
    attempts                integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    lease_until             timestamptz NULL,
    last_heartbeat_at       timestamptz NULL,
    bytes_transferred       bigint NULL CHECK (bytes_transferred IS NULL OR bytes_transferred >= 0),
    uploaded_blob_id        uuid NULL REFERENCES prc_document_blobs(id) ON DELETE RESTRICT,
    uploaded_filename       text NULL,
    uploaded_mime           text NULL,
    uploaded_size_bytes     bigint NULL CHECK (uploaded_size_bytes IS NULL OR uploaded_size_bytes >= 0),
    uploaded_sha256         bytea NULL CHECK (uploaded_sha256 IS NULL OR octet_length(uploaded_sha256) = 32),
    error_code              text NULL,
    error_detail            text NULL,
    created_at              timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at              timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT prc_desktop_dl_tasks_leased_check CHECK (
        (status = 'leased') = (
            lease_until IS NOT NULL
            AND assigned_workstation_id IS NOT NULL
            AND assigned_profile_name IS NOT NULL
        )
    ),
    CONSTRAINT prc_desktop_dl_tasks_uploaded_check CHECK (
        (status IN ('uploaded', 'consumed')) = (
            uploaded_blob_id IS NOT NULL
            AND uploaded_sha256 IS NOT NULL
            AND uploaded_size_bytes IS NOT NULL
        )
    )
);

CREATE UNIQUE INDEX prc_desktop_dl_tasks_active_work_unique
    ON prc_desktop_download_tasks (work_id)
    WHERE status IN ('pending', 'leased', 'uploaded');

CREATE INDEX prc_desktop_dl_tasks_claim_idx
    ON prc_desktop_download_tasks (route_profile_key, status, created_at)
    WHERE status IN ('pending', 'leased');

CREATE INDEX prc_desktop_dl_tasks_lease_expiry_idx
    ON prc_desktop_download_tasks (lease_until)
    WHERE status = 'leased';
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS prc_desktop_download_tasks;');
    }
};
