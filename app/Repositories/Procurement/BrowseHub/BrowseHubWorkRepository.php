<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\BrowseHub;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

final readonly class BrowseHubWorkRepository
{
    public function lockOwner(string $taskId): void
    {
        $workId = LedgerRow::one(
            'SELECT work_id FROM prc_browsehub_task_links WHERE task_id = ?',
            [$taskId],
        )?->string('work_id');

        if ($workId !== null) {
            LedgerRow::one('SELECT id FROM prc_process_work WHERE id = ? FOR UPDATE', [$workId]);
        }
    }

    public function attachBlob(string $taskId, string $blobId): void
    {
        DB::update(
            'UPDATE prc_browsehub_task_links
             SET uploaded_blob_id = ?,
                 updated_at = clock_timestamp()
             WHERE task_id = ?',
            [$blobId, $taskId],
        );
    }

    public function retireFailed(string $taskId): void
    {
        DB::update(
            'UPDATE prc_browsehub_task_links
             SET is_active = false,
                 uploaded_blob_id = NULL,
                 updated_at = clock_timestamp()
             WHERE task_id = ?',
            [$taskId],
        );
    }

    public function retireConsumed(string $taskId): void
    {
        DB::update(
            'UPDATE prc_browsehub_task_links
             SET is_active = false,
                 updated_at = clock_timestamp()
             WHERE task_id = ?',
            [$taskId],
        );
    }

    public function lockedWorkForTask(string $taskId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT w.id, w.stage, w.state, w.generation, w.transition_seq
             FROM prc_process_work w
             JOIN prc_browsehub_task_links l ON l.work_id = w.id
             WHERE l.task_id = ?
             FOR UPDATE OF w',
            [$taskId],
        );
    }

    public function wakeDeferred(string $workId, int $prevSeq, int $nextSeq): int
    {
        return DB::update(
            "UPDATE prc_process_work
             SET state = 'ready',
                 reason_code = NULL,
                 due_at = NULL,
                 transition_seq = ?,
                 updated_at = clock_timestamp()
             WHERE id = ? AND state = 'deferred' AND transition_seq = ?",
            [$nextSeq, $workId, $prevSeq],
        );
    }
}
