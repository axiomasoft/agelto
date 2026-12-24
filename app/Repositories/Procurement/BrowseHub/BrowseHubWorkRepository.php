<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\BrowseHub;

use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Domain\Enums\TaskStatus;
use Illuminate\Support\Facades\DB;

final readonly class BrowseHubWorkRepository
{
    /** @return list<WorkId> */
    public static function uploadedDownloads(int $limit): array
    {
        $tasks = SchemaTables::table('tasks');
        $workDeferred = WorkState::Deferred->value;
        $workReady = WorkState::Ready->value;
        $taskUploaded = TaskStatus::Uploaded->value;
        $stageDownload = StageCode::Download->value;
        $taskKindDocument = TaskKind::Document->value;
        $consumer = TaskKind::Document->consumerKey();
        $rows = LedgerRow::all("SELECT w.id FROM {$tasks} t
            JOIN prc_browsehub_task_links l ON l.task_id=t.id AND l.is_active AND l.task_kind='{$taskKindDocument}'
            JOIN prc_process_work w ON w.id=l.work_id AND w.stage='{$stageDownload}' AND w.document_id=l.document_id
            WHERE t.status='{$taskUploaded}' AND t.artifact_ref=l.uploaded_blob_id::text
              AND t.consumer_ref=w.id::text AND t.consumer_key='{$consumer}'
              AND (w.state='{$workReady}' OR (w.state='{$workDeferred}' AND w.due_at<=clock_timestamp()))
            ORDER BY w.updated_at,w.id LIMIT ?", [$limit]);

        return array_map(static fn (LedgerRow $row): WorkId => new WorkId(new ProcessUuid($row->string('id'))), $rows);
    }

    /** @return list<WorkId> */
    public static function uploadedAcquisitions(int $limit): array
    {
        $tasks = SchemaTables::table('tasks');
        $taskUploaded = TaskStatus::Uploaded->value;
        $listing = StageCode::Listing->value;
        $detail = StageCode::Detail->value;
        $refresh = StageCode::StatusRefresh->value;
        $csv = TaskKind::ListingCsv->value;
        $part = TaskKind::DetailPart->value;
        $ready = WorkState::Ready->value;
        $deferred = WorkState::Deferred->value;
        $rows = LedgerRow::all("SELECT w.id FROM {$tasks} t
            JOIN prc_browsehub_task_links l ON l.task_id=t.id AND l.is_active
            JOIN prc_process_work w ON w.id=l.work_id AND l.document_id IS NOT DISTINCT FROM w.document_id
            WHERE t.status='{$taskUploaded}' AND t.artifact_ref=l.uploaded_blob_id::text
              AND t.consumer_ref=w.id::text AND t.consumer_key='".TaskKind::CONSUMER_PREFIX."'||l.task_kind
              AND ((w.stage='{$listing}' AND l.task_kind='{$csv}')
                OR (w.stage IN ('{$detail}','{$refresh}') AND l.task_kind='{$part}'))
              AND (w.state='{$ready}' OR (w.state='{$deferred}' AND w.due_at<=clock_timestamp()))
            GROUP BY w.updated_at,w.id ORDER BY w.updated_at,w.id LIMIT ?", [$limit]);

        return array_map(static fn (LedgerRow $row): WorkId => new WorkId(new ProcessUuid($row->string('id'))), $rows);
    }

    /** The work lock serializes this recheck with the upload observer. */
    public static function uploadedForLease(ExecutionLease $lease, ?string $expectedTaskId): bool
    {
        $kind = match ($lease->stage) {
            StageCode::Listing => TaskKind::ListingCsv->value,
            StageCode::Detail, StageCode::StatusRefresh => TaskKind::DetailPart->value,
            StageCode::Download => TaskKind::Document->value,
            default => null,
        };
        if ($kind === null) {
            return false;
        }
        $tasks = SchemaTables::table('tasks');

        return LedgerRow::one(
            "SELECT 1 FROM prc_process_work w
             JOIN prc_browsehub_task_links l ON l.work_id=w.id AND l.is_active
             JOIN {$tasks} t ON t.id=l.task_id AND t.status='".TaskStatus::Uploaded->value."'
             WHERE w.id=? AND w.state='".WorkState::Running->value."' AND w.generation=? AND w.owner_token=?
               AND w.lease_until>clock_timestamp() AND w.stage=? AND l.task_kind=?
               AND l.document_id IS NOT DISTINCT FROM w.document_id
               AND t.consumer_ref=w.id::text AND t.consumer_key='".TaskKind::CONSUMER_PREFIX."'||l.task_kind
               AND t.artifact_ref=l.uploaded_blob_id::text
               AND (?::uuid IS NULL OR t.id=?::uuid)",
            [$lease->workId->value->value, $lease->generation, $lease->token->value, $lease->stage->value,
                $kind, $expectedTaskId, $expectedTaskId],
        ) !== null;
    }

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
        $deferWaitingRemoteJob = DeferralReason::WaitingRemoteJob->value;

        return LedgerRow::one(
            "SELECT w.id, w.stage, w.state, w.generation, w.transition_seq
             FROM prc_process_work w
             JOIN prc_browsehub_task_links l ON l.work_id = w.id
             WHERE l.task_id = ? AND l.is_active
               AND (w.reason_code = '{$deferWaitingRemoteJob}' OR (w.reason_code = '".DeferralReason::RateLimit->value."' AND w.due_at <= clock_timestamp()))
             FOR UPDATE OF w",
            [$taskId],
        );
    }

    public function wakeDeferred(string $workId, int $prevSeq, int $nextSeq): int
    {
        return DB::update(
            "UPDATE prc_process_work
             SET state = '".WorkState::Ready->value."',
                 reason_code = NULL,
                 due_at = NULL,
                 transition_seq = ?,
                 updated_at = clock_timestamp()
             WHERE id = ? AND state = '".WorkState::Deferred->value."' AND transition_seq = ?",
            [$nextSeq, $workId, $prevSeq],
        );
    }
}
