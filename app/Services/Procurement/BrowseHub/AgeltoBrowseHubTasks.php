<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Application\Tasks\TaskQueueService;
use BrowseHub\Contracts\Routing\AllowedHostsResolver;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Domain\Dto\EnqueueTaskRequest;
use BrowseHub\Domain\Enums\OperationKind;
use BrowseHub\Infrastructure\Eloquent\Task;
use BrowseHub\Infrastructure\Repositories\TaskRepository;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Host adapter bridging Process Core stages and `prc_browsehub_task_links` to `BrowseHub` services.
 */
final readonly class AgeltoBrowseHubTasks
{
    public const string KIND_DOCUMENT = 'document';

    public const string KIND_LISTING_CSV = 'listing_csv';

    public const string KIND_DETAIL_PART = 'detail_part';

    public function __construct(
        private ProcessTransaction $transactions,
        private TaskQueueService $queue,
        private TaskRepository $tasks,
        private WorkstationSyncService $workstations,
        private AllowedHostsResolver $allowedHosts,
    ) {}

    public function enqueueDocumentForWork(
        ProcessUuid $workId,
        int $documentId,
        string $sourceUrl,
        ?string $refererUrl,
        ?string $expectedFilename,
        string $routeProfileKey,
        int $maxBytes,
        ?string $taskId = null,
        int $maxAttempts = 3,
    ): Task {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('BrowseHub document max_bytes must be positive.');
        }

        $normalizedMaxAttempts = max(1, min(10, $maxAttempts));

        return $this->enqueueWithLink(
            workId: $workId,
            documentId: $documentId,
            taskKind: self::KIND_DOCUMENT,
            operationKind: OperationKind::FetchBinary,
            platformCode: null,
            sourceUrl: $sourceUrl,
            refererUrl: $refererUrl,
            expectedFilename: $expectedFilename,
            routeProfileKey: $routeProfileKey,
            allowHtml: false,
            maxBytes: $maxBytes,
            contextPayload: ['max_attempts' => $normalizedMaxAttempts],
            taskId: $taskId,
        );
    }

    /**
     * @param  array<string, mixed>  $contextPayload
     */
    public function enqueueTextTaskForWork(
        ProcessUuid $workId,
        string $platformCode,
        string $sourceUrl,
        ?string $refererUrl,
        ?string $expectedFilename,
        string $routeProfileKey,
        int $maxBytes,
        array $contextPayload = [],
        ?string $taskId = null,
        string $taskKind = self::KIND_LISTING_CSV,
    ): Task {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('BrowseHub text task max_bytes must be positive.');
        }
        if (! in_array($taskKind, [self::KIND_LISTING_CSV, self::KIND_DETAIL_PART], true)) {
            throw new \InvalidArgumentException('Unsupported BrowseHub text task kind: '.$taskKind);
        }
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $platformCode) !== 1) {
            throw new \InvalidArgumentException('Platform code must be 1..32 lowercase letters, digits, hyphens or underscores.');
        }

        return $this->enqueueWithLink(
            workId: $workId,
            documentId: null,
            taskKind: $taskKind,
            operationKind: OperationKind::FetchText,
            platformCode: $platformCode,
            sourceUrl: $sourceUrl,
            refererUrl: $refererUrl,
            expectedFilename: $expectedFilename,
            routeProfileKey: $routeProfileKey,
            allowHtml: $taskKind === self::KIND_DETAIL_PART,
            maxBytes: $maxBytes,
            contextPayload: $contextPayload,
            taskId: $taskId,
        );
    }

    public function hasEligibleDownloadProfile(string $routeProfileKey, bool $allowDirect = false): bool
    {
        $bindingsTable = SchemaTables::table('profile_bindings');
        $workstationsTable = SchemaTables::table('workstations');

        $bindings = DB::table($bindingsTable.' as b')
            ->join($workstationsTable.' as w', 'w.id', '=', 'b.workstation_id')
            ->where('w.enabled', true)
            ->where('b.apply_status', 'applied')
            ->get(['b.workstation_id', 'b.profile_name']);

        foreach ($bindings as $binding) {
            $workstationId = is_string($binding->workstation_id ?? null) ? $binding->workstation_id : '';
            $profileName = is_string($binding->profile_name ?? null) ? $binding->profile_name : '';
            if ($workstationId === '' || $profileName === '') {
                continue;
            }

            $eligibility = $this->workstations->checkClaimEligibility(
                $workstationId,
                $profileName,
                $routeProfileKey,
            );

            if ($eligibility['eligible'] && ($allowDirect || ! $eligibility['direct_only'])) {
                return true;
            }
        }

        return false;
    }

    public function activeTaskForWork(string $workId): ?LedgerRow
    {
        $tasksTable = SchemaTables::table('tasks');

        return LedgerRow::one(
            "SELECT t.id, l.task_kind, t.status, t.target_url AS source_url, t.attempts,
                    COALESCE(l.uploaded_blob_id::text, t.artifact_ref) AS uploaded_blob_id,
                    (t.lease_until IS NOT NULL AND t.lease_until > clock_timestamp()) AS lease_active,
                    t.context_payload::text AS context_payload
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id
             WHERE l.work_id = ? AND t.status IN ('pending', 'leased', 'uploaded')
             ORDER BY t.created_at DESC, t.id DESC
             LIMIT 1",
            [$workId],
        );
    }

    public function latestTaskForWork(string $workId): ?LedgerRow
    {
        $tasksTable = SchemaTables::table('tasks');

        return LedgerRow::one(
            "SELECT t.id, t.status, t.route_pool_key AS route_profile_key,
                    COALESCE(l.uploaded_blob_id::text, t.artifact_ref) AS uploaded_blob_id,
                    t.artifact_filename AS uploaded_filename,
                    t.artifact_mime AS uploaded_mime,
                    t.artifact_size_bytes AS uploaded_size_bytes,
                    encode(t.artifact_sha256, 'hex') AS uploaded_sha256_hex,
                    t.error_code
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id
             WHERE l.work_id = ?
             ORDER BY CASE WHEN t.status IN ('pending', 'leased', 'uploaded') THEN 0 ELSE 1 END ASC,
                      t.created_at DESC,
                      t.id DESC
             LIMIT 1",
            [$workId],
        );
    }

    public function taskStatus(?string $taskId, string $workId): ?string
    {
        $tasksTable = SchemaTables::table('tasks');

        if ($taskId !== null && $taskId !== '') {
            $status = DB::table($tasksTable)->where('id', $taskId)->value('status');
            if (is_string($status) && $status !== '') {
                return $status;
            }
        }

        $activeStatus = DB::table($tasksTable.' as t')
            ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
            ->where('l.work_id', $workId)
            ->whereIn('t.status', ['pending', 'leased', 'uploaded'])
            ->value('t.status');

        return is_string($activeStatus) && $activeStatus !== '' ? $activeStatus : null;
    }

    public function latestListingTaskForWork(
        string $workId,
        string $taskKind = self::KIND_LISTING_CSV,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): ?LedgerRow {
        $tasksTable = SchemaTables::table('tasks');
        $selectColumns = "SELECT t.id, t.status, t.route_pool_key AS route_profile_key,
                    t.target_url AS source_url, t.attempts,
                    COALESCE(l.uploaded_blob_id::text, t.artifact_ref) AS uploaded_blob_id,
                    t.artifact_filename AS uploaded_filename,
                    t.artifact_mime AS uploaded_mime,
                    t.artifact_size_bytes AS uploaded_size_bytes,
                    encode(t.artifact_sha256, 'hex') AS uploaded_sha256_hex,
                    t.error_code, t.error_detail, t.context_payload::text AS context_payload
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id";

        if ($readingKey !== null) {
            $byKey = LedgerRow::one(
                $selectColumns."
                 WHERE l.work_id = ? AND l.task_kind = ? AND t.context_payload->>'reading_key' = ?
                   AND t.status IN ('pending', 'leased', 'uploaded', 'failed')
                   AND COALESCE(t.error_code, '') NOT IN ('owner_terminal', 'superseded_reading')
                 ORDER BY CASE WHEN t.status IN ('pending', 'leased', 'uploaded') THEN 0 ELSE 1 END ASC,
                          t.created_at DESC,
                          t.id DESC
                 LIMIT 1",
                [$workId, $taskKind, $readingKey],
            );
            if ($byKey !== null) {
                return $byKey;
            }
        }

        if ($sourceUrl !== null) {
            return LedgerRow::one(
                $selectColumns."
                 WHERE l.work_id = ? AND l.task_kind = ? AND t.target_url = ?
                   AND t.status IN ('pending', 'leased', 'uploaded', 'failed')
                   AND COALESCE(t.error_code, '') NOT IN ('owner_terminal', 'superseded_reading')
                 ORDER BY CASE WHEN t.status IN ('pending', 'leased', 'uploaded') THEN 0 ELSE 1 END ASC,
                          t.created_at DESC,
                          t.id DESC
                 LIMIT 1",
                [$workId, $taskKind, $sourceUrl],
            );
        }

        return LedgerRow::one(
            $selectColumns."
             WHERE l.work_id = ? AND l.task_kind = ?
               AND COALESCE(t.error_code, '') NOT IN ('owner_terminal', 'superseded_reading')
             ORDER BY CASE WHEN t.status IN ('pending', 'leased', 'uploaded') THEN 0 ELSE 1 END ASC,
                      t.created_at DESC,
                      t.id DESC
             LIMIT 1",
            [$workId, $taskKind],
        );
    }

    public function countFailedListingTasksForWork(
        string $workId,
        string $taskKind = self::KIND_LISTING_CSV,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): int {
        return $this->aggregateFailedMetric($workId, $taskKind, $sourceUrl, $readingKey, 'count(*)');
    }

    public function countPhysicalClaimsForReading(
        string $workId,
        string $taskKind = self::KIND_LISTING_CSV,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): int {
        return $this->aggregateFailedMetric($workId, $taskKind, $sourceUrl, $readingKey, 'COALESCE(SUM(t.attempts), 0)');
    }

    public function retireMismatchedActiveTask(string $taskId, string $errorCode, string $detail): bool
    {
        return $this->tasks->retireMismatchedActiveTask($taskId, $errorCode, $detail);
    }

    public function markTaskConsumed(string $taskId): void
    {
        $this->transactions->run(function () use ($taskId): void {
            $tasksTable = SchemaTables::table('tasks');
            $updated = DB::update(
                "UPDATE {$tasksTable}
                 SET status = 'consumed',
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status = 'uploaded'",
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
            DB::update(
                "UPDATE {$tasksTable}
                 SET status = 'failed',
                     artifact_ref = NULL,
                     artifact_filename = NULL,
                     artifact_mime = NULL,
                     artifact_size_bytes = NULL,
                     artifact_sha256 = NULL,
                     error_code = ?,
                     error_detail = ?,
                     updated_at = clock_timestamp()
                 WHERE id = ? AND status IN ('uploaded', 'consumed')",
                [$errorCode, $detail, $taskId],
            );
            DB::update(
                'UPDATE prc_browsehub_task_links
                 SET is_active = false,
                     uploaded_blob_id = NULL,
                     updated_at = clock_timestamp()
                 WHERE task_id = ?',
                [$taskId],
            );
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
               AND t.status = 'uploaded'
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
                 SET status = 'consumed',
                     updated_at = clock_timestamp()
                 FROM prc_browsehub_task_links l
                 JOIN prc_process_work w ON w.id = l.work_id
                 WHERE t.id = l.task_id
                   AND t.id = ?
                   AND l.task_kind = ?
                   AND t.status = 'uploaded'
                   AND w.crawl_block_id = ?",
                [$taskId, self::KIND_LISTING_CSV, $crawlBlockId],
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
               AND t.status = 'uploaded'
               AND w.crawl_block_id = ?",
            [self::KIND_LISTING_CSV, $crawlBlockId],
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
               AND t.status = 'uploaded'
               AND w.procurement_id = ?
               AND w.stage = ?
               AND w.state = 'running'
             LIMIT 1",
            [$taskId, self::KIND_DETAIL_PART, $procurementId, $stage],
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
        $updated = DB::update(
            "UPDATE {$tasksTable} t
             SET status = 'failed',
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
               AND t.status = 'uploaded'
               AND w.procurement_id = ?
               AND w.stage = ?
               AND w.state = 'running'",
            [$errorCode, $detail, $taskId, self::KIND_DETAIL_PART, $procurementId, $stage],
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

    public function reconcileTerminalOwnerTasks(int $limit = 50): int
    {
        $bounded = max(1, min(200, $limit));
        $tasksTable = SchemaTables::table('tasks');

        return $this->transactions->run(static function () use ($bounded, $tasksTable): int {
            $count = DB::affectingStatement(
                "WITH doomed AS (
                    SELECT t.id, w.state AS work_state
                    FROM {$tasksTable} t
                    JOIN prc_browsehub_task_links l ON l.task_id = t.id
                    JOIN prc_process_work w ON w.id = l.work_id
                    WHERE t.status IN ('pending', 'leased', 'uploaded')
                      AND w.state IN ('succeeded', 'failed_item', 'cancelled', 'superseded')
                    ORDER BY t.updated_at, t.id
                    LIMIT ?
                    FOR UPDATE OF t SKIP LOCKED
                ),
                updated_tasks AS (
                    UPDATE {$tasksTable} t
                    SET status = 'failed',
                        lease_until = NULL,
                        assigned_workstation_id = NULL,
                        assigned_profile_name = NULL,
                        artifact_ref = NULL,
                        artifact_filename = NULL,
                        artifact_mime = NULL,
                        artifact_size_bytes = NULL,
                        artifact_sha256 = NULL,
                        error_code = 'owner_terminal',
                        error_detail = 'Owning process work reached terminal state: ' || doomed.work_state,
                        updated_at = clock_timestamp()
                    FROM doomed
                    WHERE t.id = doomed.id
                    RETURNING t.id
                )
                UPDATE prc_browsehub_task_links l
                SET is_active = false,
                    uploaded_blob_id = NULL,
                    updated_at = clock_timestamp()
                FROM updated_tasks
                WHERE l.task_id = updated_tasks.id",
                [$bounded],
            );

            return $count;
        });
    }

    /**
     * @param  array<string, mixed>  $contextPayload
     */
    private function enqueueWithLink(
        ProcessUuid $workId,
        ?int $documentId,
        string $taskKind,
        OperationKind $operationKind,
        ?string $platformCode,
        string $sourceUrl,
        ?string $refererUrl,
        ?string $expectedFilename,
        string $routeProfileKey,
        bool $allowHtml,
        int $maxBytes,
        array $contextPayload,
        ?string $taskId,
    ): Task {
        return $this->transactions->run(function () use (
            $workId,
            $documentId,
            $taskKind,
            $operationKind,
            $platformCode,
            $sourceUrl,
            $refererUrl,
            $expectedFilename,
            $routeProfileKey,
            $allowHtml,
            $maxBytes,
            $contextPayload,
            $taskId,
        ): Task {
            LedgerRow::one('SELECT id FROM prc_process_work WHERE id = ? FOR NO KEY UPDATE', [$workId->value]);

            $existing = LedgerRow::one(
                'SELECT task_id FROM prc_browsehub_task_links WHERE work_id = ? AND is_active = true FOR UPDATE',
                [$workId->value],
            );
            if ($existing !== null) {
                $existingTask = $this->tasks->findById($existing->string('task_id'));
                if ($existingTask instanceof Task) {
                    return $existingTask;
                }
            }

            $result = $this->queue->enqueue(new EnqueueTaskRequest(
                consumerKey: 'agelto:'.$taskKind,
                consumerRef: $workId->value,
                idempotencyKey: $workId->value,
                operationKind: $operationKind,
                targetUrl: $sourceUrl,
                routePoolKey: $routeProfileKey,
                namespace: $platformCode,
                refererUrl: $refererUrl,
                allowedRedirectHosts: $this->allowedHosts->resolveForUrl($sourceUrl),
                expectedFilename: $expectedFilename,
                challengeProfileKey: $platformCode,
                allowHtml: $allowHtml,
                maxBytes: $maxBytes,
                contextPayload: $contextPayload,
                taskId: $taskId,
            ));

            DB::affectingStatement(
                'INSERT INTO prc_browsehub_task_links (
                    task_id, work_id, document_id, task_kind, uploaded_blob_id, is_active, created_at, updated_at
                 ) VALUES (?, ?, ?, ?, NULL, true, clock_timestamp(), clock_timestamp())
                 ON CONFLICT (task_id) DO NOTHING',
                [$result->task->id, $workId->value, $documentId, $taskKind],
            );

            return $result->task;
        });
    }

    private function aggregateFailedMetric(
        string $workId,
        string $taskKind,
        ?string $sourceUrl,
        ?string $readingKey,
        string $aggregateSql,
    ): int {
        $tasksTable = SchemaTables::table('tasks');

        if ($readingKey !== null) {
            return LedgerRow::one(
                "SELECT {$aggregateSql}::bigint AS total
                 FROM {$tasksTable} t
                 JOIN prc_browsehub_task_links l ON l.task_id = t.id
                 WHERE l.work_id = ? AND l.task_kind = ? AND t.status = 'failed'
                   AND COALESCE(t.error_code, '') NOT IN ('owner_terminal', 'superseded_reading')
                   AND (
                       t.context_payload->>'reading_key' = ?
                       OR (t.context_payload->>'reading_key' IS NULL AND (?::text IS NULL OR t.target_url = ?))
                   )",
                [$workId, $taskKind, $readingKey, $sourceUrl, $sourceUrl],
            )?->int('total') ?? 0;
        }

        if ($sourceUrl !== null) {
            return LedgerRow::one(
                "SELECT {$aggregateSql}::bigint AS total
                 FROM {$tasksTable} t
                 JOIN prc_browsehub_task_links l ON l.task_id = t.id
                 WHERE l.work_id = ? AND l.task_kind = ? AND t.target_url = ? AND t.status = 'failed'
                   AND COALESCE(t.error_code, '') NOT IN ('owner_terminal', 'superseded_reading')",
                [$workId, $taskKind, $sourceUrl],
            )?->int('total') ?? 0;
        }

        return LedgerRow::one(
            "SELECT {$aggregateSql}::bigint AS total
             FROM {$tasksTable} t
             JOIN prc_browsehub_task_links l ON l.task_id = t.id
             WHERE l.work_id = ? AND l.task_kind = ? AND t.status = 'failed'
               AND COALESCE(t.error_code, '') NOT IN ('owner_terminal', 'superseded_reading')",
            [$workId, $taskKind],
        )?->int('total') ?? 0;
    }
}
