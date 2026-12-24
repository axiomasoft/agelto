<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\BrowseHub;

use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use BrowseHub\Contracts\Storage\MultipartArtifactStorage;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Domain\Enums\TaskStatus;
use BrowseHub\Infrastructure\Repositories\TaskRepository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final readonly class BrowseHubTaskRepository
{
    public function __construct(
        private ProcessTransaction $transactions,
        private TaskRepository $tasks,
        private AgeltoProcessCoreTaskGate $gate,
        private BrowseHubWorkRepository $owners,
    ) {}

    public function lockActiveTaskId(string $workId, ?int $documentId, ?ExecutionLease $lease): ?string
    {
        CallerTransaction::require('BrowseHub work lock');
        $owner = LedgerRow::one(
            "SELECT id, document_id FROM prc_process_work
             WHERE id = ? AND state IN ('ready', 'admitted', 'running', 'deferred')
             FOR NO KEY UPDATE",
            [$workId],
        );
        if ($owner === null || $owner->nullableInt('document_id') !== $documentId) {
            throw LeaseLost::forWork($workId);
        }

        // Проверяем срок отдельным запросом после ожидания блокировки.
        if ($lease !== null && ($lease->workId->value->value !== $workId || LedgerRow::one(
            "SELECT w.id FROM prc_process_work w
             JOIN prc_process_attempts a ON a.work_id = w.id AND a.generation = w.generation
             WHERE w.id = ? AND w.state = '".WorkState::Running->value."' AND w.generation = ? AND w.owner_token = ?
               AND w.lease_until > clock_timestamp() AND w.stage = ?
               AND a.id = ? AND a.finished_at IS NULL",
            [$workId, $lease->generation, $lease->token->value, $lease->stage->value, $lease->attemptId->value],
        ) === null)) {
            throw LeaseLost::forWork($workId);
        }

        return LedgerRow::one(
            'SELECT task_id FROM prc_browsehub_task_links WHERE work_id = ? AND is_active = true FOR UPDATE',
            [$workId],
        )?->string('task_id');
    }

    public function linkTask(string $taskId, string $workId, ?int $documentId, string $taskKind): void
    {
        CallerTransaction::require('BrowseHub task link');
        $linked = DB::affectingStatement(
            'INSERT INTO prc_browsehub_task_links (
                task_id, work_id, document_id, task_kind, uploaded_blob_id, is_active, created_at, updated_at
             ) VALUES (?, ?, ?, ?, NULL, true, clock_timestamp(), clock_timestamp())
             ON CONFLICT (task_id) DO NOTHING',
            [$taskId, $workId, $documentId, $taskKind],
        );
        if ($linked !== 1) {
            throw new LogicException('BrowseHub task is already linked.');
        }
    }

    public function markTaskConsumed(string $taskId): void
    {
        $this->transactions->run(function () use ($taskId): void {
            $tasksTable = SchemaTables::table('tasks');
            $updated = DB::update(
                "UPDATE {$tasksTable}
                 SET status = '".TaskStatus::Consumed->value."',
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status = '".TaskStatus::Uploaded->value."'",
                [$taskId],
            );

            if ($updated === 1) {
                DB::update(
                    'UPDATE prc_browsehub_task_links
                     SET is_active = false,
                         updated_at = clock_timestamp()
                     WHERE task_id = ?',
                    [$taskId],
                );
            }
        });
    }

    public function markUploadedRejected(string $taskId, string $errorCode, string $detail): void
    {
        $this->transactions->run(static function () use ($taskId, $errorCode, $detail): void {
            $tasksTable = SchemaTables::table('tasks');
            $taskConsumed = TaskStatus::Consumed->value;
            $taskUploaded = TaskStatus::Uploaded->value;
            $taskFailed = TaskStatus::Failed->value;
            $updated = DB::update(
                "UPDATE {$tasksTable}
                 SET status = '{$taskFailed}',
                     artifact_ref = NULL,
                     artifact_filename = NULL,
                     artifact_mime = NULL,
                     artifact_size_bytes = NULL,
                     artifact_sha256 = NULL,
                     error_code = ?,
                     error_detail = ?,
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status IN ('{$taskUploaded}', '{$taskConsumed}')",
                [$errorCode, $detail, $taskId],
            );
            if ($updated > 0) {
                DB::update(
                    'UPDATE prc_browsehub_task_links
                     SET is_active = false,
                         uploaded_blob_id = NULL,
                         updated_at = clock_timestamp()
                     WHERE task_id = ?',
                    [$taskId],
                );
            }
        });
    }

    public function markConsumedLocked(string $workId, string $blobId): void
    {
        CallerTransaction::require('BrowseHub download task consumption');

        $tasksTable = SchemaTables::table('tasks');
        $row = LedgerRow::one(
            "SELECT t.id
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id
             WHERE l.work_id = ?
               AND l.is_active AND t.status = '".TaskStatus::Uploaded->value."'
               AND (l.uploaded_blob_id = ? OR t.artifact_ref = ?)
             LIMIT 1",
            [$workId, $blobId, $blobId],
        );

        if ($row === null) {
            throw new LogicException("Expected active uploaded BrowseHub task for work {$workId} and blob {$blobId}.");
        }

        $this->tasks->markConsumedLocked($row->string('id'));
    }

    public function markListingConsumedLocked(string $crawlBlockId, ?string $taskId = null): void
    {
        CallerTransaction::require('BrowseHub listing task consumption');

        $tasksTable = SchemaTables::table('tasks');
        if ($taskId !== null) {
            $updated = DB::update(
                "UPDATE {$tasksTable} t
                 SET status = '".TaskStatus::Consumed->value."',
                     updated_at = clock_timestamp()
                 FROM prc_browsehub_task_links l
                 JOIN prc_process_work w ON w.id = l.work_id
                 WHERE t.id = l.task_id
                   AND t.id = ?
                   AND l.task_kind = ?
                   AND l.is_active AND t.status = '".TaskStatus::Uploaded->value."'
                   AND w.crawl_block_id = ?",
                [$taskId, TaskKind::ListingCsv->value, $crawlBlockId],
            );
            if ($updated > 0) {
                DB::update(
                    'UPDATE prc_browsehub_task_links SET is_active = false, updated_at = clock_timestamp() WHERE task_id = ?',
                    [$taskId],
                );
            }

            return;
        }

        $rows = LedgerRow::all(
            "SELECT t.id
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id
             JOIN prc_process_work w ON w.id = l.work_id
             WHERE l.task_kind = ?
               AND l.is_active AND t.status = '".TaskStatus::Uploaded->value."'
               AND w.crawl_block_id = ?",
            [TaskKind::ListingCsv->value, $crawlBlockId],
        );

        foreach ($rows as $row) {
            $this->tasks->markConsumedLocked($row->string('id'));
        }
    }

    public function markDetailTaskConsumedForProcurementLocked(int $procurementId, string $stage, string $taskId): void
    {
        CallerTransaction::require('BrowseHub detail task consumption');

        $tasksTable = SchemaTables::table('tasks');
        $row = LedgerRow::one(
            "SELECT t.id
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id
             JOIN prc_process_work w ON w.id = l.work_id
             WHERE t.id = ?
               AND l.task_kind = ?
               AND l.is_active AND t.status = '".TaskStatus::Uploaded->value."'
               AND w.procurement_id = ?
               AND w.stage = ?
               AND w.state = '".WorkState::Running->value."'
             LIMIT 1",
            [$taskId, TaskKind::DetailPart->value, $procurementId, $stage],
        );

        if ($row !== null) {
            $this->tasks->markConsumedLocked($row->string('id'));
        }
    }

    public function markDetailTaskRejectedForProcurementLocked(
        int $procurementId,
        string $stage,
        string $taskId,
        string $errorCode,
        string $detail,
    ): void {
        CallerTransaction::require('BrowseHub detail task rejection');

        $tasksTable = SchemaTables::table('tasks');
        $workRunning = WorkState::Running->value;
        $taskUploaded = TaskStatus::Uploaded->value;
        $taskFailed = TaskStatus::Failed->value;
        $updated = DB::update(
            "UPDATE {$tasksTable} t
             SET status = '{$taskFailed}',
                 artifact_ref = NULL,
                 artifact_filename = NULL,
                 artifact_mime = NULL,
                 artifact_size_bytes = NULL,
                 artifact_sha256 = NULL,
                 error_code = ?,
                 error_detail = ?,
                 updated_at = clock_timestamp()
             FROM prc_browsehub_task_links l
             JOIN prc_process_work w ON w.id = l.work_id
             WHERE t.id = l.task_id
               AND t.id = ?
               AND l.task_kind = ?
               AND l.is_active AND t.status = '{$taskUploaded}'
               AND w.procurement_id = ?
               AND w.stage = ?
               AND w.state = '{$workRunning}'",
            [$errorCode, $detail, $taskId, TaskKind::DetailPart->value, $procurementId, $stage],
        );

        if ($updated > 0) {
            DB::update(
                'UPDATE prc_browsehub_task_links
                 SET is_active = false,
                     uploaded_blob_id = NULL,
                     updated_at = clock_timestamp()
                 WHERE task_id = ?',
                [$taskId],
            );
        }
    }

    public function reconcileExpiredLeases(int $limit): int
    {
        // BrowseHub сам проверяет срок с запасом и открывает транзакцию на каждую аренду.
        if ($limit < 1) {
            return 0;
        }
        $count = $this->tasks->expireExhaustedLeases(limit: $limit);
        if ($count >= $limit) {
            return $count;
        }

        // Станция могла исчезнуть и до первой выдачи, и после возврата в очередь.
        $pending = DB::table(SchemaTables::table('tasks').' as t')
            ->where('t.status', TaskStatus::Pending->value)
            ->whereRaw('t.updated_at <= clock_timestamp() - make_interval(secs => ?)', [AgeltoProcessCoreTaskGate::PENDING_TIMEOUT_SECONDS]);
        $this->gate->applyOwnerFilter($pending, 't');
        $ids = (clone $pending)->orderBy('t.updated_at')->orderBy('t.id')->limit(min(200, $limit - $count))->pluck('t.id');
        foreach ($ids as $id) {
            if (! is_string($id)) {
                continue;
            }
            $count += (int) $this->transactions->run(function () use ($pending, $id): bool {
                $this->owners->lockOwner($id);
                $candidate = (clone $pending)->where('t.id', $id)->lock('FOR UPDATE OF t SKIP LOCKED')->first(['t.id']);
                if ($candidate === null) {
                    return false;
                }

                return $this->tasks->retireMismatchedActiveTask($id, 'no_executor_timeout', 'No claim before the pending task deadline.');
            });
        }

        return $count;
    }

    public function reconcileTerminalOwnerTasks(int $limit = 50): int
    {
        $bounded = max(1, min(200, $limit));
        $tasksTable = SchemaTables::table('tasks');

        $result = $this->transactions->run(static function () use ($bounded, $tasksTable): array {
            $desktopTaskErrorOwnerTerminal = DesktopTaskError::OwnerTerminal->value;
            $taskFailed = TaskStatus::Failed->value;
            $workStateTerminal = WorkStateSql::TERMINAL;
            $taskStatusActive = TaskStatusSql::ACTIVE;
            $rows = DB::select(
                "WITH doomed AS (
                    SELECT t.id, w.state AS work_state, t.multipart_upload::text AS multipart_upload
                    FROM {$tasksTable} t
                    JOIN prc_browsehub_task_links l ON l.task_id = t.id
                    JOIN prc_process_work w ON w.id = l.work_id
                    WHERE t.status IN ({$taskStatusActive})
                      AND w.state IN ({$workStateTerminal})
                    ORDER BY t.updated_at, t.id
                    LIMIT ?
                    FOR UPDATE OF t SKIP LOCKED
                ),
                updated_tasks AS (
                    UPDATE {$tasksTable} t
                    SET status = '{$taskFailed}',
                        lease_until = NULL,
                        assigned_workstation_id = NULL,
                        assigned_profile_name = NULL,
                        artifact_ref = NULL,
                        artifact_filename = NULL,
                        artifact_mime = NULL,
                        artifact_size_bytes = NULL,
                        artifact_sha256 = NULL,
                        multipart_upload = NULL,
                        error_code = '{$desktopTaskErrorOwnerTerminal}',
                        error_detail = 'Owning process work reached terminal state: ' || doomed.work_state,
                        updated_at = clock_timestamp()
                    FROM doomed
                    WHERE t.id = doomed.id
                    RETURNING t.id, doomed.multipart_upload
                ),
                deactivated_links AS (
                    UPDATE prc_browsehub_task_links l
                    SET is_active = false,
                        uploaded_blob_id = NULL,
                        updated_at = clock_timestamp()
                    FROM updated_tasks
                    WHERE l.task_id = updated_tasks.id
                    RETURNING l.task_id
                )
                SELECT ut.id, ut.multipart_upload
                FROM updated_tasks ut
                JOIN deactivated_links dl ON dl.task_id = ut.id",
                [$bounded],
            );

            $aborts = [];
            foreach ($rows as $row) {
                $rawMultipart = is_object($row) && property_exists($row, 'multipart_upload') && is_string($row->multipart_upload)
                    ? $row->multipart_upload
                    : null;
                if ($rawMultipart === null || $rawMultipart === '') {
                    continue;
                }
                $decoded = json_decode($rawMultipart, true);
                if (! is_array($decoded)) {
                    continue;
                }
                $key = $decoded['key'] ?? null;
                $uploadId = $decoded['upload_id'] ?? null;
                if (is_string($key) && $key !== '' && is_string($uploadId) && $uploadId !== '') {
                    $aborts[] = ['key' => $key, 'upload_id' => $uploadId];
                }
            }

            return ['count' => count($rows), 'aborts' => $aborts];
        });

        if ($result['aborts'] !== []) {
            $container = Container::getInstance();
            if ($container->bound(MultipartArtifactStorage::class)) {
                $storage = $container->make(MultipartArtifactStorage::class);
                if ($storage->isEnabled()) {
                    foreach ($result['aborts'] as $target) {
                        try {
                            $storage->abort($target['key'], $target['upload_id']);
                        } catch (Throwable $failure) {
                            Log::warning('browsehub.multipart_abort_failed', [
                                'key' => $target['key'],
                                'upload_id' => $target['upload_id'],
                                'exception' => $failure::class,
                                'message' => $failure->getMessage(),
                            ]);
                        }
                        try {
                            $storage->deleteStaging($target['key']);
                        } catch (Throwable $failure) {
                            Log::warning('browsehub.staging_delete_failed', [
                                'key' => $target['key'],
                                'upload_id' => $target['upload_id'],
                                'exception' => $failure::class,
                                'message' => $failure->getMessage(),
                            ]);
                        }
                    }
                }
            }
        }

        return $result['count'];
    }

    public function oldestControlOutboxAgeSeconds(): ?int
    {
        return $this->controlOutboxBacklog()['oldest_age_seconds'];
    }

    /** @return array{oldest_age_seconds: ?int, pending_count: int} */
    public function controlOutboxBacklog(): array
    {
        $outboxTable = SchemaTables::table('control_outbox');
        $row = DB::selectOne(
            "SELECT
                COUNT(*)::int AS pending_count,
                MAX(EXTRACT(EPOCH FROM (clock_timestamp() - created_at)))::int AS oldest_age_seconds
             FROM {$outboxTable}",
        );

        if (! is_object($row)) {
            return ['oldest_age_seconds' => null, 'pending_count' => 0];
        }

        $pendingCount = isset($row->pending_count) && is_numeric($row->pending_count)
            ? max(0, (int) $row->pending_count)
            : 0;
        $oldestAge = isset($row->oldest_age_seconds) && is_numeric($row->oldest_age_seconds)
            ? max(0, (int) $row->oldest_age_seconds)
            : null;

        if ($pendingCount === 0 || $oldestAge === null) {
            return ['oldest_age_seconds' => null, 'pending_count' => 0];
        }

        return [
            'oldest_age_seconds' => $oldestAge,
            'pending_count' => $pendingCount,
        ];
    }
}
