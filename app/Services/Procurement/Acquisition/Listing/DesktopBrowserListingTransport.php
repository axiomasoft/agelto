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
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Document\BlobIntegrityMismatchException;
use App\Exceptions\Procurement\Network\ResponseDecodeFailed;
use App\Exceptions\Procurement\Network\ResponseLimitExceeded;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\DesktopDownloadTaskRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Network\ResponseDecoder;
use App\Services\Procurement\Platform\Contracts\DesktopListingTransport;
use App\Services\Procurement\Platform\PlatformChallengeResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use App\Support\Files\MimeDetector;
use League\Flysystem\FilesystemException;

/**
 * Реализация браузерного транспорта листинга поверх очереди `prc_desktop_download_tasks`.
 * Никаких HTTP/S3 вызовов внутри транзакций БД; дедлайны только от `clock_timestamp()` (`$context->dbNow()`).
 */
final readonly class DesktopBrowserListingTransport implements DesktopListingTransport
{
    /** @var list<string> */
    private const array NON_RETRYABLE_ERROR_CODES = [
        'max_bytes_exceeded',
        'redirect_disallowed',
        'protect_quarantined',
        'http_404',
    ];

    /** @var list<string> */
    private const array RATE_LIMIT_ERROR_CODES = [
        'anubis_blocked',
        'anubis_or_html_payload',
        'http_403',
        'http_429',
    ];

    public function __construct(
        private DesktopDownloadTaskRepository $tasks,
        private DesktopWorkstationSyncService $workstations,
        private BlobStore $blobs,
        private ResponseDecoder $decoder,
        private PlatformChallengeResolver $challenges,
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
        string $taskKind = 'listing_csv',
        bool $allowHtml = false,
    ): TransportOutcome {
        $context->tick();
        $workId = $context->lease()->workId->value;
        $deferSeconds = max(5, min(300, $pollDeferSeconds));
        $maxFailedTasks = max(1, min(10, $maxAttempts));
        $sourceUrlFilter = $taskKind === 'detail_part' ? $plan->url->reveal() : null;

        $latest = $this->tasks->latestListingTaskForWork($workId->value, $taskKind, $sourceUrlFilter);
        if ($latest !== null) {
            $status = $latest->string('status');
            $taskId = $latest->string('id');

            if (in_array($status, ['pending', 'leased'], true)) {
                return new TransportDeferred(
                    NetworkDeferralReason::WaitingRemoteJob,
                    $this->retryAfter($context, $deferSeconds),
                );
            }

            if ($status === 'uploaded') {
                return $this->consumeUploaded($plan, $context, $platformCode, $latest, $deferSeconds, $maxFailedTasks, $taskKind, $allowHtml, $sourceUrlFilter);
            }

            if ($status === 'failed') {
                $errorCode = $latest->nullableString('error_code') ?? 'unknown';
                $failedCount = $this->tasks->countFailedListingTasksForWork($workId->value, $taskKind, $sourceUrlFilter);

                if (in_array($errorCode, self::NON_RETRYABLE_ERROR_CODES, true) || $failedCount >= $maxFailedTasks) {
                    ProcessLog::deliveryWarning('listing_desktop_blocked', [
                        'stage' => $taskKind === 'detail_part' ? 'detail' : 'listing',
                        'platform' => $platformCode,
                        'task_id' => $taskId,
                        'task_kind' => $taskKind,
                        'reason_code' => $errorCode,
                        'failed_tasks' => $failedCount,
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
        );
    }

    public function reject(ProcessUuid $taskId, string $errorCode, string $detail): void
    {
        $this->tasks->markUploadedRejected($taskId->value, $errorCode, $detail);
    }

    public function consume(ProcessUuid $taskId): void
    {
        $this->tasks->markTaskConsumed($taskId->value);
    }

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
        string $taskKind = 'listing_csv',
    ): TransportDeferred {
        if (! $this->workstations->hasEligibleDownloadProfile($routeProfileKey, $allowDirect)) {
            ProcessLog::deliveryWarning('listing_desktop_deferred', [
                'stage' => $taskKind === 'detail_part' ? 'detail' : 'listing',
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
        $crawlBlockId = LedgerRow::one(
            'SELECT crawl_block_id FROM prc_process_work WHERE id = ?',
            [$workId->value],
        )?->nullableString('crawl_block_id');

        $sourceUrl = $plan->url->reveal();
        $defaultFilename = $taskKind === 'detail_part' ? 'detail-part.html' : 'listing.csv';
        $this->tasks->enqueueListingCsvForWork(
            workId: $workId,
            platformCode: $platformCode,
            sourceUrl: $sourceUrl,
            refererUrl: $refererUrl,
            expectedFilename: $expectedFilename ?? $defaultFilename,
            routeProfileKey: $routeProfileKey,
            maxBytes: $plan->profile->maxEntityBytes,
            contextPayload: [
                'crawl_block_id' => $crawlBlockId,
                'attempt_id' => $context->lease()->attemptId->value,
                'url_hash' => hash('sha256', $sourceUrl),
                'charset_default' => $plan->profile->charsetDefault,
                'allow_direct' => $allowDirect,
                'task_kind' => $taskKind,
            ],
            taskKind: $taskKind,
        );

        $reason = $previousErrorCode !== null && in_array($previousErrorCode, self::RATE_LIMIT_ERROR_CODES, true)
            ? NetworkDeferralReason::RateLimit
            : NetworkDeferralReason::WaitingRemoteJob;

        return new TransportDeferred($reason, $this->retryAfter($context, $deferSeconds));
    }

    private function consumeUploaded(
        OutboundRequestPlan $plan,
        ExecutionContext $context,
        string $platformCode,
        LedgerRow $task,
        int $deferSeconds,
        int $maxFailedTasks,
        string $taskKind = 'listing_csv',
        bool $allowHtml = false,
        ?string $sourceUrlFilter = null,
    ): TransportOutcome {
        $taskId = $task->string('id');
        $workId = $context->lease()->workId->value->value;
        $blobId = $task->nullableString('uploaded_blob_id');
        if ($blobId === null) {
            return new TransportDeferred(
                NetworkDeferralReason::DependencyUnavailable,
                $this->retryAfter($context, $deferSeconds),
            );
        }

        $blobRow = LedgerRow::one(
            "SELECT *, encode(content_hash, 'hex') AS hash
             FROM prc_document_blobs
             WHERE id = ? AND deletion_marked_at IS NULL",
            [$blobId],
        );
        if ($blobRow === null) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, new ArtifactUnavailable('Desktop uploaded listing blob missing.'));

            return new TransportDeferred(
                NetworkDeferralReason::DependencyUnavailable,
                $this->retryAfter($context, $deferSeconds),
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
            );
        } catch (ArtifactUnavailable|FilesystemException $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            return new TransportDeferred(
                NetworkDeferralReason::DependencyUnavailable,
                $this->retryAfter($context, $deferSeconds),
            );
        }

        $prefix = substr($rawBytes, 0, 8192);
        $detectedMime = MimeDetector::of($prefix);
        $platform = new PlatformCode($platformCode);
        $disallowedHtml = ! $allowHtml && (
            in_array($detectedMime, ['text/html', 'application/xhtml+xml'], true)
            || preg_match('/^\s*(?:<!doctype\s+html|<html|<head|<body|<form)\b/i', $prefix) === 1
        );
        if (
            $disallowedHtml
            || $this->challenges->isChallengeHtml($prefix, $platform)
            || $this->challenges->isTransientErrorHtml($prefix, $platform)
        ) {
            return $this->rejectUploadedAndDecide(
                taskId: $taskId,
                workId: $workId,
                platformCode: $platformCode,
                errorCode: 'anubis_or_html_payload',
                detail: 'Uploaded desktop payload failed HTML/Anubis challenge inspection.',
                context: $context,
                deferSeconds: max($deferSeconds, 30),
                maxFailedTasks: $maxFailedTasks,
                reason: NetworkDeferralReason::RateLimit,
                taskKind: $taskKind,
                sourceUrlFilter: $sourceUrlFilter,
            );
        }

        $recordedMime = $task->nullableString('uploaded_mime');
        $fallbackMime = $taskKind === 'detail_part'
            ? ($detectedMime !== '' ? $detectedMime : 'text/html')
            : 'text/csv';
        $contentTypeForDecode = $recordedMime !== null && $recordedMime !== '' ? $recordedMime : $fallbackMime;

        try {
            $decoded = $this->decoder->decode($rawBytes, $contentTypeForDecode, $plan->profile);
        } catch (ResponseLimitExceeded $overflow) {
            $this->tasks->markUploadedRejected($taskId, 'max_bytes_exceeded', $overflow->getMessage());

            return new TransportBlocked(NetworkBlockedReason::PolicyReview);
        } catch (ResponseDecodeFailed $decodeError) {
            return $this->rejectUploadedAndDecide(
                taskId: $taskId,
                workId: $workId,
                platformCode: $platformCode,
                errorCode: 'csv_decode_failed',
                detail: $decodeError->getMessage(),
                context: $context,
                deferSeconds: $deferSeconds,
                maxFailedTasks: $maxFailedTasks,
                reason: NetworkDeferralReason::AttemptsExhausted,
                taskKind: $taskKind,
                sourceUrlFilter: $sourceUrlFilter,
            );
        }

        $baseMime = preg_replace('/;.*$/', '', trim($contentTypeForDecode)) ?: $fallbackMime;
        $envelopeContentType = $taskKind === 'detail_part'
            ? $baseMime.'; charset=utf-8'
            : 'text/csv; charset=utf-8';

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
        string $taskKind = 'listing_csv',
        ?string $sourceUrlFilter = null,
    ): TransportOutcome {
        $this->tasks->markUploadedRejected($taskId, $errorCode, $detail);
        $failedCount = $this->tasks->countFailedListingTasksForWork($workId, $taskKind, $sourceUrlFilter);

        ProcessLog::deliveryWarning('listing_desktop_rejected', [
            'stage' => $taskKind === 'detail_part' ? 'detail' : 'listing',
            'platform' => $platformCode,
            'task_id' => $taskId,
            'task_kind' => $taskKind,
            'reason_code' => $errorCode,
            'failed_tasks' => $failedCount,
        ]);

        if ($failedCount >= $maxFailedTasks) {
            return new TransportBlocked(NetworkBlockedReason::PolicyReview);
        }

        return new TransportDeferred($reason, $this->retryAfter($context, $deferSeconds));
    }

    private function retryAfter(ExecutionContext $context, int $seconds): RetryAt
    {
        return new RetryAt($context->dbNow()->value->add(new \DateInterval('PT'.$seconds.'S')));
    }
}
