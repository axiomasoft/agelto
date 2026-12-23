<?php

declare(strict_types=1);

use Database\Migrations\Support\ConcurrentIndexes;

require_once __DIR__.'/support/ConcurrentIndexes.php';

/**
 * M1.5b: частичные TTL-индексы для FK-safe очистки prc_process_work (>30д) и
 * prc_operation_intents (>7д), а также недостающие FK-индексы для быстрого
 * NOT EXISTS по входящим ссылкам. Финансовые RESTRICT FK сохраняются.
 */
return new class extends ConcurrentIndexes
{
    protected function indexes(): array
    {
        return [
            'prc_process_work_retention_terminal_idx' => "prc_process_work (updated_at, id) WHERE state IN ('succeeded', 'failed_item', 'cancelled', 'superseded')",
            'prc_operation_intents_retention_terminal_idx' => "prc_operation_intents (requested_at, id) WHERE state = 'terminal'",
            'prc_admission_groups_work_idx' => 'prc_admission_groups (work_id)',
            'prc_browsehub_task_links_work_idx' => 'prc_browsehub_task_links (work_id)',
            'prc_process_reservations_work_idx' => 'prc_process_reservations (work_id)',
            'prc_storage_reservations_work_idx' => 'prc_storage_reservations (work_id) WHERE work_id IS NOT NULL',
            'prc_storage_reservations_repair_restore_work_idx' => 'prc_storage_reservations (repair_restore_work_id) WHERE repair_restore_work_id IS NOT NULL',
        ];
    }
};
