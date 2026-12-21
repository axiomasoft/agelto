<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M1.5b: частичные TTL-индексы для FK-safe очистки prc_process_work (>30д) и
 * prc_operation_intents (>7д), а также недостающие FK-индексы для быстрого
 * NOT EXISTS по входящим ссылкам. Финансовые RESTRICT FK сохраняются.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '1s'");

        DB::statement(<<<'SQL'
            CREATE INDEX prc_process_work_retention_terminal_idx
            ON prc_process_work (updated_at, id)
            WHERE state IN ('succeeded', 'failed_item', 'cancelled', 'superseded')
            SQL);
        DB::statement(<<<'SQL'
            CREATE INDEX prc_operation_intents_retention_terminal_idx
            ON prc_operation_intents (requested_at, id)
            WHERE state = 'terminal'
            SQL);

        DB::statement('CREATE INDEX prc_admission_groups_work_idx ON prc_admission_groups (work_id)');
        DB::statement('CREATE INDEX prc_browsehub_task_links_work_idx ON prc_browsehub_task_links (work_id)');
        DB::statement('CREATE INDEX prc_process_reservations_work_idx ON prc_process_reservations (work_id)');
        DB::statement('CREATE INDEX prc_storage_reservations_work_idx ON prc_storage_reservations (work_id) WHERE work_id IS NOT NULL');
        DB::statement('CREATE INDEX prc_storage_reservations_repair_restore_work_idx ON prc_storage_reservations (repair_restore_work_id) WHERE repair_restore_work_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '1s'");

        DB::statement('DROP INDEX IF EXISTS prc_storage_reservations_repair_restore_work_idx');
        DB::statement('DROP INDEX IF EXISTS prc_storage_reservations_work_idx');
        DB::statement('DROP INDEX IF EXISTS prc_process_reservations_work_idx');
        DB::statement('DROP INDEX IF EXISTS prc_browsehub_task_links_work_idx');
        DB::statement('DROP INDEX IF EXISTS prc_admission_groups_work_idx');

        DB::statement('DROP INDEX IF EXISTS prc_operation_intents_retention_terminal_idx');
        DB::statement('DROP INDEX IF EXISTS prc_process_work_retention_terminal_idx');
    }
};
