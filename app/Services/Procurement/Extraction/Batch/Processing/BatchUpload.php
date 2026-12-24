<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch\Processing;

use App\Dto\Procurement\Ai\Batch\DirectBatchError;
use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\Batch\DirectBatchDenial;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchTransport;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use JsonException;
use Throwable;

final readonly class BatchUpload
{
    public function __construct(
        private DirectBatchRepository $batches,
        private DirectBatchTransport $transport,
        private AnalysisProviderConnections $connections,
        private ProcessTransaction $transactions,
        private BatchPreparation $preparation,
        private BatchFailureTransitions $failures,
        private BatchRetrySchedule $timing,
        private BatchWireReader $payloads,
    ) {}

    public function handleOpenAiUpload(DirectBatchRecord $batch): ?DirectBatchRecord
    {
        if ($batch->state === DirectBatchState::Uploading && $batch->remoteInputFileId !== null && $batch->remoteInputFileId !== '') {
            return $this->transactions->run(function () use ($batch): DirectBatchRecord {
                $locked = $this->batches->lockBatch($batch->id);
                if ($locked === null || $locked->revision !== $batch->revision) {
                    throw new OperationDenied(OperationDenialCode::DirectBatchRevisionConflict->value);
                }

                return $this->batches->saveUploadedFileLocked(
                    $batch->id,
                    (string) $batch->remoteInputFileId,
                    $locked->revision,
                );
            });
        }

        $items = $this->batches->itemsForBatch($batch->id);
        if ($items === [] || count($items) !== $batch->itemCount) {
            $this->failures->cancelBatchBeforeSubmit($batch, DirectBatchDenial::ItemCountMismatch->value);

            return null;
        }

        $validationRows = $this->batches->findItemValidationRowsForBatch($batch->id);
        foreach ($items as $item) {
            if (! $this->preparation->isValidationRowActive($item, $validationRows[$item->physicalCallId] ?? null)) {
                $this->failures->cancelBatchBeforeSubmit($batch, DirectBatchDenial::ItemNotWaiting->value);

                return null;
            }
        }

        try {
            $wires = $this->payloads->restoreWires($items);
            $directBatch = new DirectBatch($wires);
        } catch (DaemonStopRequested $stop) {
            throw $stop;
        } catch (Throwable) {
            $this->failures->cancelBatchBeforeSubmit($batch, DirectBatchDenial::WireInvalid->value);

            return null;
        }

        if ($batch->manifestHash !== null && $directBatch->hash !== $batch->manifestHash) {
            $this->failures->cancelBatchBeforeSubmit($batch, DirectBatchDenial::ManifestDrift->value);

            return null;
        }

        $firstWire = $wires[0];
        $uploadPlan = $this->payloads->buildAuxiliaryPlan($directBatch, $firstWire, $batch->id, OperationPurpose::FileUpload, null);
        $uploadWire = $directBatch->upload($uploadPlan);

        try {
            $connection = $this->connections->for($firstWire->operation->context);
            $apiKey = $connection->credential();
        } catch (OperationDenied $denied) {
            if ($this->timing->isPastDeadline($batch->providerDeadlineAt)) {
                $this->failures->cancelBatchBeforeSubmit($batch, DirectBatchError::upload($denied->getMessage())->value);

                return null;
            }
            $this->failures->reschedulePreClaimBackoff($batch, null, DirectBatchError::upload($denied->getMessage())->value);

            return null;
        }

        if ($batch->state === DirectBatchState::Sealed) {
            $batch = $this->transactions->run(function () use ($batch): DirectBatchRecord {
                $locked = $this->batches->lockBatch($batch->id);
                if ($locked === null || $locked->revision !== $batch->revision) {
                    throw new OperationDenied(OperationDenialCode::DirectBatchRevisionConflict->value);
                }

                return $this->batches->markUploadingLocked($batch->id, $locked->revision);
            });
        }

        try {
            $response = $this->transport->sendWire($uploadWire, $apiKey, 'llm.direct_batch.upload');
        } catch (OutboundUnavailable) {
            $this->handleUploadFailure($batch, null, 'upload_outbound_unavailable');

            return null;
        } catch (OperationDenied $denied) {
            $this->handleUploadFailure($batch, null, DirectBatchError::upload($denied->getMessage())->value);

            return null;
        }

        $status = $response->status();
        if (! $response->successful()) {
            if (in_array($status, [400, 404, 422], true)) {
                $this->failures->cancelBatchBeforeSubmit($batch, DirectBatchError::upload('rejected_http_'.$status)->value, $status);

                return null;
            }
            $this->handleUploadFailure($batch, $status, DirectBatchError::upload('http_'.$status)->value);

            return null;
        }

        try {
            $decoded = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->handleUploadFailure($batch, $status, 'invalid_upload_json');

            return null;
        }

        $fileId = is_array($decoded) ? ($decoded['id'] ?? null) : null;
        if (! is_string($fileId) || preg_match('/^file[A-Za-z0-9_-]{1,160}$/D', $fileId) !== 1) {
            $this->handleUploadFailure($batch, $status, 'invalid_upload_file_id');

            return null;
        }

        return $this->transactions->run(function () use ($batch, $fileId, $status): DirectBatchRecord {
            $locked = $this->batches->lockBatch($batch->id);
            if ($locked === null || $locked->revision !== $batch->revision) {
                throw new OperationDenied(OperationDenialCode::DirectBatchRevisionConflict->value);
            }

            return $this->batches->saveUploadedFileLocked($batch->id, $fileId, $locked->revision, $status);
        });
    }

    private function handleUploadFailure(DirectBatchRecord $batch, ?int $httpStatus, string $errorCode): void
    {
        if ($this->timing->isPastDeadline($batch->providerDeadlineAt)) {
            $this->failures->cancelBatchBeforeSubmit($batch, $errorCode, $httpStatus);

            return;
        }

        $nextPollAt = $this->timing->nextBackoffAt($batch->pollAttempts);
        $this->transactions->run(function () use ($batch, $nextPollAt, $httpStatus, $errorCode): void {
            $locked = $this->batches->lockBatch($batch->id);
            if ($locked === null || $locked->revision !== $batch->revision || $locked->state->isTerminal()) {
                return;
            }
            if ($locked->state === DirectBatchState::Uploading) {
                $this->batches->revertUploadingToSealedLocked(
                    $batch->id,
                    $nextPollAt,
                    $locked->revision,
                    $httpStatus,
                    substr($errorCode, 0, 128),
                );
            } else {
                $this->batches->rescheduleNextPollLocked(
                    $batch->id,
                    $nextPollAt,
                    $locked->revision,
                    $httpStatus,
                    substr($errorCode, 0, 128),
                );
            }
        });
    }
}
