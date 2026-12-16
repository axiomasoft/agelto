<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Расширить CHECK можно только заменой: новый набор значений строго шире старого, так что
     * гарантия не теряется. DROP и ADD в одном ALTER держат замену атомарной на небольшой очереди
     * desktop-задач (docs/dev/ci.md, раздел Squawk); squawk-ignore действует только на следующую строку.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE prc_desktop_download_tasks
    -- squawk-ignore ban-drop-constraint
    DROP CONSTRAINT IF EXISTS prc_desktop_dl_tasks_kind_check,
    -- squawk-ignore constraint-missing-not-valid
    ADD CONSTRAINT prc_desktop_dl_tasks_kind_check CHECK (task_kind IN ('document', 'listing_csv', 'detail_part'));
SQL);
    }

    public function down(): void
    {
        DB::transaction(static function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE prc_desktop_download_tasks IN ACCESS EXCLUSIVE MODE');

            if (DB::table('prc_desktop_download_tasks')->where('task_kind', 'detail_part')->exists()) {
                throw new LogicException('Нельзя откатить миграцию: в prc_desktop_download_tasks есть detail_part задачи.');
            }

            DB::unprepared(<<<'SQL'
ALTER TABLE prc_desktop_download_tasks
    DROP CONSTRAINT IF EXISTS prc_desktop_dl_tasks_kind_check,
    ADD CONSTRAINT prc_desktop_dl_tasks_kind_check CHECK (task_kind IN ('document', 'listing_csv'));
SQL);
        });
    }
};
