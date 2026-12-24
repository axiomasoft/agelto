<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Listing;

use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportOutcome;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\BrowseHub\ExpectedFormat;
use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Document\BlobIntegrityMismatchException;
use App\Exceptions\Procurement\Network\ResponseDecodeFailed;
use App\Exceptions\Procurement\Network\ResponseLimitExceeded;
use App\Repositories\Procurement\BrowseHub\BrowseHubTaskReadRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\BrowseHub\DesktopAttemptsExhausted;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Network\BrowserProfileCapacity;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Network\ResponseDecoder;
use App\Services\Procurement\Platform\Contracts\DesktopListingTransport;
use App\Services\Procurement\Platform\PlatformChallengeResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Files\MimeDetector;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Domain\Enums\TaskStatus;
use League\Flysystem\FilesystemException;

/**
 * Реализация браузерного транспорта листинга поверх очереди BrowseHub (`bh_tasks` + `prc_browsehub_task_links`).
 * Никаких HTTP/S3 вызовов внутри транзакций БД; дедлайны только от `clock_timestamp()` (`$context->dbNow()`).
 */
final readonly class DesktopBrowserListingTransport implements DesktopListingTransport
{
    public function __construct(private BrowseHubTaskReadRepository $taskReads,
        private AgeltoBrowseHubTasks $tasks,
        private BlobStore $blobs,
        private ResponseDecoder $decoder,
        private PlatformChallengeResolver $challenges,
        private WorkstationSyncService $workstations,
        private ProxyPool $pool,
    ) {}

    public function fetch(
        OutboundRequestPlan $plan,
        ExecutionContext $context,
        string $platformCode,
        string $routeProfileKey,
        ?string $refererUrl = null,
        ?string $expectedFilename = null,
        bool $allowDirect = false,
        int $pollDeferSeconds = 30,
        int $maxAttempts = 3,
        string $taskKind = TaskKind::ListingCsv->value,
        bool $allowHtml = false,
        ?string $expectedFormat = null,
        ?string $readingKey = null,
        array $readingContext = [],
    ): TransportOutcome {
        $context->tick();
        $workId = $context->lease()->workId->value;
        $deferSeconds = max(5, min(300, $pollDeferSeconds));
        $maxFailedTasks = max(1, min(10, $maxAttempts));
        $sourceUrlFilter = $taskKind === TaskKind::DetailPart->value ? $plan->url->reveal() : null;
        $resolvedFormat = $this->resolveExpectedFormat($expectedFormat, $taskKind, $expectedFilename);
        $stageLabel = $this->resolveStageLabel($readingContext, $taskKind);

        $latest = $this->tasks->latestListingTaskForWork($workId->value, $taskKind, $sourceUrlFilter, $readingKey);
        if ($latest !== null) {
            $status = $latest->string('status');
            $taskId = $latest->string('id');

            if (in_array($status, [TaskStatus::Pending->value, TaskStatus::Leased->value], true)) {
                return new TransportDeferred(
                    NetworkDeferralReason::WaitingRemoteJob,
                    $this->remoteDeadline($context),
                );
            }

            if ($status === TaskStatus::Uploaded->value) {
                return $this->consumeUploaded(
                    plan: $plan,
                    context: $context,
                    platformCode: $platformCode,
                    task: $latest,
                    deferSeconds: $deferSeconds,
                    maxFailedTasks: $maxFailedTasks,
                    taskKind: $taskKind,
                    allowHtml: $allowHtml,
                    sourceUrlFilter: $sourceUrlFilter,
                    expectedFormat: $resolvedFormat,
                    readingKey: $readingKey,
                    stageLabel: $stageLabel,
                );
            }

            if ($status === TaskStatus::Failed->value) {
                $errorCode = $latest->nullableString('error_code') ?? 'unknown';
                $failedCount = $this->tasks->countFailedListingTasksForWork($workId->value, $taskKind, $sourceUrlFilter, $readingKey);
                $physicalClaims = $this->tasks->countPhysicalClaimsForReading($workId->value, $taskKind, $sourceUrlFilter, $readingKey);

                if (
                    DesktopTaskError::recoveryOf($errorCode) === FailureRecovery::Permanent
                    || $failedCount >= $maxFailedTasks
                    || $physicalClaims >= $maxFailedTasks
                ) {
                    ProcessLog::deliveryWarning('listing_desktop_blocked', [
                        'stage' => $stageLabel,
                        'platform' => $platformCode,
                        'task_id' => $taskId,
                        'task_kind' => $taskKind,
                        'reason_code' => $errorCode,
                        'failed_tasks' => $failedCount,
                        'physical_claims' => $physicalClaims,
                    ]);

                    return new TransportBlocked(NetworkBlockedReason::PolicyReview);
                }

                // Осмысленный повтор: если задача уже упала с retryable ошибкой (таймаут, обрыв, антибот),
                // но лимит попыток не исчерпан — проверяем наличие профилей и ставим новую задачу.
                return $this->enqueueAndDefer(
                    plan: $plan,
                    context: $context,
                    platformCode: $platformCode,
                    routeProfileKey: $routeProfileKey,
                    refererUrl: $refererUrl,
                    expectedFilename: $expectedFilename,
                    allowDirect: $allowDirect,
                    deferSeconds: $deferSeconds,
                    previousErrorCode: $errorCode,
                    taskKind: $taskKind,
                    allowHtml: $allowHtml,
                    maxAttempts: $maxFailedTasks,
                    expectedFormat: $resolvedFormat,
                    readingKey: $readingKey,
                    readingContext: $readingContext,
                    stageLabel: $stageLabel,
                );
            }
        }

        // Проверяем занятость уникального активного слота work_id другой задачей чтения.
        $activeOther = $this->tasks->activeTaskForWork($workId->value);
        if ($activeOther !== null) {
            $activeStatus = $activeOther->string('status');
            if ($activeStatus === TaskStatus::Leased->value) {
                return new TransportDeferred(
                    NetworkDeferralReason::WaitingRemoteJob,
                    $this->remoteDeadline($context),
                );
            }
            if (in_array($activeStatus, [TaskStatus::Pending->value, TaskStatus::Uploaded->value], true)) {
                $this->tasks->retireMismatchedActiveTask(
                    $activeOther->string('id'),
                    DesktopTaskError::SupersededReading->value,
                    'Active desktop task superseded by a different logical reading.',
                );
            }
        }

        return $this->enqueueAndDefer(
            plan: $plan,
            context: $context,
            platformCode: $platformCode,
            routeProfileKey: $routeProfileKey,
            refererUrl: $refererUrl,
            expectedFilename: $expectedFilename,
            allowDirect: $allowDirect,
            deferSeconds: $deferSeconds,
            previousErrorCode: null,
            taskKind: $taskKind,
            allowHtml: $allowHtml,
            maxAttempts: $maxFailedTasks,
            expectedFormat: $resolvedFormat,
            readingKey: $readingKey,
            readingContext: $readingContext,
            stageLabel: $stageLabel,
        );
    }

    public function hasActiveTaskForUrl(ExecutionContext $context, string $taskKind, string $sourceUrl): bool
    {
        $active = $this->tasks->activeTaskForWork($context->lease()->workId->value->value);
        if ($active === null) {
            return false;
        }

        return $active->string('task_kind') === $taskKind && $active->string('source_url') === $sourceUrl;
    }

    public function reject(ProcessUuid $taskId, string $errorCode, string $detail): void
    {
        $this->tasks->markUploadedRejected($taskId->value, $errorCode, $detail);
    }

    public function consume(ProcessUuid $taskId): void
    {
        $this->tasks->markTaskConsumed($taskId->value);
    }

    /**
     * @param  array<string, mixed>  $readingContext
     */
    private function enqueueAndDefer(
        OutboundRequestPlan $plan,
        ExecutionContext $context,
        string $platformCode,
        string $routeProfileKey,
        ?string $refererUrl,
        ?string $expectedFilename,
        bool $allowDirect,
        int $deferSeconds,
        ?string $previousErrorCode,
        string $taskKind = TaskKind::ListingCsv->value,
        bool $allowHtml = false,
        int $maxAttempts = 3,
        string $expectedFormat = ExpectedFormat::Csv->value,
        ?string $readingKey = null,
        array $readingContext = [],
        string $stageLabel = StageCode::Listing->value,
    ): TransportOutcome {
        $profiles = BrowserProfileCapacity::forRoute($this->taskReads, $this->workstations, $platformCode, $routeProfileKey, $allowDirect);
        if ($profiles->profiles === 0) {
            ProcessLog::deliveryWarning('listing_desktop_deferred', [
                'stage' => $stageLabel,
                'platform' => $platformCode,
                'task_kind' => $taskKind,
                'route_profile_key' => $routeProfileKey,
                'reason_code' => 'no_eligible_desktop_profile',
            ]);

            return new TransportDeferred(
                NetworkDeferralReason::NoRoute,
                $this->retryAfter($context, $deferSeconds),
            );
        }

        $workId = $context->lease()->workId->value;
        $crawlBlockId = $this->taskReads->listingBlockId($workId->value);

        $sourceUrl = $plan->url->reveal();
        $defaultFilename = match ($expectedFormat) {
            ExpectedFormat::Rss->value, ExpectedFormat::Xml->value => $taskKind === TaskKind::DetailPart->value ? 'detail-part.xml' : 'listing.xml',
            ExpectedFormat::Html->value => 'detail-part.html',
            default => 'listing.csv',
        };
        $reason = $previousErrorCode !== null && DesktopTaskError::recoveryOf($previousErrorCode) === FailureRecovery::RetryAfterPause
            ? NetworkDeferralReason::RateLimit
            : NetworkDeferralReason::WaitingRemoteJob;

        $contextPayload = [
            'initial_delay_seconds' => $reason === NetworkDeferralReason::RateLimit ? $deferSeconds : 0,
            'retry_pause_seconds' => $deferSeconds,
            'schema_version' => 2,
            'crawl_block_id' => $crawlBlockId,
            'url_hash' => hash('sha256', $sourceUrl),
            'charset_default' => $plan->profile->charsetDefault,
            'allow_direct' => $allowDirect,
            'task_kind' => $taskKind,
            'stage' => $stageLabel,
            'expected_format' => $expectedFormat,
            'max_attempts' => max(1, min(10, $maxAttempts)),
            ...($readingKey !== null ? ['reading_key' => $readingKey] : []),
            ...($readingContext !== [] ? ['reading' => $readingContext] : []),
        ];
        try {
            $this->pool->enqueueBrowser($context->lease(), $profiles, fn () => $this->tasks->enqueueTextTaskForWork(
                workId: $workId,
                platformCode: $platformCode,
                sourceUrl: $sourceUrl,
                refererUrl: $refererUrl,
                expectedFilename: $expectedFilename ?? $defaultFilename,
                routeProfileKey: $routeProfileKey,
                maxBytes: $plan->profile->maxEntityBytes,
                contextPayload: $contextPayload,
                taskKind: $taskKind,
                lease: $context->lease(),
                allowHtml: $allowHtml,
            ));
        } catch (DesktopAttemptsExhausted) {
            return new TransportBlocked(NetworkBlockedReason::PolicyReview);
        }

        return new TransportDeferred($reason, $reason === NetworkDeferralReason::WaitingRemoteJob
            ? $this->remoteDeadline($context)
            : $this->retryAfter($context, $deferSeconds));
    }

    private function consumeUploaded(
        OutboundRequestPlan $plan,
        ExecutionContext $context,
        string $platformCode,
        LedgerRow $task,
        int $deferSeconds,
        int $maxFailedTasks,
        string $taskKind = TaskKind::ListingCsv->value,
        bool $allowHtml = false,
        ?string $sourceUrlFilter = null,
        string $expectedFormat = ExpectedFormat::Csv->value,
        ?string $readingKey = null,
        string $stageLabel = StageCode::Listing->value,
    ): TransportOutcome {
        $taskId = $task->string('id');
        $workId = $context->lease()->workId->value->value;
        $blobId = $task->nullableString('uploaded_blob_id');
        if ($blobId === null) {
            return $this->rejectUploadedAndDecide(
                taskId: $taskId,
                workId: $workId,
                platformCode: $platformCode,
                errorCode: 'uploaded_blob_invariant_violation',
                detail: 'Uploaded desktop task is missing uploaded_blob_id metadata.',
                context: $context,
                deferSeconds: $deferSeconds,
                maxFailedTasks: $maxFailedTasks,
                reason: NetworkDeferralReason::DependencyUnavailable,
                taskKind: $taskKind,
                sourceUrlFilter: $sourceUrlFilter,
                readingKey: $readingKey,
                stageLabel: $stageLabel,
            );
        }

        $blobRow = $this->taskReads->uploadedBlob($blobId);
        if ($blobRow === null) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, new ArtifactUnavailable('Desktop uploaded blob record missing.'));

            return $this->rejectUploadedAndDecide(
                taskId: $taskId,
                workId: $workId,
                platformCode: $platformCode,
                errorCode: 'uploaded_blob_missing',
                detail: 'Desktop uploaded blob record no longer exists.',
                context: $context,
                deferSeconds: $deferSeconds,
                maxFailedTasks: $maxFailedTasks,
                reason: NetworkDeferralReason::StorageUnavailable,
                taskKind: $taskKind,
                sourceUrlFilter: $sourceUrlFilter,
                readingKey: $readingKey,
                stageLabel: $stageLabel,
            );
        }
        if ($blobRow->nullableString('deletion_marked_at') !== null) {
            return $this->rejectUploadedAndDecide(
                taskId: $taskId,
                workId: $workId,
                platformCode: $platformCode,
                errorCode: 'uploaded_blob_deleted',
                detail: 'Desktop uploaded blob was marked for deletion.',
                context: $context,
                deferSeconds: $deferSeconds,
                maxFailedTasks: $maxFailedTasks,
                reason: NetworkDeferralReason::StorageUnavailable,
                taskKind: $taskKind,
                sourceUrlFilter: $sourceUrlFilter,
                readingKey: $readingKey,
                stageLabel: $stageLabel,
            );
        }

        $blob = ArtifactRepository::reference($blobRow);
        $recordedSize = $task->nullableInt('uploaded_size_bytes');
        $recordedSha = $task->nullableString('uploaded_sha256_hex');
        $maxBytes = $plan->profile->maxEntityBytes;

        if (
            $recordedSize === null
            || $recordedSha === null
            || $blob->sizeBytes !== $recordedSize
            || $blob->hash->hex !== $recordedSha
            || $blob->sizeBytes < 1
            || $blob->sizeBytes > $maxBytes
        ) {
            return $this->rejectUploadedAndDecide(
                taskId: $taskId,
                workId: $workId,
                platformCode: $platformCode,
                errorCode: 'uploaded_blob_integrity_mismatch',
                detail: 'Uploaded listing blob metadata disagreed with task record or profile max_entity_bytes.',
                context: $context,
                deferSeconds: $deferSeconds,
                maxFailedTasks: $maxFailedTasks,
                reason: NetworkDeferralReason::DependencyUnavailable,
                taskKind: $taskKind,
                sourceUrlFilter: $sourceUrlFilter,
                readingKey: $readingKey,
                stageLabel: $stageLabel,
            );
        }

        try {
            $rawBytes = $this->blobs->readVerifiedBytes($blob, $maxBytes, $context);
        } catch (BlobIntegrityMismatchException $mismatch) {
            return $this->rejectUploadedAndDecide(
                taskId: $taskId,
                workId: $workId,
                platformCode: $platformCode,
                errorCode: 'stored_blob_integrity_mismatch',
                detail: $mismatch->getMessage(),
                context: $context,
                deferSeconds: $deferSeconds,
                maxFailedTasks: $maxFailedTasks,
                reason: NetworkDeferralReason::DependencyUnavailable,
                taskKind: $taskKind,
                sourceUrlFilter: $sourceUrlFilter,
                readingKey: $readingKey,
                stageLabel: $stageLabel,
            );
        } catch (ArtifactUnavailable|FilesystemException $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            return new TransportDeferred(
                NetworkDeferralReason::StorageUnavailable,
                $this->retryAfter($context, $deferSeconds),
            );
        }

        $prefix = substr($rawBytes, 0, 8192);
        $normalizedPrefix = str_starts_with($prefix, "\xEF\xBB\xBF") ? substr($prefix, 3) : $prefix;
        $detectedMime = MimeDetector::of($prefix);
        $platform = new PlatformCode($platformCode);
        $disallowedHtml = ! $allowHtml && (
            in_array($detectedMime, ['text/html', 'application/xhtml+xml'], true)
            || preg_match('/^\s*(?:<!doctype\s+html|<html|<head|<body|<form)\b/i', $normalizedPrefix) === 1
        );
        if ($disallowedHtml || $this->challenges->isChallengeHtml($prefix, $platform)) {
            return $this->rejectUploadedAndDecide(
                taskId: $taskId,
                workId: $workId,
                platformCode: $platformCode,
                errorCode: DesktopTaskError::AntibotOrHtmlPayload->value,
                detail: 'Uploaded desktop payload failed HTML/antibot challenge inspection.',
                context: $context,
                deferSeconds: max($deferSeconds, 30),
                maxFailedTasks: $maxFailedTasks,
                reason: NetworkDeferralReason::RateLimit,
                taskKind: $taskKind,
                sourceUrlFilter: $sourceUrlFilter,
                readingKey: $readingKey,
                stageLabel: $stageLabel,
            );
        }

        $taskFormat = $this->taskExpectedFormat($task, $expectedFormat);
        $recordedMime = $task->nullableString('uploaded_mime');
        $fallbackMime = match ($taskFormat) {
            ExpectedFormat::Rss->value => 'application/rss+xml',
            ExpectedFormat::Xml->value => 'application/xml',
            ExpectedFormat::Html->value => $detectedMime !== '' ? $detectedMime : 'text/html',
            default => 'text/csv',
        };
        $contentTypeForDecode = $recordedMime !== null && $recordedMime !== '' ? $recordedMime : $fallbackMime;

        try {
            $decoded = $this->decoder->decode($rawBytes, $contentTypeForDecode, $plan->profile);
        } catch (ResponseLimitExceeded $overflow) {
            $this->tasks->markUploadedRejected($taskId, DesktopTaskError::MaxBytesExceeded->value, $overflow->getMessage());

            return new TransportBlocked(NetworkBlockedReason::PolicyReview);
        } catch (ResponseDecodeFailed $decodeError) {
            return $this->rejectUploadedAndDecide(
                taskId: $taskId,
                workId: $workId,
                platformCode: $platformCode,
                errorCode: 'text_decode_failed',
                detail: $decodeError->getMessage(),
                context: $context,
                deferSeconds: $deferSeconds,
                maxFailedTasks: $maxFailedTasks,
                reason: NetworkDeferralReason::AttemptsExhausted,
                taskKind: $taskKind,
                sourceUrlFilter: $sourceUrlFilter,
                readingKey: $readingKey,
                stageLabel: $stageLabel,
            );
        }

        // Проверяем challenge/transient HTML уже на декодированном UTF-8 теле целиком:
        // это ловит Windows-1251 страницы ошибок и не блокирует валидные карточки >8 KiB.
        if (
            $this->challenges->isChallengeHtml($decoded->utf8, $platform)
            || $this->challenges->isTransientErrorHtml($decoded->utf8, $platform)
        ) {
            return $this->rejectUploadedAndDecide(
                taskId: $taskId,
                workId: $workId,
                platformCode: $platformCode,
                errorCode: DesktopTaskError::AntibotOrHtmlPayload->value,
                detail: 'Uploaded desktop payload failed decoded HTML/antibot challenge inspection.',
                context: $context,
                deferSeconds: max($deferSeconds, 30),
                maxFailedTasks: $maxFailedTasks,
                reason: NetworkDeferralReason::RateLimit,
                taskKind: $taskKind,
                sourceUrlFilter: $sourceUrlFilter,
                readingKey: $readingKey,
                stageLabel: $stageLabel,
            );
        }

        $baseMime = strtolower(trim((string) preg_replace('/;.*$/', '', $contentTypeForDecode)));
        if ($baseMime === '') {
            $baseMime = $fallbackMime;
        }
        $envelopeContentType = match ($taskFormat) {
            ExpectedFormat::Rss->value => preg_match('/(?:rss|xml)/i', $baseMime) === 1 ? $baseMime.'; charset=utf-8' : 'application/rss+xml; charset=utf-8',
            ExpectedFormat::Xml->value => preg_match('/xml/i', $baseMime) === 1 ? $baseMime.'; charset=utf-8' : 'application/xml; charset=utf-8',
            ExpectedFormat::Html->value => $baseMime.'; charset=utf-8',
            default => 'text/csv; charset=utf-8',
        };

        $envelope = new ResponseEnvelope(
            status: 200,
            headers: ['content-type' => [$envelopeContentType]],
            body: $decoded,
            wireBytes: strlen($rawBytes),
            decodedBytes: strlen($decoded->utf8),
        );

        return new TransportSucceeded($envelope, new ProcessUuid($taskId));
    }

    private function rejectUploadedAndDecide(
        string $taskId,
        string $workId,
        string $platformCode,
        string $errorCode,
        string $detail,
        ExecutionContext $context,
        int $deferSeconds,
        int $maxFailedTasks,
        NetworkDeferralReason $reason,
        string $taskKind = TaskKind::ListingCsv->value,
        ?string $sourceUrlFilter = null,
        ?string $readingKey = null,
        string $stageLabel = StageCode::Listing->value,
    ): TransportOutcome {
        $this->tasks->markUploadedRejected($taskId, $errorCode, $detail);
        $failedCount = $this->tasks->countFailedListingTasksForWork($workId, $taskKind, $sourceUrlFilter, $readingKey);
        $physicalClaims = $this->tasks->countPhysicalClaimsForReading($workId, $taskKind, $sourceUrlFilter, $readingKey);

        ProcessLog::deliveryWarning('listing_desktop_rejected', [
            'stage' => $stageLabel,
            'platform' => $platformCode,
            'task_id' => $taskId,
            'task_kind' => $taskKind,
            'reason_code' => $errorCode,
            'failed_tasks' => $failedCount,
            'physical_claims' => $physicalClaims,
        ]);

        if ($failedCount >= $maxFailedTasks || $physicalClaims >= $maxFailedTasks) {
            return new TransportBlocked(NetworkBlockedReason::PolicyReview);
        }

        return new TransportDeferred($reason, $this->retryAfter($context, $deferSeconds));
    }

    private function resolveExpectedFormat(?string $expectedFormat, string $taskKind, ?string $expectedFilename): string
    {
        if ($expectedFormat !== null && in_array($expectedFormat, [ExpectedFormat::Csv->value, ExpectedFormat::Rss->value, ExpectedFormat::Html->value, ExpectedFormat::Xml->value], true)) {
            return $expectedFormat;
        }
        if ($taskKind === TaskKind::DetailPart->value) {
            return $expectedFilename !== null && str_ends_with(strtolower($expectedFilename), '.xml') ? ExpectedFormat::Xml->value : ExpectedFormat::Html->value;
        }
        if ($expectedFilename !== null && (str_ends_with(strtolower($expectedFilename), '.xml') || str_ends_with(strtolower($expectedFilename), '.rss'))) {
            return ExpectedFormat::Rss->value;
        }

        return ExpectedFormat::Csv->value;
    }

    private function taskExpectedFormat(LedgerRow $task, string $fallback): string
    {
        $raw = $task->nullableString('context_payload');
        if ($raw !== null && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && is_string($decoded['expected_format'] ?? null)
                && in_array($decoded['expected_format'], [ExpectedFormat::Csv->value, ExpectedFormat::Rss->value, ExpectedFormat::Html->value, ExpectedFormat::Xml->value], true)) {
                return $decoded['expected_format'];
            }
        }

        return $fallback;
    }

    /** @param array<string, mixed> $readingContext */
    private function resolveStageLabel(array $readingContext, string $taskKind): string
    {
        $stage = $readingContext['stage'] ?? null;
        if (is_string($stage) && $stage !== '') {
            return $stage;
        }

        return $taskKind === TaskKind::DetailPart->value ? StageCode::Detail->value : StageCode::Listing->value;
    }

    // Uploaded/failed будят владельца через TaskLifecycleObserver. Страховка с jitter финализатора ≤ 60 с.
    private function remoteDeadline(ExecutionContext $context): RetryAt
    {
        return $this->retryAfter($context, 54);
    }

    private function retryAfter(ExecutionContext $context, int $seconds): RetryAt
    {
        return new RetryAt($context->dbNow()->value->add(new \DateInterval('PT'.$seconds.'S')));
    }
}
