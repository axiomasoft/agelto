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
    DROP CONSTRAINT IF EXISTS prc_desktop_dl_tasks_kind_check,
    ADD CONSTRAINT prc_desktop_dl_tasks_kind_check CHECK (task_kind IN ('document', 'listing_csv', 'detail_part'));
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DELETE FROM prc_desktop_download_tasks WHERE task_kind = 'detail_part';

ALTER TABLE prc_desktop_download_tasks
    DROP CONSTRAINT IF EXISTS prc_desktop_dl_tasks_kind_check,
    ADD CONSTRAINT prc_desktop_dl_tasks_kind_check CHECK (task_kind IN ('document', 'listing_csv'));
SQL);
    }
};
