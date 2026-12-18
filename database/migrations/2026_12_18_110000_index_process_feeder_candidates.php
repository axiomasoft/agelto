<?php

declare(strict_types=1);

use Database\Migrations\Support\ConcurrentIndexes;

require_once __DIR__.'/support/ConcurrentIndexes.php';

return new class extends ConcurrentIndexes
{
    protected function indexes(): array
    {
        return [
            'prc_work_priority_idx' => "prc_process_work (stage, cohort_key, priority, created_at, id)
                WHERE state IN ('ready', 'deferred') AND cohort_key <> 'manual'",
        ];
    }
};
