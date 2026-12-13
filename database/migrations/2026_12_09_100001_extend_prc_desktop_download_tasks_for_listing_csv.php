<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Блокировки здесь осознанные (docs/dev/ci.md, раздел Squawk): prc_desktop_download_tasks — небольшая
     * очередь задач desktop-воркера, а колонки, CHECK и индекс должны появиться атомарно в одной
     * транзакции. NOT VALID + VALIDATE и CONCURRENTLY потребовали бы миграции вне транзакции, которую
     * нельзя безопасно перезапустить после частичного сбоя. squawk-ignore действует только на следующую строку.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE prc_desktop_download_tasks
    ADD COLUMN task_kind text NOT NULL DEFAULT 'document',
    ADD COLUMN platform_code text NULL,
    ADD COLUMN context_payload jsonb NULL,
    -- squawk-ignore ban-drop-not-null
    ALTER COLUMN document_id DROP NOT NULL;

ALTER TABLE prc_desktop_download_tasks
    -- squawk-ignore constraint-missing-not-valid
    ADD CONSTRAINT prc_desktop_dl_tasks_kind_check CHECK (task_kind IN ('document', 'listing_csv')),
    -- squawk-ignore constraint-missing-not-valid
    ADD CONSTRAINT prc_desktop_dl_tasks_document_kind_check CHECK ((task_kind = 'document') = (document_id IS NOT NULL)),
    -- squawk-ignore constraint-missing-not-valid
    ADD CONSTRAINT prc_desktop_dl_tasks_platform_code_check CHECK (platform_code IS NULL OR platform_code ~ '^[a-z0-9_-]{1,32}$');

-- squawk-ignore require-concurrent-index-creation
CREATE INDEX prc_desktop_dl_tasks_kind_work_idx
    ON prc_desktop_download_tasks (work_id, task_kind, created_at DESC, id DESC);
SQL);
    }

    public function down(): void
    {
        DB::transaction(static function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE prc_desktop_download_tasks IN ACCESS EXCLUSIVE MODE');

            $hasNonDocumentTasks = DB::table('prc_desktop_download_tasks')
                ->where(static function ($query): void {
                    $query->where('task_kind', '<>', 'document')->orWhereNull('document_id');
                })
                ->exists();

            if ($hasNonDocumentTasks) {
                throw new LogicException('Нельзя откатить миграцию: в prc_desktop_download_tasks есть non-document задачи.');
            }

            DB::unprepared(<<<'SQL'
DROP INDEX IF EXISTS prc_desktop_dl_tasks_kind_work_idx;

ALTER TABLE prc_desktop_download_tasks
    DROP CONSTRAINT IF EXISTS prc_desktop_dl_tasks_platform_code_check,
    DROP CONSTRAINT IF EXISTS prc_desktop_dl_tasks_document_kind_check,
    DROP CONSTRAINT IF EXISTS prc_desktop_dl_tasks_kind_check,
    ALTER COLUMN document_id SET NOT NULL,
    DROP COLUMN IF EXISTS context_payload,
    DROP COLUMN IF EXISTS platform_code,
    DROP COLUMN IF EXISTS task_kind;
SQL);
        });
    }
};
