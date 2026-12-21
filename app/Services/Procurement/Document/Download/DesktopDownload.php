<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Download;

use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Document\BlobIntegrityMismatchException;
use App\Repositories\Procurement\Document\DownloadStorageRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Document\DownloadPolicy;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Files\MimeDetector;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;

/** @phpstan-import-type AcquisitionSettings from DownloadHandler */
final readonly class DesktopDownload
{
    private const int MAX_DESKTOP_UPLOAD_RETRIES = 2;

    public function __construct(
        private DownloadStorageRepository $storage,
        private BlobStore $blobs,
        private DownloadPolicy $policy,
        private ProcessClock $clock,
        private DownloadContext $context,
    ) {}

    public function awaitPendingDesktopTask(DownloadProgress $progress, ExecutionContext $execution): ?StageOutcome
    {
        $status = app(AgeltoBrowseHubTasks::class)->taskStatus(
            $progress->desktopTaskId,
            $execution->lease()->workId->value->value,
        );

        if (is_string($status)) {
            if (in_array($status, ['pending', 'leased', 'uploaded'], true)) {
                return new StageDeferred(
                    DeferralReason::WaitingRemoteJob,
                    new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
                );
            }

            return null;
        }

        // In unit tests without a persisted prc_process_work row, preserve the checkpointed handoff.
        if (! $this->storage->workExists($execution->lease()->workId->value->value)) {
            return new StageDeferred(
                DeferralReason::WaitingRemoteJob,
                new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
            );
        }

        return null;
    }

    /** @param AcquisitionSettings $settings */
    public function handleDesktopTaskIfPresent(
        DownloadInput $input,
        DocumentHead $head,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        ExecutionContext $execution,
        array $settings,
    ): ?StageOutcome {
        $workId = $execution->lease()->workId->value->value;
        $task = app(AgeltoBrowseHubTasks::class)->latestTaskForWork($workId);

        if ($task === null) {
            return null;
        }

        $status = $task->string('status');
        $taskId = $task->string('id');
        // A task can outlive the signed URL that was current when it was queued.
        // Legacy tasks lack the counter. Only the initial, matching URL is unambiguous.
        $version = $task->nullableString('descriptor_version');
        if ($plan->accessDescriptorVersion !== null && $status !== 'leased'
            && ($version !== null
                ? $version !== (string) $plan->accessDescriptorVersion
                : $plan->accessDescriptorVersion !== 1 || $task->string('source_url') !== $plan->request->url->reveal())) {
            if ($status !== 'failed' && ! app(AgeltoBrowseHubTasks::class)->retireChangedDocumentTask(
                $taskId, $input->documentId, $execution->lease(),
            )) {
                return $this->context->defer(DeferralReason::WaitingRemoteJob);
            }

            return $this->escalateToBrowser($input, $plan, new DownloadProgress(
                httpWafFailures: $progress->httpWafFailures,
                varnishEmptyRetries: $progress->varnishEmptyRetries,
                excludedEgressIds: $progress->excludedEgressIds,
                desktopUploadRetries: $progress->desktopUploadRetries,
                ignoredFailedDesktopTaskId: $taskId,
            ), $execution, $task->nullableString('route_profile_key') ?? $settings['routeProfileKey']);
        }
        if ($status === 'uploaded') {
            return $this->consumeDesktopUploadedTask($input, $head, $plan, $progress, $task, $execution, $settings);
        }

        if (in_array($status, ['pending', 'leased'], true)) {
            if ($progress->desktopTaskId !== $taskId) {
                $execution->checkpoint(new DownloadProgress(
                    httpWafFailures: $progress->httpWafFailures,
                    varnishEmptyRetries: $progress->varnishEmptyRetries,
                    desktopTaskId: $taskId,
                    excludedEgressIds: $progress->excludedEgressIds,
                    desktopUploadRetries: $progress->desktopUploadRetries,
                    ignoredFailedDesktopTaskId: $progress->ignoredFailedDesktopTaskId,
                ));
            }

            return new StageDeferred(
                DeferralReason::WaitingRemoteJob,
                new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
            );
        }

        if ($status === 'failed') {
            if ($progress->ignoredFailedDesktopTaskId === $taskId) {
                return null;
            }

            $execution->checkpoint(new DownloadProgress(
                httpWafFailures: $progress->httpWafFailures,
                varnishEmptyRetries: $progress->varnishEmptyRetries,
                desktopTaskId: null,
                excludedEgressIds: $progress->excludedEgressIds,
                desktopUploadRetries: 0,
                ignoredFailedDesktopTaskId: $taskId,
            ));

            ProcessLog::deliveryWarning('download_blocked', [
                'stage' => 'download',
                'reason' => 'desktop_download_failed',
                'error_code' => $task->nullableString('error_code') ?? 'unknown',
            ]);

            return new StageBlocked(BlockedReason::PolicyReview);
        }

        return null;
    }

    /** @param AcquisitionSettings $settings */
    private function consumeDesktopUploadedTask(
        DownloadInput $input,
        DocumentHead $head,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        LedgerRow $task,
        ExecutionContext $execution,
        array $settings,
    ): StageOutcome {
        $blobId = $task->nullableString('uploaded_blob_id');
        if ($blobId === null) {
            return $this->context->defer(DeferralReason::StorageUnavailable);
        }

        $blob = $this->storage->availableBlob($blobId);
        if ($blob === null) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, new ArtifactUnavailable('Desktop uploaded blob missing.'));

            return $this->context->defer(DeferralReason::StorageUnavailable);
        }

        $taskId = $task->string('id');
        $routeProfileKey = $task->nullableString('route_profile_key') ?? $settings['routeProfileKey'];
        $recordedSize = $task->nullableInt('uploaded_size_bytes');
        $recordedSha = $task->nullableString('uploaded_sha256_hex');
        if (
            $recordedSize === null
            || $recordedSha === null
            || $blob->sizeBytes !== $recordedSize
            || $blob->hash->hex !== $recordedSha
            || $blob->sizeBytes < 1
            || $blob->sizeBytes > $this->policy->maxBytes
        ) {
            return $this->rejectUploadedDesktopTask(
                $input,
                $plan,
                $progress,
                $execution,
                $taskId,
                $routeProfileKey,
                'uploaded_blob_integrity_mismatch',
                'Uploaded blob metadata disagreed with task record or policy max_bytes.',
            );
        }

        if (
            ($plan->expectedBytes !== null && $plan->expectedBytes !== $blob->sizeBytes)
            || ($plan->expectedHash !== null && $plan->expectedHash->hex !== $blob->hash->hex)
        ) {
            return $this->rejectUploadedDesktopTask(
                $input,
                $plan,
                $progress,
                $execution,
                $taskId,
                $routeProfileKey,
                'expected_digest_or_size_mismatch',
                'Uploaded blob disagreed with fetch plan expected size or SHA-256.',
            );
        }

        try {
            $prefix = $this->blobs->verifyBlobReference($blob, $execution);
        } catch (BlobIntegrityMismatchException $mismatch) {
            return $this->rejectUploadedDesktopTask(
                $input,
                $plan,
                $progress,
                $execution,
                $taskId,
                $routeProfileKey,
                'stored_blob_integrity_mismatch',
                $mismatch->getMessage(),
            );
        } catch (ArtifactUnavailable|FilesystemException $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            return $this->context->defer(DeferralReason::StorageUnavailable);
        }

        $platform = $this->context->resolvePlanPlatform($input, $plan);
        $mime = MimeDetector::of($prefix);
        if (
            in_array($mime, ['text/html', 'application/xhtml+xml'], true)
            || preg_match('/^\s*(?:<!doctype\s+html|<html|<head|<body|<form)\b/i', $prefix) === 1
            || $this->context->challengeResolver()->isChallengeHtml($prefix, $platform)
            || $this->context->challengeResolver()->isTransientErrorHtml($prefix, $platform)
        ) {
            return $this->rejectUploadedDesktopTask(
                $input,
                $plan,
                $progress,
                $execution,
                $taskId,
                $routeProfileKey,
                'antibot_or_html_payload',
                'Uploaded blob failed HTML/antibot challenge content inspection.',
            );
        }

        $filestoreError = FilestoreJsonErrorDetector::detect($prefix, $mime, $blob->sizeBytes);
        if ($filestoreError !== null) {
            return $this->rejectUploadedDesktopTask(
                $input,
                $plan,
                $progress,
                $execution,
                $taskId,
                $routeProfileKey,
                DesktopTaskError::FilestoreJsonError->value,
                $filestoreError['message'],
            );
        }

        $resolvedFilename = $this->context->sanitizeFilename($task->nullableString('uploaded_filename') ?? $plan->filename) ?? 'document';
        $detectedExtension = DocumentExtensionDetector::fromContent($mime, $prefix, $resolvedFilename);

        $lease = $execution->lease();
        $artifact = new VerifiedArtifact(
            reservation: new StorageReservationRequest(
                id: $blob->id,
                domainId: $blob->domainId,
                ownerToken: $lease->token,
                generation: $lease->generation,
                byteUpperBound: max(1, $blob->sizeBytes),
                phase: StoragePhase::Download,
                disk: $blob->disk,
                workId: $lease->workId->value,
                attemptId: $lease->attemptId,
            ),
            hash: $blob->hash,
            sizeBytes: $blob->sizeBytes,
        );

        return new StageSucceeded(new DownloadResult(
            head: $head,
            artifact: $artifact,
            metadata: new SourceDocumentMetadata(
                filename: $resolvedFilename,
                mime: $mime,
                etag: null,
                lastModified: null,
                detectedExtension: $detectedExtension,
            ),
            preCataloguedBlob: $blob,
            accessDescriptorVersion: $plan->accessDescriptorVersion,
        ));
    }

    private function rejectUploadedDesktopTask(
        DownloadInput $input,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        ExecutionContext $execution,
        string $taskId,
        string $routeProfileKey,
        string $errorCode,
        string $detail,
    ): StageOutcome {
        app(AgeltoBrowseHubTasks::class)->markUploadedRejected($taskId, $errorCode, $detail);

        $nextRetries = $progress->desktopUploadRetries + 1;
        if ($nextRetries > self::MAX_DESKTOP_UPLOAD_RETRIES) {
            $execution->checkpoint(new DownloadProgress(
                httpWafFailures: $progress->httpWafFailures,
                varnishEmptyRetries: $progress->varnishEmptyRetries,
                desktopTaskId: null,
                excludedEgressIds: $progress->excludedEgressIds,
                desktopUploadRetries: 0,
                ignoredFailedDesktopTaskId: $taskId,
            ));

            ProcessLog::deliveryWarning('download_blocked', [
                'stage' => 'download',
                'reason' => 'desktop_upload_rejected_retries_exhausted',
                'error_code' => $errorCode,
                'retries' => $progress->desktopUploadRetries,
            ]);

            return new StageBlocked(BlockedReason::PolicyReview);
        }

        $retryTaskId = $this->enqueueDesktopTask(
            $input,
            $plan,
            $execution,
            $routeProfileKey,
            (string) Str::uuid(),
        );

        $execution->checkpoint(new DownloadProgress(
            httpWafFailures: $progress->httpWafFailures,
            varnishEmptyRetries: $progress->varnishEmptyRetries,
            desktopTaskId: $retryTaskId,
            excludedEgressIds: $progress->excludedEgressIds,
            desktopUploadRetries: $nextRetries,
            ignoredFailedDesktopTaskId: $taskId,
        ));

        ProcessLog::deliveryWarning('download_deferred', [
            'stage' => 'download',
            'reason' => 'desktop_upload_rejected_retrying',
            'error_code' => $errorCode,
            'retry' => $nextRetries,
        ]);

        return new StageDeferred(
            DeferralReason::WaitingRemoteJob,
            new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
        );
    }

    public function escalateToBrowser(
        DownloadInput $input,
        DocumentFetchPlan $plan,
        DownloadProgress $progress,
        ExecutionContext $execution,
        string $routeProfileKey,
    ): StageDeferred {
        $candidateTaskId = $progress->desktopTaskId !== null && $progress->desktopTaskId !== $progress->ignoredFailedDesktopTaskId
            ? $progress->desktopTaskId
            : (string) Str::uuid();
        $taskId = $this->enqueueDesktopTask($input, $plan, $execution, $routeProfileKey, $candidateTaskId);

        $execution->checkpoint(new DownloadProgress(
            httpWafFailures: $progress->httpWafFailures,
            varnishEmptyRetries: $progress->varnishEmptyRetries,
            desktopTaskId: $taskId,
            excludedEgressIds: $progress->excludedEgressIds,
            desktopUploadRetries: $progress->desktopUploadRetries,
            ignoredFailedDesktopTaskId: $progress->ignoredFailedDesktopTaskId,
        ));

        return new StageDeferred(
            DeferralReason::WaitingRemoteJob,
            new RetryAt($this->clock->dbNow()->value->modify('+60 seconds')),
        );
    }

    private function enqueueDesktopTask(
        DownloadInput $input,
        DocumentFetchPlan $plan,
        ExecutionContext $execution,
        string $routeProfileKey,
        string $taskId,
    ): string {
        $workId = $execution->lease()->workId->value->value;

        if ($this->storage->workExists($workId)) {
            $task = app(AgeltoBrowseHubTasks::class)->enqueueDocumentForWork(
                workId: $execution->lease()->workId->value,
                documentId: $input->documentId,
                sourceUrl: $plan->request->url->reveal(),
                refererUrl: $plan->refererUrl,
                expectedFilename: $plan->filename,
                routeProfileKey: $routeProfileKey,
                maxBytes: $plan->request->profile->maxEntityBytes,
                taskId: $taskId,
                lease: $execution->lease(),
                accessDescriptorVersion: $plan->accessDescriptorVersion,
            );

            return $task->id;
        }

        return $taskId;
    }
}
