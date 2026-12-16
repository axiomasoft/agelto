<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

use App\Dto\Procurement\Ai\Batch\DirectBatchItemRecord;
use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Errors\ReceiptUnavailable;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use DateTimeImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use Proxyma\Domain\Admission\ReservationDeferred;
use Throwable;

/**
 * Асинхронный процессор жизненного цикла партий DirectBatch внутри ReconcileDaemon.
 */
final readonly class DirectBatchProcessor implements ReconcileCategory
{
    private const int DEFAULT_ACTIONABLE_LIMIT = 10;

    private const int DEFAULT_MAX_ITEMS = 50;

    private const int DEFAULT_MAX_OPENAI_BYTES = 8_000_000;

    private const int DEFAULT_MAX_GEMINI_BYTES = 4_000_000;

    private const int DEFAULT_COLLECT_WINDOW_SECONDS = 15;

    private const int DEFAULT_POLL_INTERVAL_SECONDS = 15;

    private const int DEFAULT_MAX_POLL_INTERVAL_SECONDS = 300;

    private const int DEFAULT_RECONCILE_CLOCK_SKEW_SECONDS = 300;

    private const int DEFAULT_RECONCILE_MAX_PAGES = 20;

    private const int DEFAULT_RECONCILE_DEADLINE_SECONDS = 3_600;

    private const int DEFAULT_PROCESSOR_LEASE_SECONDS = 120;

    private const int DEFAULT_SETTLEMENT_CHUNK_SIZE = 25;

    public function __construct(
        private DirectBatchRepository $batches,
        private DirectBatchWireStorage $wires,
        private DirectBatchTransport $transport,
        private DirectBatchSendGate $sendGate,
        private DirectBatchReceiptMapper $mapper,
        private DirectBatchProcessWake $wake,
        private AnalysisProviderConnections $connections,
        private RequestRepository $requests,
        private ReceiptStore $receipts,
        private ProcessTransaction $transactions,
        private ProcessClock $clock,
    ) {}

    public function name(): string
    {
        return 'direct_batch';
    }

    public function reconcile(?\Closure $heartbeat = null): int
    {
        DaemonStopRequested::checkpoint($heartbeat);

        $processed = 0;

        foreach ($this->batches->collectingBatchIdsWithInvalidItems(self::DEFAULT_ACTIONABLE_LIMIT) as $collectingId) {
            DaemonStopRequested::checkpoint($heartbeat);

            $token = (string) Str::uuid();
            $leaseSeconds = $this->configInt('processor_lease_seconds', self::DEFAULT_PROCESSOR_LEASE_SECONDS, 15);
            $batch = $this->batches->claimProcessorLease($collectingId, $token, $leaseSeconds);
            if ($batch === null) {
                continue;
            }

            try {
                $afterPrune = $this->pruneBatchItemsBeforeSeal($batch);
                if ($afterPrune === null || $afterPrune->revision !== $batch->revision) {
                    $processed++;
                }
            } finally {
                $this->batches->releaseProcessorLease($collectingId, $token);
            }
        }

        DaemonStopRequested::checkpoint($heartbeat);

        $processed += $this->batches->sealDueCollecting(
            maxItems: $this->configInt('max_items', self::DEFAULT_MAX_ITEMS, 1, 1000),
            maxOpenAiBytes: $this->configInt('max_openai_bytes', self::DEFAULT_MAX_OPENAI_BYTES, 1024, 48_000_000),
            maxGeminiBytes: $this->configInt('max_gemini_bytes', self::DEFAULT_MAX_GEMINI_BYTES, 1024, 7_500_000),
            collectWindowSeconds: $this->configInt('collect_window_seconds', self::DEFAULT_COLLECT_WINDOW_SECONDS, 0),
        );

        foreach ($this->batches->nextActionableBatchIds(self::DEFAULT_ACTIONABLE_LIMIT) as $batchId) {
            DaemonStopRequested::checkpoint($heartbeat);

            $token = (string) Str::uuid();
            $leaseSeconds = $this->configInt('processor_lease_seconds', self::DEFAULT_PROCESSOR_LEASE_SECONDS, 15);
            $batch = $this->batches->claimProcessorLease($batchId, $token, $leaseSeconds);
            if ($batch === null) {
                continue;
            }

            try {
                $processed += $this->processBatch($batch, $heartbeat);
            } catch (DaemonStopRequested $stop) {
                throw $stop;
            } catch (Throwable $failure) {
                ProcessLog::daemonError('reconcile', 'direct_batch_processor_failed', $failure, [
                    'batch_id' => $batch->id,
                    'state' => $batch->state->value,
                ]);
                $this->rescheduleAfterUnexpectedError($batch);
            } finally {
                $this->batches->releaseProcessorLease($batchId, $token);
            }
        }

        return $processed;
    }

    /** @param (\Closure(bool=): void)|null $heartbeat */
    private function processBatch(DirectBatchRecord $batch, ?\Closure $heartbeat): int
    {
        $current = $batch;

        if ($current->state === DirectBatchState::Sealed && $current->manifestHash === null) {
            $current = $this->handleUnsealedBatch($current);
            if ($current === null || $current->state->isTerminal()) {
                return 1;
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        if ($current->state === DirectBatchState::Sealed && $current->provider === 'openai') {
            $current = $this->handleOpenAiUpload($current);
            if ($current === null || $current->state->isTerminal() || $current->state !== DirectBatchState::Uploaded) {
                return 1;
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        if ($current->state === DirectBatchState::Uploading) {
            $current = $this->handleOpenAiUpload($current);
            if ($current === null || $current->state->isTerminal() || $current->state !== DirectBatchState::Uploaded) {
                return 1;
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        if (($current->state === DirectBatchState::Sealed && $current->provider === 'gemini')
            || $current->state === DirectBatchState::Uploaded) {
            $this->handleSubmit($current, $heartbeat);

            return 1;
        }

        if ($current->state === DirectBatchState::Submitting) {
            $this->handleStaleSubmitting($current);

            return 1;
        }

        if ($current->state === DirectBatchState::SubmitReconciling) {
            $this->handleSubmitReconciling($current);

            return 1;
        }

        if ($current->state === DirectBatchState::Polling) {
            $current = $this->handlePolling($current);
            if ($current === null
                || $current->state->isTerminal()
                || ! in_array($current->state, [DirectBatchState::Downloading, DirectBatchState::Settling], true)) {
                return 1;
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        if ($current->state === DirectBatchState::Downloading) {
            $current = $this->handleDownloading($current, $heartbeat);
            if ($current === null || $current->state->isTerminal() || $current->state !== DirectBatchState::Settling) {
                return 1;
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        if ($current->state === DirectBatchState::Settling) {
            $this->handleSettling($current, $heartbeat);

            return 1;
        }

        return 0;
    }

    private function pruneBatchItemsBeforeSeal(DirectBatchRecord $batch): ?DirectBatchRecord
    {
        $items = $this->batches->itemsForBatch($batch->id);
        if ($items === []) {
            return $this->transactions->run(function () use ($batch): ?DirectBatchRecord {
                $locked = $this->batches->lockBatch($batch->id);
                if ($locked === null || $locked->revision !== $batch->revision || $locked->state->isTerminal()) {
                    return $locked;
                }
                $this->batches->markTerminalLocked(
                    batchId: $batch->id,
                    terminalState: DirectBatchState::CancelledBeforeSubmit,
                    expectedRevision: $locked->revision,
                    lastErrorCode: 'direct_batch_empty',
                );

                return null;
            });
        }

        $validationRows = $this->batches->findItemValidationRowsForBatch($batch->id);
        /** @var array<string, bool> $wiresValid */
        $wiresValid = [];
        $hasInvalid = false;

        foreach ($items as $item) {
            $wireOk = false;
            try {
                $wire = $this->wires->restore($item);
                $wireOk = $wire->fingerprint === $item->wireFingerprint;
            } catch (DaemonStopRequested $stop) {
                throw $stop;
            } catch (Throwable) {
                $wireOk = false;
            }
            $wiresValid[$item->physicalCallId] = $wireOk;

            if (! $wireOk || ! $this->isValidationRowActive($item, $validationRows[$item->physicalCallId] ?? null)) {
                $hasInvalid = true;
            }
        }

        if (! $hasInvalid) {
            return $batch;
        }

        $sortedCallIds = array_map(static fn (DirectBatchItemRecord $item): string => $item->physicalCallId, $items);
        sort($sortedCallIds, SORT_STRING);

        return $this->transactions->run(function () use ($batch, $items, $sortedCallIds, $wiresValid): ?DirectBatchRecord {
            /** @var array<string, ProviderCall> $lockedCalls */
            $lockedCalls = [];
            foreach ($sortedCallIds as $callId) {
                $lockedCalls[$callId] = $this->requests->lock($this->requests->get($callId));
            }

            $lockedBatch = $this->batches->lockBatch($batch->id);
            if ($lockedBatch === null
                || $lockedBatch->revision !== $batch->revision
                || ! in_array($lockedBatch->state, [DirectBatchState::Collecting, DirectBatchState::Sealed], true)
                || $lockedBatch->manifestHash !== null) {
                return $lockedBatch;
            }

            $lockedItems = $this->batches->lockItemsForBatch($batch->id);
            if (count($lockedItems) !== count($items)) {
                return $lockedBatch;
            }

            $freshValidation = $this->batches->findItemValidationRowsForBatch($batch->id);
            /** @var array<string, true> $invalidIds */
            $invalidIds = [];
            foreach ($lockedItems as $lockedItem) {
                $wireOk = $wiresValid[$lockedItem->physicalCallId] ?? false;
                if (! $wireOk || ! $this->isValidationRowActive($lockedItem, $freshValidation[$lockedItem->physicalCallId] ?? null)) {
                    $invalidIds[$lockedItem->id] = true;
                }
            }

            if ($invalidIds === []) {
                return $lockedBatch;
            }

            if (count($invalidIds) === count($lockedItems)) {
                foreach ($lockedItems as $lockedItem) {
                    $call = $lockedCalls[$lockedItem->physicalCallId] ?? $this->requests->lock($this->requests->get($lockedItem->physicalCallId));
                    if ($lockedItem->financialState === DirectBatchItemFinancialState::Queued && ! $call->claimed) {
                        if ($call->outcome === null) {
                            $this->requests->interruptLocked($call, provedNotSent: true);
                        }
                        $this->batches->updateItemFinancialStateLocked($lockedItem->id, DirectBatchItemFinancialState::NotSent);
                        $woken = $this->wake->wakeIfLiveLocked($lockedItem->physicalCallId, provedNotSent: true);
                        if (! $woken) {
                            $this->markPrunedConsumerStateLocked($lockedItem, $freshValidation[$lockedItem->physicalCallId] ?? null);
                        }
                    }
                }

                $this->batches->markTerminalLocked(
                    batchId: $batch->id,
                    terminalState: DirectBatchState::CancelledBeforeSubmit,
                    expectedRevision: $lockedBatch->revision,
                    lastErrorCode: 'direct_batch_pruned_empty',
                );

                return null;
            }

            $deletedAny = false;
            foreach ($lockedItems as $lockedItem) {
                if (! isset($invalidIds[$lockedItem->id])) {
                    continue;
                }
                $call = $lockedCalls[$lockedItem->physicalCallId] ?? $this->requests->lock($this->requests->get($lockedItem->physicalCallId));
                if ($call->claimed || ! in_array($lockedItem->financialState, [
                    DirectBatchItemFinancialState::Queued,
                    DirectBatchItemFinancialState::NotSent,
                ], true)) {
                    continue;
                }
                if ($call->outcome === null) {
                    $this->requests->interruptLocked($call, provedNotSent: true);
                }
                $this->wake->wakeIfLiveLocked($lockedItem->physicalCallId, provedNotSent: true);
                if ($this->batches->deleteUnclaimedItemLocked($lockedItem->id)) {
                    $deletedAny = true;
                }
            }

            return $deletedAny
                ? $this->batches->recountActiveItemsLocked($batch->id, $lockedBatch->revision)
                : $lockedBatch;
        });
    }

    private function handleUnsealedBatch(DirectBatchRecord $batch): ?DirectBatchRecord
    {
        $pruned = $this->pruneBatchItemsBeforeSeal($batch);
        if ($pruned === null || $pruned->state->isTerminal()) {
            return null;
        }

        $items = $this->batches->itemsForBatch($pruned->id);
        if ($items === []) {
            $this->cancelBatchBeforeSubmit($pruned, 'direct_batch_empty');

            return null;
        }

        try {
            $wires = $this->restoreWires($items);
            $directBatch = new DirectBatch($wires);
        } catch (DaemonStopRequested $stop) {
            throw $stop;
        } catch (Throwable) {
            $this->cancelBatchBeforeSubmit($pruned, 'direct_batch_manifest_invalid');

            return null;
        }

        $manifestPayload = json_encode([
            'batch_id' => $pruned->id,
            'manifest_hash' => $directBatch->hash,
            'item_count' => count($items),
            'logical_keys' => array_map(static fn (DirectBatchItemRecord $item): string => $item->logicalKey, $items),
        ], JSON_THROW_ON_ERROR);
        $this->wires->putArtifact($pruned->id, 'manifest', $manifestPayload);

        return $this->transactions->run(function () use ($pruned, $directBatch, $items): ?DirectBatchRecord {
            $locked = $this->batches->lockBatch($pruned->id);
            if ($locked === null || $locked->revision !== $pruned->revision || $locked->state->isTerminal()) {
                return $locked;
            }
            if ($locked->itemCount !== count($items)) {
                return $locked;
            }

            return $this->batches->markSealedLocked($pruned->id, $directBatch->hash, $locked->revision);
        });
    }

    private function handleOpenAiUpload(DirectBatchRecord $batch): ?DirectBatchRecord
    {
        if ($batch->state === DirectBatchState::Uploading && $batch->remoteInputFileId !== null && $batch->remoteInputFileId !== '') {
            return $this->transactions->run(function () use ($batch): DirectBatchRecord {
                $locked = $this->batches->lockBatch($batch->id);
                if ($locked === null || $locked->revision !== $batch->revision) {
                    throw new OperationDenied('direct_batch_revision_conflict');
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
            $this->cancelBatchBeforeSubmit($batch, 'direct_batch_item_count_mismatch');

            return null;
        }

        $validationRows = $this->batches->findItemValidationRowsForBatch($batch->id);
        foreach ($items as $item) {
            if (! $this->isValidationRowActive($item, $validationRows[$item->physicalCallId] ?? null)) {
                $this->cancelBatchBeforeSubmit($batch, 'direct_batch_item_not_waiting');

                return null;
            }
        }

        try {
            $wires = $this->restoreWires($items);
            $directBatch = new DirectBatch($wires);
        } catch (DaemonStopRequested $stop) {
            throw $stop;
        } catch (Throwable) {
            $this->cancelBatchBeforeSubmit($batch, 'direct_batch_wire_invalid');

            return null;
        }

        if ($batch->manifestHash !== null && $directBatch->hash !== $batch->manifestHash) {
            $this->cancelBatchBeforeSubmit($batch, 'direct_batch_manifest_drift');

            return null;
        }

        $firstWire = $wires[0];
        $uploadPlan = $this->buildAuxiliaryPlan($directBatch, $firstWire, $batch->id, OperationPurpose::FileUpload, null);
        $uploadWire = $directBatch->upload($uploadPlan);

        try {
            $connection = $this->connections->for($firstWire->operation->context);
            $apiKey = $connection->credential();
        } catch (OperationDenied $denied) {
            if ($this->isPastDeadline($batch->providerDeadlineAt)) {
                $this->cancelBatchBeforeSubmit($batch, 'upload_'.$denied->getMessage());

                return null;
            }
            $this->reschedulePreClaimBackoff($batch, null, 'upload_'.$denied->getMessage());

            return null;
        }

        if ($batch->state === DirectBatchState::Sealed) {
            $batch = $this->transactions->run(function () use ($batch): DirectBatchRecord {
                $locked = $this->batches->lockBatch($batch->id);
                if ($locked === null || $locked->revision !== $batch->revision) {
                    throw new OperationDenied('direct_batch_revision_conflict');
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
            $this->handleUploadFailure($batch, null, 'upload_'.$denied->getMessage());

            return null;
        }

        $status = $response->status();
        if (! $response->successful()) {
            if (in_array($status, [400, 404, 422], true)) {
                $this->cancelBatchBeforeSubmit($batch, 'upload_rejected_http_'.$status, $status);

                return null;
            }
            $this->handleUploadFailure($batch, $status, 'upload_http_'.$status);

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
                throw new OperationDenied('direct_batch_revision_conflict');
            }

            return $this->batches->saveUploadedFileLocked($batch->id, $fileId, $locked->revision, $status);
        });
    }

    private function handleUploadFailure(DirectBatchRecord $batch, ?int $httpStatus, string $errorCode): void
    {
        if ($this->isPastDeadline($batch->providerDeadlineAt)) {
            $this->cancelBatchBeforeSubmit($batch, $errorCode, $httpStatus);

            return;
        }

        $nextPollAt = $this->nextBackoffAt($batch->pollAttempts);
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

    /** @param (\Closure(bool=): void)|null $heartbeat */
    private function handleSubmit(DirectBatchRecord $batch, ?\Closure $heartbeat): void
    {
        $submitAttemptId = (string) Str::uuid();

        try {
            $outcome = $this->sendGate->submit($batch->id, $submitAttemptId);
        } catch (DaemonStopRequested $stop) {
            throw $stop;
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() === 'direct_batch_cancelled_before_submit') {
                return;
            }
            $this->handlePostSubmitException($batch->id, $denied->getMessage());

            return;
        } catch (ReservationDeferred|OutboundUnavailable $transient) {
            $this->handlePostSubmitException($batch->id, $transient instanceof OutboundUnavailable ? 'provider_unavailable' : 'reservation_deferred');

            return;
        } catch (Throwable $failure) {
            ProcessLog::daemonError('reconcile', 'direct_batch_submit_exception', $failure, ['batch_id' => $batch->id]);
            $this->handlePostSubmitException($batch->id, 'submit_exception');

            return;
        }

        $current = $this->batches->findBatch($batch->id);
        if ($current === null || $current->state->isTerminal()) {
            return;
        }

        $status = $outcome->status;
        if ($status !== null && $status >= 200 && $status < 300) {
            $parsedJob = $this->parseSubmitSuccess($current->provider, $outcome->body() ?? '');
            if ($parsedJob !== null) {
                $this->wires->putArtifact($current->id, 'submit', $outcome->body() ?? '');
                $nextPollAt = $this->nextBackoffAt(0);
                $this->transactions->run(function () use ($current, $parsedJob, $nextPollAt, $status): void {
                    $locked = $this->batches->lockBatch($current->id);
                    if ($locked === null || $locked->state->isTerminal()) {
                        return;
                    }
                    $this->batches->markPollingLocked(
                        batchId: $current->id,
                        remoteJobId: $parsedJob['job_id'],
                        remoteStatus: $parsedJob['status'],
                        nextPollAt: $nextPollAt,
                        expectedRevision: $locked->revision,
                        lastHttpStatus: $status,
                    );
                });

                return;
            }

            // Malformed 2xx after claimed submit: NEVER auto-resubmit, move to submit_reconciling.
            $this->handleStaleSubmitting($current, $status, 'submit_malformed_2xx');

            return;
        }

        if ($this->isDefiniteSubmitRejection($status)) {
            $this->settleDefiniteSubmitRejection($current, $outcome, $heartbeat);

            return;
        }

        $errorCode = $status !== null ? 'submit_http_'.$status : ('submit_'.($outcome->failure !== null ? $outcome->failure->value : 'ambiguous'));
        $this->handleStaleSubmitting($current, $status, $errorCode);
    }

    private function handlePostSubmitException(string $batchId, string $errorCode): void
    {
        $current = $this->batches->findBatch($batchId);
        if ($current === null || $current->state->isTerminal()) {
            return;
        }

        if ($current->state === DirectBatchState::Submitting) {
            $this->handleStaleSubmitting($current, null, $errorCode);

            return;
        }

        if (in_array($current->state, [DirectBatchState::Sealed, DirectBatchState::Uploaded], true)) {
            if ($this->isPastDeadline($current->providerDeadlineAt)) {
                $this->cancelBatchBeforeSubmit($current, $errorCode);

                return;
            }
            $this->reschedulePreClaimBackoff($current, null, $errorCode);
        }
    }

    /** @param (\Closure(bool=): void)|null $heartbeat */
    private function settleDefiniteSubmitRejection(
        DirectBatchRecord $batch,
        ProviderTransportOutcome $outcome,
        ?\Closure $heartbeat,
    ): void {
        $status = (int) $outcome->status;
        $body = $outcome->body() ?? '';
        $headers = $outcome->headers;

        $items = $this->batches->itemsForBatch($batch->id);
        usort(
            $items,
            static fn (DirectBatchItemRecord $left, DirectBatchItemRecord $right): int => strcmp($left->physicalCallId, $right->physicalCallId),
        );

        $chunkSize = max(1, $this->configInt('settlement_chunk_size', self::DEFAULT_SETTLEMENT_CHUNK_SIZE, 1, 100));
        $anyUnknown = false;

        foreach (array_chunk($items, $chunkSize) as $chunk) {
            DaemonStopRequested::checkpoint($heartbeat);

            foreach ($chunk as $item) {
                if (! in_array($item->financialState, [DirectBatchItemFinancialState::Queued, DirectBatchItemFinancialState::Claimed], true)) {
                    if ($item->financialState === DirectBatchItemFinancialState::UnknownUnresolved) {
                        $anyUnknown = true;
                    }

                    continue;
                }

                $call = $this->requests->get($item->physicalCallId);
                $recorded = $this->recordItemReceipt($item, $call, $status, $body, $headers);
                if (! $recorded) {
                    $anyUnknown = true;
                }
            }
        }

        $finalItems = $this->batches->itemsForBatch($batch->id);
        foreach ($finalItems as $finalItem) {
            if (in_array($finalItem->financialState, [DirectBatchItemFinancialState::Queued, DirectBatchItemFinancialState::Claimed], true)) {
                return;
            }
            if ($finalItem->financialState === DirectBatchItemFinancialState::UnknownUnresolved) {
                $anyUnknown = true;
            }
        }

        $this->transactions->run(function () use ($batch, $anyUnknown, $status): void {
            $locked = $this->batches->lockBatch($batch->id);
            if ($locked === null || $locked->state->isTerminal()) {
                return;
            }
            $this->batches->markTerminalLocked(
                batchId: $batch->id,
                terminalState: $anyUnknown ? DirectBatchState::AmbiguousUnknown : DirectBatchState::Failed,
                expectedRevision: $locked->revision,
                lastHttpStatus: $status,
                lastErrorCode: 'submit_rejected_http_'.$status,
            );
        });
    }

    private function handleStaleSubmitting(
        DirectBatchRecord $batch,
        ?int $lastHttpStatus = null,
        string $errorCode = 'submit_interrupted',
    ): void {
        $nextPollAt = $this->nextBackoffAt($batch->reconcileAttempts);

        $this->transactions->run(function () use ($batch, $nextPollAt, $lastHttpStatus, $errorCode): void {
            $lockedItems = $this->batches->lockItemsForBatch($batch->id);
            foreach ($lockedItems as $item) {
                $call = $this->requests->lock($this->requests->get($item->physicalCallId));
                if ($call->outcome === null) {
                    $this->requests->interruptLocked($call, provedNotSent: false);
                }
            }

            $lockedBatch = $this->batches->lockBatch($batch->id);
            if ($lockedBatch === null || $lockedBatch->state !== DirectBatchState::Submitting) {
                return;
            }

            $this->batches->markSubmitReconcilingLocked(
                batchId: $batch->id,
                nextPollAt: $nextPollAt,
                expectedRevision: $lockedBatch->revision,
                lastHttpStatus: $lastHttpStatus,
                lastErrorCode: substr($errorCode, 0, 128),
            );
        });
    }

    private function handleSubmitReconciling(DirectBatchRecord $batch): void
    {
        if ($batch->manifestHash === null || $batch->manifestHash === '') {
            $this->markBatchAmbiguousUnknown($batch, 'reconcile_missing_manifest');

            return;
        }

        try {
            $context = PinnedLlmContext::restore($batch->contextJson);
            $apiKey = $this->connections->for($context)->credential();
        } catch (OperationDenied $denied) {
            $this->handleReconcileFailure($batch, null, 'reconcile_'.$denied->getMessage());

            return;
        }

        $maxPages = $this->configInt('reconcile_max_pages', self::DEFAULT_RECONCILE_MAX_PAGES, 1);
        $skewSeconds = $this->configInt('reconcile_clock_skew_seconds', self::DEFAULT_RECONCILE_CLOCK_SKEW_SECONDS, 0);
        $submitStartedTs = $batch->submitStartedAt !== null
            ? (new DateTimeImmutable($batch->submitStartedAt))->getTimestamp()
            : (new DateTimeImmutable($batch->createdAt))->getTimestamp();

        /** @var array<string, array<string, mixed>> $matches */
        $matches = [];
        $cursor = null;

        for ($page = 0; $page < $maxPages; $page++) {
            try {
                $response = $batch->provider === 'openai'
                    ? $this->transport->listOpenAiBatches($batch->origin, $apiKey, 100, $cursor)
                    : $this->transport->listGeminiBatches($batch->origin, $batch->apiVersion, $apiKey, 100, $cursor);
            } catch (OutboundUnavailable) {
                $this->handleReconcileFailure($batch, null, 'reconcile_outbound_unavailable');

                return;
            } catch (OperationDenied $denied) {
                $this->handleReconcileFailure($batch, null, 'reconcile_'.$denied->getMessage());

                return;
            }

            if (! $response->successful()) {
                $this->handleReconcileFailure($batch, $response->status(), 'reconcile_http_'.$response->status());

                return;
            }

            try {
                $decoded = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->handleReconcileFailure($batch, $response->status(), 'reconcile_invalid_json');

                return;
            }

            if (! is_array($decoded)) {
                $this->handleReconcileFailure($batch, $response->status(), 'reconcile_invalid_json');

                return;
            }

            if ($batch->provider === 'openai') {
                $entries = $decoded['data'] ?? null;
                if (! is_array($entries)) {
                    $this->handleReconcileFailure($batch, $response->status(), 'reconcile_invalid_openai_list');

                    return;
                }

                foreach ($entries as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $remoteId = $this->matchOpenAiListEntry($entry, $batch, $submitStartedTs, $skewSeconds);
                    if ($remoteId !== null) {
                        /** @var array<string, mixed> $entry */
                        $matches[$remoteId] = $entry;
                    }
                }

                if (($decoded['has_more'] ?? false) !== true) {
                    break;
                }
                $nextCursor = $decoded['last_id'] ?? null;
                if (! is_string($nextCursor) || $nextCursor === '' || $nextCursor === $cursor) {
                    break;
                }
                $cursor = $nextCursor;
            } else {
                $entries = $decoded['operations'] ?? ($decoded['batches'] ?? []);
                if (! is_array($entries)) {
                    $this->handleReconcileFailure($batch, $response->status(), 'reconcile_invalid_gemini_list');

                    return;
                }

                foreach ($entries as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $remoteId = $this->matchGeminiListEntry($entry, $batch, $submitStartedTs, $skewSeconds);
                    if ($remoteId !== null) {
                        /** @var array<string, mixed> $entry */
                        $matches[$remoteId] = $entry;
                    }
                }

                $nextToken = $decoded['nextPageToken'] ?? null;
                if (! is_string($nextToken) || $nextToken === '' || $nextToken === $cursor) {
                    break;
                }
                $cursor = $nextToken;
            }
        }

        if (count($matches) === 1) {
            foreach ($matches as $remoteJobId => $matchedEntry) {
                $remoteStatus = $batch->provider === 'openai'
                    ? (is_string($matchedEntry['status'] ?? null) && $matchedEntry['status'] !== '' ? $matchedEntry['status'] : 'validating')
                    : $this->extractGeminiEntryState($matchedEntry);

                $nextPollAt = $this->nextBackoffAt(0);
                $adopted = $this->transactions->run(function () use ($batch, $remoteJobId, $remoteStatus, $nextPollAt): bool {
                    $locked = $this->batches->lockBatch($batch->id);
                    if ($locked === null || $locked->revision !== $batch->revision || $locked->state !== DirectBatchState::SubmitReconciling) {
                        return false;
                    }
                    if ($this->batches->existsRemoteJobBinding($batch->provider, $batch->accountId, $remoteJobId)) {
                        return false;
                    }

                    $this->batches->markPollingLocked(
                        batchId: $batch->id,
                        remoteJobId: $remoteJobId,
                        remoteStatus: $remoteStatus,
                        nextPollAt: $nextPollAt,
                        expectedRevision: $locked->revision,
                        lastHttpStatus: 200,
                        pollAttempts: 0,
                    );

                    return true;
                });

                if (! $adopted) {
                    $this->handleReconcileFailure($batch, 200, 'reconcile_binding_conflict');
                }

                return;
            }
        }

        if (count($matches) > 1) {
            $this->markBatchAmbiguousUnknown($batch, 'reconcile_multiple_matches');

            return;
        }

        $this->handleReconcileFailure($batch, 200, 'reconcile_not_found');
    }

    private function handleReconcileFailure(DirectBatchRecord $batch, ?int $httpStatus, string $errorCode): void
    {
        if ($this->isPastReconcileDeadline($batch)) {
            $this->markBatchAmbiguousUnknown(
                $batch,
                $errorCode === 'reconcile_not_found' ? 'reconcile_deadline_exceeded' : $errorCode,
                $httpStatus,
            );

            return;
        }

        $nextPollAt = $this->nextBackoffAt($batch->reconcileAttempts);
        $this->transactions->run(function () use ($batch, $nextPollAt, $httpStatus, $errorCode): void {
            $locked = $this->batches->lockBatch($batch->id);
            if ($locked === null || $locked->revision !== $batch->revision || $locked->state !== DirectBatchState::SubmitReconciling) {
                return;
            }
            $this->batches->markSubmitReconcilingLocked(
                batchId: $batch->id,
                nextPollAt: $nextPollAt,
                expectedRevision: $locked->revision,
                lastHttpStatus: $httpStatus,
                lastErrorCode: substr($errorCode, 0, 128),
            );
        });
    }

    private function handlePolling(DirectBatchRecord $batch): ?DirectBatchRecord
    {
        if ($batch->remoteJobId === null || $batch->remoteJobId === '') {
            $this->markBatchAmbiguousUnknown($batch, 'polling_missing_remote_job_id');

            return null;
        }

        $items = $this->batches->itemsForBatch($batch->id);
        if ($items === []) {
            $this->markBatchAmbiguousUnknown($batch, 'polling_missing_items');

            return null;
        }

        $wires = $this->restoreWires($items);
        $directBatch = new DirectBatch($wires);
        $firstWire = $wires[0];

        $pollPlan = $this->buildAuxiliaryPlan($directBatch, $firstWire, $batch->id, OperationPurpose::Lookup, $batch->remoteJobId);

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
            $this->handlePollingFailure($batch, null, 'poll_'.$denied->getMessage());

            return null;
        }

        $status = $response->status();
        if (! $response->successful()) {
            $this->handlePollingFailure($batch, $status, 'poll_http_'.$status);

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
            if ($this->isPastDeadline($batch->providerDeadlineAt)) {
                $this->markBatchAmbiguousUnknown($batch, 'provider_deadline_exceeded', $status);

                return null;
            }

            $nextPollAt = $this->nextBackoffAt($batch->pollAttempts + 1);
            $remoteJobId = $batch->remoteJobId;

            return $this->transactions->run(function () use ($batch, $artifact, $remoteJobId, $inspect, $nextPollAt, $status): DirectBatchRecord {
                $locked = $this->batches->lockBatch($batch->id);
                if ($locked === null || $locked->revision !== $batch->revision) {
                    throw new OperationDenied('direct_batch_revision_conflict');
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
                throw new OperationDenied('direct_batch_revision_conflict');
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
        if ($this->isPastDeadline($batch->providerDeadlineAt)) {
            $this->markBatchAmbiguousUnknown($batch, 'provider_deadline_exceeded', $httpStatus);

            return;
        }

        $nextPollAt = $this->nextBackoffAt($batch->pollAttempts + 1);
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
    private function handleDownloading(DirectBatchRecord $batch, ?\Closure $heartbeat): ?DirectBatchRecord
    {
        if ($batch->provider !== 'openai') {
            return $this->transactions->run(function () use ($batch): DirectBatchRecord {
                $locked = $this->batches->lockBatch($batch->id);
                if ($locked === null || $locked->revision !== $batch->revision) {
                    throw new OperationDenied('direct_batch_revision_conflict');
                }

                return $this->batches->markSettlingLocked($batch->id, $locked->revision, $locked->remoteStatus);
            });
        }

        $items = $this->batches->itemsForBatch($batch->id);
        $wires = $this->restoreWires($items);
        $directBatch = new DirectBatch($wires);
        $firstWire = $wires[0];

        try {
            $apiKey = $this->connections->for($firstWire->operation->context)->credential();
        } catch (OperationDenied $denied) {
            $this->handleDownloadFailure($batch, null, 'download_'.$denied->getMessage());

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

            $dlPlan = $this->buildAuxiliaryPlan($directBatch, $firstWire, $current->id, OperationPurpose::Lookup, $fileId);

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
                $this->handleDownloadFailure($current, null, 'download_'.$denied->getMessage());

                return null;
            }

            $status = $response->status();
            if (! $response->successful()) {
                $this->handleDownloadFailure($current, $status, 'download_http_'.$status);

                return null;
            }

            $content = $response->body();
            $artifact = $this->wires->putArtifact($current->id, $kind, $content);
            $this->wires->getArtifact($artifact['disk'], $artifact['key'], $artifact['sha256']);

            $current = $this->transactions->run(function () use ($current, $kind, $artifact): DirectBatchRecord {
                $locked = $this->batches->lockBatch($current->id);
                if ($locked === null || $locked->revision !== $current->revision) {
                    throw new OperationDenied('direct_batch_revision_conflict');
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
                throw new OperationDenied('direct_batch_revision_conflict');
            }

            return $this->batches->markSettlingLocked($current->id, $locked->revision, $locked->remoteStatus);
        });
    }

    private function handleDownloadFailure(DirectBatchRecord $batch, ?int $httpStatus, string $errorCode): void
    {
        if ($this->isPastDeadline($batch->workWaitDeadlineAt)) {
            $this->markBatchAmbiguousUnknown($batch, 'download_deadline_exceeded', $httpStatus);

            return;
        }

        $nextPollAt = $this->nextBackoffAt($batch->pollAttempts);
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

    /** @param (\Closure(bool=): void)|null $heartbeat */
    private function handleSettling(DirectBatchRecord $batch, ?\Closure $heartbeat): void
    {
        if ($batch->remoteJobId === null || $batch->remoteJobId === '') {
            throw new ReceiptUnavailable('DirectBatch settling requires remote_job_id.');
        }

        if ($batch->remoteJobArtifactDisk === null
            || $batch->remoteJobArtifactKey === null
            || $batch->remoteJobArtifactSha256 === null) {
            throw new ReceiptUnavailable('DirectBatch job artifact metadata missing.');
        }

        $jobJson = $this->wires->getArtifact(
            $batch->remoteJobArtifactDisk,
            $batch->remoteJobArtifactKey,
            $batch->remoteJobArtifactSha256,
        );

        /** @var array<string, string> $files */
        $files = [];
        if ($batch->remoteOutputFileId !== null && $batch->remoteOutputFileId !== '') {
            if ($batch->remoteOutputArtifactDisk === null
                || $batch->remoteOutputArtifactKey === null
                || $batch->remoteOutputArtifactSha256 === null) {
                throw new ReceiptUnavailable('DirectBatch output artifact metadata missing.');
            }
            $files[$batch->remoteOutputFileId] = $this->wires->getArtifact(
                $batch->remoteOutputArtifactDisk,
                $batch->remoteOutputArtifactKey,
                $batch->remoteOutputArtifactSha256,
            );
        }
        if ($batch->remoteErrorFileId !== null && $batch->remoteErrorFileId !== '') {
            if ($batch->remoteErrorArtifactDisk === null
                || $batch->remoteErrorArtifactKey === null
                || $batch->remoteErrorArtifactSha256 === null) {
                throw new ReceiptUnavailable('DirectBatch error artifact metadata missing.');
            }
            $files[$batch->remoteErrorFileId] = $this->wires->getArtifact(
                $batch->remoteErrorArtifactDisk,
                $batch->remoteErrorArtifactKey,
                $batch->remoteErrorArtifactSha256,
            );
        }

        $items = $this->batches->itemsForBatch($batch->id);
        $wires = $this->restoreWires($items);
        $directBatch = new DirectBatch($wires);
        $inspect = $directBatch->inspect($batch->remoteJobId, $jobJson, $files);

        $unsettled = array_values(array_filter(
            $items,
            static fn (DirectBatchItemRecord $item): bool => in_array($item->financialState, [
                DirectBatchItemFinancialState::Queued,
                DirectBatchItemFinancialState::Claimed,
            ], true),
        ));

        $chunkSize = max(1, $this->configInt('settlement_chunk_size', self::DEFAULT_SETTLEMENT_CHUNK_SIZE, 1, 100));
        foreach (array_chunk($unsettled, $chunkSize) as $chunk) {
            DaemonStopRequested::checkpoint($heartbeat);

            foreach ($chunk as $item) {
                $rawEntry = $inspect['items'][$item->logicalKey] ?? null;
                if ($rawEntry !== null) {
                    $this->settleMatchedItem($batch, $directBatch->hash, $item, $rawEntry);
                } elseif (in_array($item->logicalKey, $inspect['missing'], true)) {
                    $this->markItemUnknownUnresolvedLocked($item);
                } else {
                    $this->markItemUnknownUnresolvedLocked($item);
                }
            }
        }

        $finalItems = $this->batches->itemsForBatch($batch->id);
        foreach ($finalItems as $finalItem) {
            if (! in_array($finalItem->financialState, [
                DirectBatchItemFinancialState::ReceiptRecorded,
                DirectBatchItemFinancialState::NotSent,
                DirectBatchItemFinancialState::UnknownUnresolved,
            ], true)) {
                return;
            }
        }

        $terminalState = match ($inspect['state']) {
            'expired', 'JOB_STATE_EXPIRED' => DirectBatchState::Expired,
            'failed', 'JOB_STATE_FAILED', 'cancelled', 'JOB_STATE_CANCELLED' => DirectBatchState::Failed,
            'completed', 'JOB_STATE_SUCCEEDED' => DirectBatchState::Completed,
            default => throw new InvalidArgumentException("Unexpected terminal DirectBatch state: {$inspect['state']}."),
        };

        $this->transactions->run(function () use ($batch, $terminalState, $inspect): void {
            $locked = $this->batches->lockBatch($batch->id);
            if ($locked === null || $locked->revision !== $batch->revision || $locked->state->isTerminal()) {
                return;
            }
            $this->batches->markTerminalLocked(
                batchId: $batch->id,
                terminalState: $terminalState,
                expectedRevision: $locked->revision,
                remoteStatus: $inspect['state'],
            );
        });
    }

    private function settleMatchedItem(
        DirectBatchRecord $batch,
        string $manifestHash,
        DirectBatchItemRecord $item,
        string $rawEntryJson,
    ): void {
        try {
            $entry = json_decode($rawEntryJson, false, 512, JSON_THROW_ON_ERROR);
            if (! is_object($entry)) {
                throw new InvalidArgumentException('Batch item entry must decode to an object.');
            }
            $mapped = $this->mapper->map(
                provider: $batch->provider,
                entry: $entry,
                jobId: (string) $batch->remoteJobId,
                manifestHash: $batch->manifestHash ?? $manifestHash,
                errorFileId: $batch->remoteErrorFileId,
                customId: $item->logicalKey,
            );
        } catch (DaemonStopRequested $stop) {
            throw $stop;
        } catch (Throwable) {
            $this->markItemUnknownUnresolvedLocked($item);

            return;
        }

        $call = $this->requests->get($item->physicalCallId);
        $this->recordItemReceipt($item, $call, $mapped['status'], $mapped['body'], $mapped['headers']);
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    private function recordItemReceipt(
        DirectBatchItemRecord $item,
        ProviderCall $call,
        int $status,
        string $body,
        array $headers,
    ): bool {
        try {
            $receipt = $call->receiptHash !== null
                ? $this->receipts->inspect($call)
                : $this->receipts->put($call, $status, $body, $headers);
        } catch (OperationDenied) {
            $this->markItemUnknownUnresolvedLocked($item);

            return false;
        }

        if ($receipt === null) {
            $this->markItemUnknownUnresolvedLocked($item);

            return false;
        }

        try {
            $this->transactions->run(function () use ($item, $receipt): void {
                $lockedCall = $this->requests->lock($this->requests->get($item->physicalCallId));
                $lockedItem = $this->batches->lockItemByPhysicalCall($item->physicalCallId);
                if ($lockedItem === null) {
                    return;
                }

                if ($lockedCall->receiptHash === null) {
                    $this->requests->acceptReceiptLocked($receipt);
                } elseif ($lockedCall->receiptHash !== $receipt->hash) {
                    throw new OperationDenied('immutable_receipt_conflict');
                }

                $this->batches->updateItemFinancialStateLocked(
                    itemId: $lockedItem->id,
                    financialState: DirectBatchItemFinancialState::ReceiptRecorded,
                    receiptOutcome: $receipt->assessment->outcome->value,
                );

                $this->wake->wakeIfLiveLocked($item->physicalCallId, receipt: $receipt);
            });

            return true;
        } catch (OperationDenied) {
            $this->markItemUnknownUnresolvedLocked($item);

            return false;
        }
    }

    private function markItemUnknownUnresolvedLocked(DirectBatchItemRecord $item): void
    {
        $this->transactions->run(function () use ($item): void {
            $lockedCall = $this->requests->lock($this->requests->get($item->physicalCallId));
            $lockedItem = $this->batches->lockItemByPhysicalCall($item->physicalCallId);
            if ($lockedItem === null) {
                return;
            }

            if ($lockedCall->outcome === null) {
                $this->requests->interruptLocked($lockedCall, provedNotSent: false);
            }

            $this->batches->updateItemFinancialStateLocked(
                itemId: $lockedItem->id,
                financialState: DirectBatchItemFinancialState::UnknownUnresolved,
                receiptOutcome: 'unknown',
            );

            $this->wake->wakeIfLiveLocked($item->physicalCallId, unknownUnresolved: true);
        });
    }

    private function markBatchAmbiguousUnknown(
        DirectBatchRecord $batch,
        string $errorCode,
        ?int $httpStatus = null,
    ): void {
        $this->transactions->run(function () use ($batch, $errorCode, $httpStatus): void {
            $lockedItems = $this->batches->lockItemsForBatch($batch->id);
            foreach ($lockedItems as $item) {
                $call = $this->requests->lock($this->requests->get($item->physicalCallId));
                if ($call->outcome === null) {
                    $this->requests->interruptLocked($call, provedNotSent: false);
                }

                if (in_array($item->financialState, [
                    DirectBatchItemFinancialState::Queued,
                    DirectBatchItemFinancialState::Claimed,
                ], true)) {
                    $this->batches->updateItemFinancialStateLocked(
                        itemId: $item->id,
                        financialState: DirectBatchItemFinancialState::UnknownUnresolved,
                        receiptOutcome: 'unknown',
                    );
                }

                $this->wake->wakeIfLiveLocked($item->physicalCallId, unknownUnresolved: true);
            }

            $lockedBatch = $this->batches->lockBatch($batch->id);
            if ($lockedBatch === null || $lockedBatch->state->isTerminal()) {
                return;
            }

            $this->batches->markTerminalLocked(
                batchId: $batch->id,
                terminalState: DirectBatchState::AmbiguousUnknown,
                expectedRevision: $lockedBatch->revision,
                lastHttpStatus: $httpStatus,
                lastErrorCode: substr($errorCode, 0, 128),
            );
        });
    }

    private function cancelBatchBeforeSubmit(
        DirectBatchRecord $batch,
        string $reason,
        ?int $httpStatus = null,
    ): void {
        $items = $this->batches->itemsForBatch($batch->id);
        usort(
            $items,
            static fn (DirectBatchItemRecord $left, DirectBatchItemRecord $right): int => strcmp($left->physicalCallId, $right->physicalCallId),
        );

        $this->transactions->run(function () use ($batch, $items, $reason, $httpStatus): void {
            foreach ($items as $item) {
                $call = $this->requests->lock($this->requests->get($item->physicalCallId));
                if (! $call->claimed && $call->outcome === null) {
                    $this->requests->interruptLocked($call, provedNotSent: true);
                }

                $lockedItem = $this->batches->lockItemByPhysicalCall($item->physicalCallId);
                if ($lockedItem === null) {
                    continue;
                }

                if ($lockedItem->financialState === DirectBatchItemFinancialState::Queued) {
                    $this->batches->updateItemFinancialStateLocked(
                        $lockedItem->id,
                        DirectBatchItemFinancialState::NotSent,
                    );
                }

                $woken = $this->wake->wakeIfLiveLocked($item->physicalCallId, provedNotSent: true);
                if (! $woken && in_array($lockedItem->consumerState, [
                    DirectBatchItemConsumerState::Waiting,
                    DirectBatchItemConsumerState::Woken,
                ], true)) {
                    $this->batches->updateItemConsumerStateLocked($lockedItem->id, DirectBatchItemConsumerState::Cancelled);
                }
            }

            $lockedBatch = $this->batches->lockBatch($batch->id);
            if ($lockedBatch === null || $lockedBatch->state->isTerminal()) {
                return;
            }

            $this->batches->markTerminalLocked(
                batchId: $batch->id,
                terminalState: DirectBatchState::CancelledBeforeSubmit,
                expectedRevision: $lockedBatch->revision,
                lastHttpStatus: $httpStatus,
                lastErrorCode: substr($reason, 0, 128),
            );
        });
    }

    private function reschedulePreClaimBackoff(DirectBatchRecord $batch, ?int $httpStatus, string $errorCode): void
    {
        $nextPollAt = $this->nextBackoffAt($batch->pollAttempts);
        $this->transactions->run(function () use ($batch, $nextPollAt, $httpStatus, $errorCode): void {
            $locked = $this->batches->lockBatch($batch->id);
            if ($locked === null || $locked->revision !== $batch->revision || $locked->state->isTerminal()) {
                return;
            }
            $this->batches->rescheduleNextPollLocked(
                batchId: $batch->id,
                nextPollAt: $nextPollAt,
                expectedRevision: $locked->revision,
                lastHttpStatus: $httpStatus,
                lastErrorCode: substr($errorCode, 0, 128),
            );
        });
    }

    private function rescheduleAfterUnexpectedError(DirectBatchRecord $batch): void
    {
        try {
            $current = $this->batches->findBatch($batch->id);
            if ($current === null || $current->state->isTerminal()) {
                return;
            }
            if ($current->state === DirectBatchState::Submitting) {
                $this->handleStaleSubmitting($current, null, 'unexpected_processor_error');

                return;
            }
            $nextPollAt = $this->nextBackoffAt($current->pollAttempts);
            $this->transactions->run(function () use ($current, $nextPollAt): void {
                $locked = $this->batches->lockBatch($current->id);
                if ($locked === null || $locked->revision !== $current->revision || $locked->state->isTerminal()) {
                    return;
                }
                if ($locked->state === DirectBatchState::Uploading) {
                    $this->batches->revertUploadingToSealedLocked($current->id, $nextPollAt, $locked->revision, null, 'unexpected_processor_error');
                } else {
                    $this->batches->rescheduleNextPollLocked($current->id, $nextPollAt, $locked->revision, null, 'unexpected_processor_error');
                }
            });
        } catch (Throwable) {
            // Do not mask primary error.
        }
    }

    /**
     * @param  list<DirectBatchItemRecord>  $items
     * @return non-empty-list<ProviderWireRequest>
     */
    private function restoreWires(array $items): array
    {
        $wires = [];
        foreach ($items as $item) {
            $wires[] = $this->wires->restore($item);
        }
        if ($wires === []) {
            throw new InvalidArgumentException('DirectBatch requires at least one item.');
        }

        return $wires;
    }

    private function isValidationRowActive(DirectBatchItemRecord $item, ?LedgerRow $row): bool
    {
        if ($row === null) {
            return false;
        }
        if ($item->financialState !== DirectBatchItemFinancialState::Queued
            || $item->consumerState !== DirectBatchItemConsumerState::Waiting) {
            return false;
        }
        if ($row->nullableString('live_work_id') === null
            || $row->nullableString('work_state') !== WorkState::Deferred->value
            || $row->nullableString('work_reason_code') !== DeferralReason::WaitingRemoteJob->value
            || $row->nullableString('work_input_hash') !== $item->expectedInputHash) {
            return false;
        }
        $intentId = $row->nullableString('intent_id');
        if ($intentId !== null && $row->nullableString('intent_state') !== IntentState::Active->value) {
            return false;
        }

        return $row->bool('recovery_active');
    }

    private function markPrunedConsumerStateLocked(DirectBatchItemRecord $item, ?LedgerRow $row): void
    {
        if (! in_array($item->consumerState, [
            DirectBatchItemConsumerState::Waiting,
            DirectBatchItemConsumerState::Woken,
        ], true)) {
            return;
        }

        $workState = $row?->nullableString('work_state');
        $this->batches->updateItemConsumerStateLocked(
            $item->id,
            $workState === WorkState::Cancelled->value
                ? DirectBatchItemConsumerState::Cancelled
                : DirectBatchItemConsumerState::Superseded,
        );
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

    /**
     * @return array{job_id: string, status: string}|null
     */
    private function parseSubmitSuccess(string $provider, string $body): ?array
    {
        if ($body === '') {
            return null;
        }

        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        if ($provider === 'openai') {
            $id = $decoded['id'] ?? null;
            if (! is_string($id) || preg_match('/^batch[A-Za-z0-9_-]{1,160}$/D', $id) !== 1) {
                return null;
            }
            $status = is_string($decoded['status'] ?? null) && $decoded['status'] !== ''
                ? $decoded['status']
                : 'validating';

            return ['job_id' => $id, 'status' => $status];
        }

        if ($provider === 'gemini') {
            $name = $decoded['name'] ?? null;
            if (! is_string($name) || preg_match('~^batches/[A-Za-z0-9_-]{1,160}$~D', $name) !== 1) {
                return null;
            }
            $status = $this->extractGeminiEntryState($decoded);

            return ['job_id' => $name, 'status' => $status];
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function matchOpenAiListEntry(array $entry, DirectBatchRecord $batch, int $submitStartedTs, int $skewSeconds): ?string
    {
        $remoteId = $entry['id'] ?? null;
        if (! is_string($remoteId) || preg_match('/^batch[A-Za-z0-9_-]{1,160}$/D', $remoteId) !== 1) {
            return null;
        }

        $metadata = is_array($entry['metadata'] ?? null) ? $entry['metadata'] : [];
        $manifest = $metadata['manifest'] ?? null;
        if (! is_string($manifest) || $manifest !== $batch->manifestHash) {
            return null;
        }

        $inputFileId = $entry['input_file_id'] ?? null;
        if (! is_string($inputFileId) || $inputFileId !== $batch->remoteInputFileId) {
            return null;
        }

        if (is_int($entry['created_at'] ?? null) && $entry['created_at'] < ($submitStartedTs - $skewSeconds)) {
            return null;
        }

        if ($this->batches->existsRemoteJobBinding($batch->provider, $batch->accountId, $remoteId)) {
            return null;
        }

        return $remoteId;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function matchGeminiListEntry(array $entry, DirectBatchRecord $batch, int $submitStartedTs, int $skewSeconds): ?string
    {
        $remoteId = $entry['name'] ?? null;
        if (! is_string($remoteId) || preg_match('~^batches/[A-Za-z0-9_-]{1,160}$~D', $remoteId) !== 1) {
            return null;
        }

        $metadata = is_array($entry['metadata'] ?? null) ? $entry['metadata'] : [];
        $rawDisplayName = $entry['displayName'] ?? ($metadata['displayName'] ?? null);
        $displayName = is_string($rawDisplayName) ? $rawDisplayName : '';
        if ($displayName !== $batch->manifestHash) {
            return null;
        }

        $entryModel = $entry['model'] ?? ($metadata['model'] ?? null);
        if (is_string($entryModel) && $entryModel !== ''
            && $entryModel !== $batch->model
            && $entryModel !== 'models/'.$batch->model) {
            return null;
        }

        $rawCreateTime = $entry['createTime'] ?? ($metadata['createTime'] ?? null);
        if (is_string($rawCreateTime) && $rawCreateTime !== '') {
            $parsedTs = strtotime($rawCreateTime);
            if ($parsedTs !== false && $parsedTs < ($submitStartedTs - $skewSeconds)) {
                return null;
            }
        }

        if ($this->batches->existsRemoteJobBinding($batch->provider, $batch->accountId, $remoteId)) {
            return null;
        }

        return $remoteId;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    private function extractGeminiEntryState(array $entry): string
    {
        $metadata = is_array($entry['metadata'] ?? null) ? $entry['metadata'] : [];
        $state = $metadata['state'] ?? ($entry['state'] ?? null);

        return is_string($state) && $state !== '' ? $state : 'JOB_STATE_PENDING';
    }

    private function isDefiniteSubmitRejection(?int $status): bool
    {
        if ($status === null) {
            return false;
        }

        if ($status === 503) {
            return true;
        }

        return $status >= 400 && $status < 500 && ! in_array($status, [408, 409], true);
    }

    private function isPastDeadline(string $deadline): bool
    {
        return $this->clock->dbNow()->value >= new DateTimeImmutable($deadline);
    }

    private function isPastReconcileDeadline(DirectBatchRecord $batch): bool
    {
        $anchor = new DateTimeImmutable($batch->submittedAt ?? $batch->submitStartedAt ?? $batch->createdAt);
        $seconds = $this->configInt('reconcile_deadline_seconds', self::DEFAULT_RECONCILE_DEADLINE_SECONDS, 60);

        return $this->clock->dbNow()->value >= $anchor->modify("+{$seconds} seconds");
    }

    private function nextBackoffAt(int $attempts): DateTimeImmutable
    {
        $base = $this->configInt('poll_interval_seconds', self::DEFAULT_POLL_INTERVAL_SECONDS, 1);
        $max = $this->configInt('max_poll_interval_seconds', self::DEFAULT_MAX_POLL_INTERVAL_SECONDS, 5);
        $shift = min(10, max(0, $attempts));
        $delay = min($max, $base * (1 << $shift));

        return $this->clock->dbNow()->value->modify("+{$delay} seconds");
    }

    private function buildAuxiliaryPlan(
        DirectBatch $directBatch,
        ProviderWireRequest $firstWire,
        string $batchId,
        OperationPurpose $purpose,
        ?string $remoteId,
    ): ProviderOperationPlan {
        $basePricing = $firstWire->operation->pricing;
        $auxPricing = new PricingSnapshot(
            currency: $basePricing->currency,
            version: $basePricing->version,
            purpose: $purpose,
            inputMaxTokens: $basePricing->inputMaxTokens,
            outputMaxTokens: $basePricing->outputMaxTokens,
            thinkingMaxTokens: 0,
            thinkingIncludedInOutput: true,
            inputPerMillion: 0,
            outputPerMillion: 0,
            thinkingPerMillion: 0,
            fixedCharge: 0,
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: 0,
            boundEvidence: $basePricing->boundEvidence,
            validUntil: $basePricing->validUntil,
            schemaVersion: $basePricing->schemaVersion,
            tierMultiplier: '1.0',
        );

        return new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $firstWire->operation->identity->recipeHash,
                inputHash: $directBatch->inputHash($purpose, $remoteId),
                purpose: $purpose,
                semanticReaskOrdinal: 0,
                replayIntentId: $batchId,
            ),
            context: $firstWire->operation->context,
            pricing: $auxPricing,
            consumerCorrelationId: $batchId,
            maxPhysicalAttempts: 1,
        );
    }

    private function configInt(string $key, int $default, int $min, ?int $max = null): int
    {
        $config = config('llm.direct_batch', []);
        $raw = is_array($config) ? ($config[$key] ?? null) : null;
        $value = is_int($raw) ? max($min, $raw) : $default;

        return $max !== null ? min($max, $value) : $value;
    }
}
