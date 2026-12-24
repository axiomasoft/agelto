<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch\Processing;

use App\Dto\Procurement\Ai\Batch\DirectBatchError;
use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Enums\Procurement\Ai\Batch\DirectBatchDenial;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchSendGate;
use App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Str;
use Proxyma\Domain\Admission\ReservationDeferred;
use Throwable;

final readonly class BatchSubmission
{
    public function __construct(
        private DirectBatchRepository $batches,
        private DirectBatchWireStorage $wires,
        private DirectBatchSendGate $sendGate,
        private RequestRepository $requests,
        private ProcessTransaction $transactions,
        private BatchSettlement $settlement,
        private BatchFailureTransitions $failures,
        private BatchRetrySchedule $timing,
        private BatchSubmissionResponse $responses,
    ) {}

    /** @param (\Closure(bool=): void)|null $heartbeat */
    public function handleSubmit(DirectBatchRecord $batch, ?\Closure $heartbeat): void
    {
        $submitAttemptId = (string) Str::uuid();

        try {
            $outcome = $this->sendGate->submit($batch->id, $submitAttemptId);
        } catch (DaemonStopRequested $stop) {
            throw $stop;
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() === DirectBatchDenial::CancelledBeforeSubmit->value) {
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
            $parsedJob = $this->responses->parseSubmitSuccess($current->provider, $outcome->body() ?? '');
            if ($parsedJob !== null) {
                $this->wires->putArtifact($current->id, 'submit', $outcome->body() ?? '');
                $nextPollAt = $this->timing->nextBackoffAt(0);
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

        if ($this->responses->isDefiniteSubmitRejection($status)) {
            $this->settlement->settleDefiniteSubmitRejection($current, $outcome, $heartbeat);

            return;
        }

        $errorCode = $status !== null ? DirectBatchError::submit('http_'.$status)->value : DirectBatchError::submit($outcome->failure->value ?? 'ambiguous')->value;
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
            if ($this->timing->isPastDeadline($current->providerDeadlineAt)) {
                $this->failures->cancelBatchBeforeSubmit($current, $errorCode);

                return;
            }
            $this->failures->reschedulePreClaimBackoff($current, null, $errorCode);
        }
    }

    public function handleStaleSubmitting(
        DirectBatchRecord $batch,
        ?int $lastHttpStatus = null,
        string $errorCode = 'submit_interrupted',
    ): void {
        $nextPollAt = $this->timing->nextBackoffAt($batch->reconcileAttempts);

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
}
