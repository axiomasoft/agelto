<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch\Processing;

use App\Dto\Procurement\Ai\Batch\DirectBatchError;
use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchTransport;
use App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use InvalidArgumentException;
use JsonException;

final readonly class BatchResultRetrieval
{
    public function __construct(
        private DirectBatchRepository $batches,
        private DirectBatchWireStorage $wires,
        private DirectBatchTransport $transport,
        private AnalysisProviderConnections $connections,
        private ProcessTransaction $transactions,
        private ProcessClock $clock,
        private BatchFailureTransitions $failures,
        private BatchRetrySchedule $timing,
        private BatchWireReader $payloads,
    ) {}

    public function handlePolling(DirectBatchRecord $batch): ?DirectBatchRecord
    {
        if ($batch->remoteJobId === null || $batch->remoteJobId === '') {
            $this->failures->markBatchAmbiguousUnknown($batch, 'polling_missing_remote_job_id');

            return null;
        }

        $items = $this->batches->itemsForBatch($batch->id);
        if ($items === []) {
            $this->failures->markBatchAmbiguousUnknown($batch, 'polling_missing_items');

            return null;
        }

        $wires = $this->payloads->restoreWires($items);
        $directBatch = new DirectBatch($wires);
        $firstWire = $wires[0];

        $pollPlan = $this->payloads->buildAuxiliaryPlan($directBatch, $firstWire, $batch->id, OperationPurpose::Lookup, $batch->remoteJobId);

        try {
            $apiKey = $this->connections->for($firstWire->operation->context)->credential();
            $response = $this->transport->sendWire(
                $directBatch->poll($pollPlan, $batch->remoteJobId),
                $apiKey,
                'llm.direct_batch.poll',
            );
        } catch (OutboundUnavailable) {
            $this->handlePollingFailure($batch, null, 'poll_outbound_unavailable');

            return null;
        } catch (OperationDenied $denied) {
            $this->handlePollingFailure($batch, null, DirectBatchError::poll($denied->getMessage())->value);

            return null;
        }

        $status = $response->status();
        if (! $response->successful()) {
            $this->handlePollingFailure($batch, $status, DirectBatchError::poll('http_'.$status)->value);

            return null;
        }

        $jobJson = $response->body();

        try {
            $inspect = $directBatch->inspect($batch->remoteJobId, $jobJson, []);
        } catch (InvalidArgumentException|JsonException) {
            $this->handlePollingFailure($batch, $status, 'poll_invalid_job_json');

            return null;
        }

        $artifact = $this->wires->putArtifact($batch->id, 'job', $jobJson);

        if (! $inspect['terminal']) {
            if ($this->timing->isPastDeadline($batch->providerDeadlineAt)) {
                $this->failures->markBatchAmbiguousUnknown($batch, 'provider_deadline_exceeded', $status);

                return null;
            }

            $nextPollAt = $this->timing->nextBackoffAt($batch->pollAttempts + 1);
            $remoteJobId = $batch->remoteJobId;

            return $this->transactions->run(function () use ($batch, $artifact, $remoteJobId, $inspect, $nextPollAt, $status): DirectBatchRecord {
                $locked = $this->batches->lockBatch($batch->id);
                if ($locked === null || $locked->revision !== $batch->revision) {
                    throw new OperationDenied(OperationDenialCode::DirectBatchRevisionConflict->value);
                }
                $afterMeta = $this->batches->saveArtifactMetadataLocked(
                    batchId: $batch->id,
                    expectedRevision: $locked->revision,
                    jobArtifactDisk: $artifact['disk'],
                    jobArtifactKey: $artifact['key'],
                    jobArtifactSha256: $artifact['sha256'],
                );

                return $this->batches->markPollingLocked(
                    batchId: $batch->id,
                    remoteJobId: $remoteJobId,
                    remoteStatus: $inspect['state'],
                    nextPollAt: $nextPollAt,
                    expectedRevision: $afterMeta->revision,
                    lastHttpStatus: $status,
                );
            });
        }

        $outputFileId = null;
        $errorFileId = null;
        if ($batch->provider === 'openai') {
            $jobObj = json_decode($jobJson, false, 64, JSON_THROW_ON_ERROR);
            if (is_object($jobObj)) {
                $rawOut = $jobObj->output_file_id ?? null;
                $rawErr = $jobObj->error_file_id ?? null;
                $outputFileId = is_string($rawOut) && $rawOut !== '' ? $rawOut : null;
                $errorFileId = is_string($rawErr) && $rawErr !== '' ? $rawErr : null;
            }
        }

        $now = $this->clock->dbNow()->value;

        return $this->transactions->run(function () use ($batch, $artifact, $inspect, $outputFileId, $errorFileId, $now, $status): DirectBatchRecord {
            $locked = $this->batches->lockBatch($batch->id);
            if ($locked === null || $locked->revision !== $batch->revision) {
                throw new OperationDenied(OperationDenialCode::DirectBatchRevisionConflict->value);
            }
            $afterMeta = $this->batches->saveArtifactMetadataLocked(
                batchId: $batch->id,
                expectedRevision: $locked->revision,
                jobArtifactDisk: $artifact['disk'],
                jobArtifactKey: $artifact['key'],
                jobArtifactSha256: $artifact['sha256'],
            );

            if ($batch->provider === 'openai' && $inspect['files'] !== []) {
                return $this->batches->markDownloadingLocked(
                    batchId: $batch->id,
                    remoteStatus: $inspect['state'],
                    remoteOutputFileId: $outputFileId,
                    remoteErrorFileId: $errorFileId,
                    nextPollAt: $now,
                    expectedRevision: $afterMeta->revision,
                    lastHttpStatus: $status,
                );
            }

            return $this->batches->markSettlingLocked(
                batchId: $batch->id,
                expectedRevision: $afterMeta->revision,
                remoteStatus: $inspect['state'],
            );
        });
    }

    private function handlePollingFailure(DirectBatchRecord $batch, ?int $httpStatus, string $errorCode): void
    {
        if ($this->timing->isPastDeadline($batch->providerDeadlineAt)) {
            $this->failures->markBatchAmbiguousUnknown($batch, 'provider_deadline_exceeded', $httpStatus);

            return;
        }

        $nextPollAt = $this->timing->nextBackoffAt($batch->pollAttempts + 1);
        $this->transactions->run(function () use ($batch, $nextPollAt, $httpStatus, $errorCode): void {
            $locked = $this->batches->lockBatch($batch->id);
            if ($locked === null || $locked->revision !== $batch->revision || $locked->state !== DirectBatchState::Polling) {
                return;
            }
            $this->batches->rescheduleNextPollLocked(
                batchId: $batch->id,
                nextPollAt: $nextPollAt,
                expectedRevision: $locked->revision,
                lastHttpStatus: $httpStatus,
                lastErrorCode: substr($errorCode, 0, 128),
                incrementPollAttempts: true,
            );
        });
    }

    /** @param (\Closure(bool=): void)|null $heartbeat */
    public function handleDownloading(DirectBatchRecord $batch, ?\Closure $heartbeat): ?DirectBatchRecord
    {
        if ($batch->provider !== 'openai') {
            return $this->transactions->run(function () use ($batch): DirectBatchRecord {
                $locked = $this->batches->lockBatch($batch->id);
                if ($locked === null || $locked->revision !== $batch->revision) {
                    throw new OperationDenied(OperationDenialCode::DirectBatchRevisionConflict->value);
                }

                return $this->batches->markSettlingLocked($batch->id, $locked->revision, $locked->remoteStatus);
            });
        }

        $items = $this->batches->itemsForBatch($batch->id);
        $wires = $this->payloads->restoreWires($items);
        $directBatch = new DirectBatch($wires);
        $firstWire = $wires[0];

        try {
            $apiKey = $this->connections->for($firstWire->operation->context)->credential();
        } catch (OperationDenied $denied) {
            $this->handleDownloadFailure($batch, null, DirectBatchError::download($denied->getMessage())->value);

            return null;
        }

        $current = $batch;
        $filesToDownload = [
            'output' => [
                'file_id' => $current->remoteOutputFileId,
                'disk' => $current->remoteOutputArtifactDisk,
                'key' => $current->remoteOutputArtifactKey,
                'sha256' => $current->remoteOutputArtifactSha256,
            ],
            'error' => [
                'file_id' => $current->remoteErrorFileId,
                'disk' => $current->remoteErrorArtifactDisk,
                'key' => $current->remoteErrorArtifactKey,
                'sha256' => $current->remoteErrorArtifactSha256,
            ],
        ];

        foreach ($filesToDownload as $kind => $spec) {
            DaemonStopRequested::checkpoint($heartbeat);

            $fileId = $spec['file_id'];
            if ($fileId === null || $fileId === '') {
                continue;
            }

            if ($spec['disk'] !== null && $spec['key'] !== null && $spec['sha256'] !== null) {
                $this->wires->getArtifact($spec['disk'], $spec['key'], $spec['sha256']);

                continue;
            }

            $dlPlan = $this->payloads->buildAuxiliaryPlan($directBatch, $firstWire, $current->id, OperationPurpose::Lookup, $fileId);

            try {
                $response = $this->transport->sendWire(
                    $directBatch->download($dlPlan, $fileId),
                    $apiKey,
                    'llm.direct_batch.download',
                );
            } catch (OutboundUnavailable) {
                $this->handleDownloadFailure($current, null, 'download_outbound_unavailable');

                return null;
            } catch (OperationDenied $denied) {
                $this->handleDownloadFailure($current, null, DirectBatchError::download($denied->getMessage())->value);

                return null;
            }

            $status = $response->status();
            if (! $response->successful()) {
                $this->handleDownloadFailure($current, $status, DirectBatchError::download('http_'.$status)->value);

                return null;
            }

            $content = $response->body();
            $artifact = $this->wires->putArtifact($current->id, $kind, $content);
            $this->wires->getArtifact($artifact['disk'], $artifact['key'], $artifact['sha256']);

            $current = $this->transactions->run(function () use ($current, $kind, $artifact): DirectBatchRecord {
                $locked = $this->batches->lockBatch($current->id);
                if ($locked === null || $locked->revision !== $current->revision) {
                    throw new OperationDenied(OperationDenialCode::DirectBatchRevisionConflict->value);
                }

                return $this->batches->saveArtifactMetadataLocked(
                    batchId: $current->id,
                    expectedRevision: $locked->revision,
                    outputArtifactDisk: $kind === 'output' ? $artifact['disk'] : null,
                    outputArtifactKey: $kind === 'output' ? $artifact['key'] : null,
                    outputArtifactSha256: $kind === 'output' ? $artifact['sha256'] : null,
                    errorArtifactDisk: $kind === 'error' ? $artifact['disk'] : null,
                    errorArtifactKey: $kind === 'error' ? $artifact['key'] : null,
                    errorArtifactSha256: $kind === 'error' ? $artifact['sha256'] : null,
                );
            });
        }

        if (! $this->allExpectedArtifactsVerified($current)) {
            return $current;
        }

        return $this->transactions->run(function () use ($current): DirectBatchRecord {
            $locked = $this->batches->lockBatch($current->id);
            if ($locked === null || $locked->revision !== $current->revision) {
                throw new OperationDenied(OperationDenialCode::DirectBatchRevisionConflict->value);
            }

            return $this->batches->markSettlingLocked($current->id, $locked->revision, $locked->remoteStatus);
        });
    }

    private function handleDownloadFailure(DirectBatchRecord $batch, ?int $httpStatus, string $errorCode): void
    {
        if ($this->timing->isPastDeadline($batch->workWaitDeadlineAt)) {
            $this->failures->markBatchAmbiguousUnknown($batch, 'download_deadline_exceeded', $httpStatus);

            return;
        }

        $nextPollAt = $this->timing->nextBackoffAt($batch->pollAttempts);
        $this->transactions->run(function () use ($batch, $nextPollAt, $httpStatus, $errorCode): void {
            $locked = $this->batches->lockBatch($batch->id);
            if ($locked === null || $locked->revision !== $batch->revision || $locked->state !== DirectBatchState::Downloading) {
                return;
            }
            $this->batches->rescheduleNextPollLocked(
                batchId: $batch->id,
                nextPollAt: $nextPollAt,
                expectedRevision: $locked->revision,
                lastHttpStatus: $httpStatus,
                lastErrorCode: substr($errorCode, 0, 128),
                incrementPollAttempts: true,
            );
        });
    }

    private function allExpectedArtifactsVerified(DirectBatchRecord $batch): bool
    {
        if ($batch->remoteOutputFileId !== null && $batch->remoteOutputFileId !== '') {
            if ($batch->remoteOutputArtifactDisk === null
                || $batch->remoteOutputArtifactKey === null
                || $batch->remoteOutputArtifactSha256 === null) {
                return false;
            }
            $this->wires->getArtifact(
                $batch->remoteOutputArtifactDisk,
                $batch->remoteOutputArtifactKey,
                $batch->remoteOutputArtifactSha256,
            );
        }

        if ($batch->remoteErrorFileId !== null && $batch->remoteErrorFileId !== '') {
            if ($batch->remoteErrorArtifactDisk === null
                || $batch->remoteErrorArtifactKey === null
                || $batch->remoteErrorArtifactSha256 === null) {
                return false;
            }
            $this->wires->getArtifact(
                $batch->remoteErrorArtifactDisk,
                $batch->remoteErrorArtifactKey,
                $batch->remoteErrorArtifactSha256,
            );
        }

        return true;
    }
}
