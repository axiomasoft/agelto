<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE prc_desktop_download_tasks
    ADD COLUMN task_kind text NOT NULL DEFAULT 'document',
    ADD COLUMN platform_code text NULL,
    ADD COLUMN context_payload jsonb NULL,
    ALTER COLUMN document_id DROP NOT NULL;

ALTER TABLE prc_desktop_download_tasks
    ADD CONSTRAINT prc_desktop_dl_tasks_kind_check CHECK (task_kind IN ('document', 'listing_csv')),
    ADD CONSTRAINT prc_desktop_dl_tasks_document_kind_check CHECK ((task_kind = 'document') = (document_id IS NOT NULL)),
    ADD CONSTRAINT prc_desktop_dl_tasks_platform_code_check CHECK (platform_code IS NULL OR platform_code ~ '^[a-z0-9_-]{1,32}$');

CREATE INDEX prc_desktop_dl_tasks_kind_work_idx
    ON prc_desktop_download_tasks (work_id, task_kind, created_at DESC, id DESC);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS prc_desktop_dl_tasks_kind_work_idx;

DELETE FROM prc_desktop_download_tasks WHERE task_kind <> 'document' OR document_id IS NULL;

ALTER TABLE prc_desktop_download_tasks
    DROP CONSTRAINT IF EXISTS prc_desktop_dl_tasks_platform_code_check,
    DROP CONSTRAINT IF EXISTS prc_desktop_dl_tasks_document_kind_check,
    DROP CONSTRAINT IF EXISTS prc_desktop_dl_tasks_kind_check,
    ALTER COLUMN document_id SET NOT NULL,
    DROP COLUMN IF EXISTS context_payload,
    DROP COLUMN IF EXISTS platform_code,
    DROP COLUMN IF EXISTS task_kind;
SQL);
    }
};
