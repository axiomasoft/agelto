<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Repositories\Procurement\BrowseHub\BrowseHubTaskReadRepository;
use App\Repositories\Procurement\BrowseHub\BrowseHubTaskRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Support\Telemetry\TraceId;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Application\Tasks\TaskQueueService;
use BrowseHub\Contracts\Routing\AllowedHostsResolver;
use BrowseHub\Domain\Dto\EnqueueTaskRequest;
use BrowseHub\Domain\Enums\OperationKind;
use BrowseHub\Infrastructure\Eloquent\Task;
use BrowseHub\Infrastructure\Repositories\TaskRepository;

/**
 * Host adapter bridging Process Core stages and `prc_browsehub_task_links` to `BrowseHub` services.
 */
final readonly class AgeltoBrowseHubTasks
{
    public const string KIND_DOCUMENT = TaskKind::Document->value;

    public const string KIND_LISTING_CSV = TaskKind::ListingCsv->value;

    public const string KIND_DETAIL_PART = TaskKind::DetailPart->value;

    public function __construct(
        private ProcessTransaction $transactions,
        private TaskQueueService $queue,
        private TaskRepository $tasks,
        private BrowseHubTaskReadRepository $queries,
        private BrowseHubTaskRepository $links,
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
        ?ExecutionLease $lease = null,
        ?int $accessDescriptorVersion = null,
    ): Task {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('BrowseHub document max_bytes must be positive.');
        }

        $context = ['max_attempts' => max(1, min(10, $maxAttempts))];
        if ($accessDescriptorVersion !== null) {
            $context['access_descriptor_version'] = $accessDescriptorVersion;
        }

        return $this->enqueueWithLink(
            workId: $workId,
            documentId: $documentId,
            taskKind: self::KIND_DOCUMENT,
            operationKind: OperationKind::FetchBinary,
            platformCode: $this->queries->documentPlatform($documentId) ?? throw new \LogicException('Missing document platform.'),
            sourceUrl: $sourceUrl,
            refererUrl: $refererUrl,
            expectedFilename: $expectedFilename,
            routeProfileKey: $routeProfileKey,
            allowHtml: false,
            maxBytes: $maxBytes,
            contextPayload: $context,
            taskId: $taskId,
            lease: $lease,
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
        ?ExecutionLease $lease = null,
        ?bool $allowHtml = null,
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
            allowHtml: $allowHtml ?? ($taskKind === self::KIND_DETAIL_PART),
            maxBytes: $maxBytes,
            contextPayload: $contextPayload,
            taskId: $taskId,
            lease: $lease,
        );
    }

    public function hasEligibleDownloadProfile(string $routeProfileKey, string $platformCode, bool $allowDirect = false): bool
    {
        foreach ($this->queries->appliedProfiles($platformCode) as $binding) {
            // Воркер запрашивает пул станции. Один маршрут может обслуживать несколько пулов.
            $eligibility = $this->workstations->checkClaimEligibility(
                $binding->string('workstation_id'),
                $binding->string('profile_name'),
                $binding->nullableString('route_pool_key'),
            );

            if ($eligibility['eligible']
                && in_array($routeProfileKey, $eligibility['pool_keys'], true)
                && ($eligibility['namespace'] === $platformCode || $eligibility['namespace'] === null || $eligibility['namespace'] === '')
                && ($allowDirect || ! $eligibility['direct_only'])) {
                return true;
            }
        }

        return false;
    }

    public function activeTaskForWork(string $workId): ?LedgerRow
    {
        return $this->queries->activeTaskForWork($workId);
    }

    public function latestTaskForWork(string $workId): ?LedgerRow
    {
        return $this->queries->latestTaskForWork($workId);
    }

    public function taskStatus(?string $taskId, string $workId): ?string
    {
        return $this->queries->taskStatus($taskId, $workId);
    }

    public function latestListingTaskForWork(
        string $workId,
        string $taskKind = self::KIND_LISTING_CSV,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): ?LedgerRow {
        return $this->queries->latestListingTaskForWork($workId, $taskKind, $sourceUrl, $readingKey);
    }

    public function countFailedListingTasksForWork(
        string $workId,
        string $taskKind = self::KIND_LISTING_CSV,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): int {
        return $this->queries->countFailedListingTasksForWork($workId, $taskKind, $sourceUrl, $readingKey);
    }

    public function countPhysicalClaimsForReading(
        string $workId,
        string $taskKind = self::KIND_LISTING_CSV,
        ?string $sourceUrl = null,
        ?string $readingKey = null,
    ): int {
        return $this->queries->countPhysicalClaimsForReading($workId, $taskKind, $sourceUrl, $readingKey);
    }

    public function markTaskConsumed(string $taskId): void
    {
        $this->links->markTaskConsumed($taskId);
    }

    public function markUploadedRejected(string $taskId, string $errorCode, string $detail): void
    {
        $this->links->markUploadedRejected($taskId, $errorCode, $detail);
    }

    public function markConsumedLocked(string $workId, string $blobId): void
    {
        $this->links->markConsumedLocked($workId, $blobId);
    }

    public function markListingConsumedLocked(string $crawlBlockId, ?string $taskId = null): void
    {
        $this->links->markListingConsumedLocked($crawlBlockId, $taskId);
    }

    public function markDetailTaskConsumedForProcurementLocked(int $procurementId, string $stage, string $taskId): void
    {
        $this->links->markDetailTaskConsumedForProcurementLocked($procurementId, $stage, $taskId);
    }

    public function markDetailTaskRejectedForProcurementLocked(
        int $procurementId,
        string $stage,
        string $taskId,
        string $errorCode,
        string $detail,
    ): void {
        $this->links->markDetailTaskRejectedForProcurementLocked($procurementId, $stage, $taskId, $errorCode, $detail);
    }

    public function reconcileTerminalOwnerTasks(int $limit = 50): int
    {
        return $this->links->reconcileTerminalOwnerTasks($limit);
    }

    public function retireChangedDocumentTask(string $taskId, int $documentId, ExecutionLease $lease): bool
    {
        return $this->transactions->run(function () use ($taskId, $documentId, $lease): bool {
            if ($this->links->lockActiveTaskId($lease->workId->value->value, $documentId, $lease) !== $taskId) {
                return false;
            }

            return $this->tasks->retireMismatchedActiveTask($taskId, 'descriptor_changed', 'Document download descriptor changed.');
        });
    }

    public function retireMismatchedActiveTask(string $taskId, string $errorCode, string $detail): bool
    {
        return $this->tasks->retireMismatchedActiveTask($taskId, $errorCode, $detail);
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
        ?ExecutionLease $lease,
    ): Task {
        if ($lease !== null && $this->queries->activeTaskForWork($workId->value) === null) {
            app(ProxyPool::class)->acquire($lease);
        }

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
            $lease,
        ): Task {
            $activeTaskId = $this->links->lockActiveTaskId($workId->value, $documentId, $lease);
            $readingKey = is_string($contextPayload['reading_key'] ?? null) ? $contextPayload['reading_key'] : null;
            if ($activeTaskId !== null) {
                $existingTask = $this->tasks->findById($activeTaskId);
                $link = $this->queries->linkForTask($activeTaskId);
                if (! $existingTask instanceof Task || $link === null
                    || $link->string('task_kind') !== $taskKind || $link->nullableInt('document_id') !== $documentId
                    || $existingTask->consumer_ref !== $workId->value || $existingTask->consumer_key !== TaskKind::consumerKeyFor($taskKind)
                    || ($documentId === null && (($existingTask->context_payload['reading_key'] ?? null) !== $readingKey
                        || ($readingKey === null && $existingTask->target_url !== $sourceUrl)))) {
                    throw new \LogicException('Active BrowseHub task belongs to another reading.');
                }

                return $existingTask;
            }

            // Выдачи одной операции распределяются по нескольким задачам. На повторную
            // постановку передаём только остаток, пока владелец закрыт для других писателей.
            if ($documentId === null && is_int($contextPayload['max_attempts'] ?? null)) {
                $limit = max(1, min(10, $contextPayload['max_attempts']));
                $url = $taskKind === self::KIND_DETAIL_PART ? $sourceUrl : null;
                $spent = $this->queries->countPhysicalClaimsForReading($workId->value, $taskKind, $url, $readingKey);
                if ($spent >= $limit || $this->queries->countFailedListingTasksForWork($workId->value, $taskKind, $url, $readingKey) >= $limit) {
                    throw new DesktopAttemptsExhausted;
                }
                $contextPayload['max_attempts'] = $limit - $spent;
            }

            if (TraceId::normalize($contextPayload['trace_id'] ?? null) === null && ($traceId = TraceId::current()) !== null) {
                $candidate = [...$contextPayload, 'trace_id' => $traceId];
                try {
                    if (strlen(json_encode($candidate, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) <= 65536) {
                        $contextPayload = $candidate;
                    }
                } catch (\JsonException) {
                    // Preserve original payload if encoding fails.
                }
            }

            $result = $this->queue->enqueue(new EnqueueTaskRequest(
                consumerKey: TaskKind::consumerKeyFor($taskKind),
                consumerRef: $workId->value,
                idempotencyKey: $workId->value,
                operationKind: $operationKind,
                targetUrl: $sourceUrl,
                routePoolKey: $routeProfileKey,
                namespace: $platformCode,
                refererUrl: $refererUrl,
                allowedRedirectHosts: $this->allowedHosts->resolveForUrl($sourceUrl, new Task(['namespace' => $platformCode])),
                expectedFilename: $expectedFilename,
                challengeProfileKey: $platformCode,
                allowHtml: $allowHtml,
                maxBytes: $maxBytes,
                contextPayload: $contextPayload,
                taskId: $taskId,
            ));

            $this->links->linkTask($result->task->id, $workId->value, $documentId, $taskKind);

            return $result->task;
        });
    }
}
