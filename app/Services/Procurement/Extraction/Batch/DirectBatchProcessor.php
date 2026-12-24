<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Enums\Procurement\Ai\Batch\DirectBatchProvider;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Services\Procurement\Extraction\Batch\Processing\BatchFailureTransitions;
use App\Services\Procurement\Extraction\Batch\Processing\BatchPreparation;
use App\Services\Procurement\Extraction\Batch\Processing\BatchResultRetrieval;
use App\Services\Procurement\Extraction\Batch\Processing\BatchRetrySchedule;
use App\Services\Procurement\Extraction\Batch\Processing\BatchSettlement;
use App\Services\Procurement\Extraction\Batch\Processing\BatchSubmission;
use App\Services\Procurement\Extraction\Batch\Processing\BatchSubmissionReconciliation;
use App\Services\Procurement\Extraction\Batch\Processing\BatchSubmissionResponse;
use App\Services\Procurement\Extraction\Batch\Processing\BatchUpload;
use App\Services\Procurement\Extraction\Batch\Processing\BatchWireReader;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Str;
use Throwable;

/**
 * Асинхронный процессор жизненного цикла партий DirectBatch внутри ReconcileDaemon.
 */
final readonly class DirectBatchProcessor implements ReconcileCategory
{
    private const int DEFAULT_ACTIONABLE_LIMIT = 10;

    private BatchRetrySchedule $timing;

    private BatchPreparation $preparation;

    private BatchUpload $upload;

    private BatchSettlement $settlement;

    private BatchSubmission $submission;

    private BatchSubmissionReconciliation $reconciliation;

    private BatchResultRetrieval $results;

    public function __construct(
        private DirectBatchPolicy $policy,
        private DirectBatchRepository $batches,
        DirectBatchWireStorage $wires,
        DirectBatchTransport $transport,
        DirectBatchSendGate $sendGate,
        DirectBatchReceiptMapper $mapper,
        DirectBatchProcessWake $wake,
        AnalysisProviderConnections $connections,
        RequestRepository $requests,
        ReceiptStore $receipts,
        private ProcessTransaction $transactions,
        ProcessClock $clock,
    ) {
        $this->timing = new BatchRetrySchedule($policy, $clock);
        $failures = new BatchFailureTransitions($batches, $wake, $requests, $transactions, $this->timing);
        $payloads = new BatchWireReader($wires);
        $this->preparation = new BatchPreparation(
            $batches,
            $wires,
            $wake,
            $requests,
            $transactions,
            $failures,
            $payloads,
        );
        $this->upload = new BatchUpload(
            $batches,
            $transport,
            $connections,
            $transactions,
            $this->preparation,
            $failures,
            $this->timing,
            $payloads,
        );
        $this->settlement = new BatchSettlement(
            $policy,
            $batches,
            $wires,
            $mapper,
            $wake,
            $requests,
            $receipts,
            $transactions,
            $payloads,
        );
        $responses = new BatchSubmissionResponse;
        $this->submission = new BatchSubmission(
            $batches,
            $wires,
            $sendGate,
            $requests,
            $transactions,
            $this->settlement,
            $failures,
            $this->timing,
            $responses,
        );
        $this->reconciliation = new BatchSubmissionReconciliation(
            $policy,
            $batches,
            $transport,
            $connections,
            $transactions,
            $failures,
            $this->timing,
            $responses,
        );
        $this->results = new BatchResultRetrieval(
            $batches,
            $wires,
            $transport,
            $connections,
            $transactions,
            $clock,
            $failures,
            $this->timing,
            $payloads,
        );
    }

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
            $leaseSeconds = $this->policy->processorLeaseSeconds;
            $batch = $this->batches->claimProcessorLease($collectingId, $token, $leaseSeconds);
            if ($batch === null) {
                continue;
            }

            try {
                $afterPrune = $this->preparation->pruneBatchItemsBeforeSeal($batch);
                if ($afterPrune === null || $afterPrune->revision !== $batch->revision) {
                    $processed++;
                }
            } finally {
                $this->batches->releaseProcessorLease($collectingId, $token);
            }
        }

        DaemonStopRequested::checkpoint($heartbeat);

        $processed += $this->batches->sealDueCollecting(
            maxItems: $this->policy->maxItems,
            maxOpenAiBytes: $this->policy->maxOpenAiBytes,
            maxGeminiBytes: $this->policy->maxGeminiBytes,
            collectWindowSeconds: $this->policy->collectWindowSeconds,
        );

        foreach ($this->batches->nextActionableBatchIds(self::DEFAULT_ACTIONABLE_LIMIT) as $batchId) {
            DaemonStopRequested::checkpoint($heartbeat);

            $token = (string) Str::uuid();
            $leaseSeconds = $this->policy->processorLeaseSeconds;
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
            $current = $this->preparation->handleUnsealedBatch($current);
            if ($current === null || $current->state->isTerminal()) {
                return 1;
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        if ($current->state === DirectBatchState::Sealed && $current->provider === DirectBatchProvider::OpenAi->value) {
            $current = $this->upload->handleOpenAiUpload($current);
            if ($current === null || $current->state->isTerminal() || $current->state !== DirectBatchState::Uploaded) {
                return 1;
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        if ($current->state === DirectBatchState::Uploading) {
            $current = $this->upload->handleOpenAiUpload($current);
            if ($current === null || $current->state->isTerminal() || $current->state !== DirectBatchState::Uploaded) {
                return 1;
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        if (($current->state === DirectBatchState::Sealed && $current->provider === DirectBatchProvider::Gemini->value)
            || $current->state === DirectBatchState::Uploaded) {
            $this->submission->handleSubmit($current, $heartbeat);

            return 1;
        }

        if ($current->state === DirectBatchState::Submitting) {
            $this->submission->handleStaleSubmitting($current);

            return 1;
        }

        if ($current->state === DirectBatchState::SubmitReconciling) {
            $this->reconciliation->handleSubmitReconciling($current);

            return 1;
        }

        if ($current->state === DirectBatchState::Polling) {
            $current = $this->results->handlePolling($current);
            if ($current === null
                || $current->state->isTerminal()
                || ! in_array($current->state, [DirectBatchState::Downloading, DirectBatchState::Settling], true)) {
                return 1;
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        if ($current->state === DirectBatchState::Downloading) {
            $current = $this->results->handleDownloading($current, $heartbeat);
            if ($current === null || $current->state->isTerminal() || $current->state !== DirectBatchState::Settling) {
                return 1;
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        if ($current->state === DirectBatchState::Settling) {
            $this->settlement->handleSettling($current, $heartbeat);

            return 1;
        }

        return 0;
    }

    private function rescheduleAfterUnexpectedError(DirectBatchRecord $batch): void
    {
        try {
            $current = $this->batches->findBatch($batch->id);
            if ($current === null || $current->state->isTerminal()) {
                return;
            }
            if ($current->state === DirectBatchState::Submitting) {
                $this->submission->handleStaleSubmitting($current, null, 'unexpected_processor_error');

                return;
            }
            $nextPollAt = $this->timing->nextBackoffAt($current->pollAttempts);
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
}
