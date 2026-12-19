<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch\Processing;

use App\Dto\Procurement\Ai\Batch\DirectBatchItemRecord;
use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchProcessWake;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;

final readonly class BatchFailureTransitions
{
    public function __construct(
        private DirectBatchRepository $batches,
        private DirectBatchProcessWake $wake,
        private RequestRepository $requests,
        private ProcessTransaction $transactions,
        private BatchRetrySchedule $timing,
    ) {}

    public function markBatchAmbiguousUnknown(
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

    public function cancelBatchBeforeSubmit(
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

    public function reschedulePreClaimBackoff(DirectBatchRecord $batch, ?int $httpStatus, string $errorCode): void
    {
        $nextPollAt = $this->timing->nextBackoffAt($batch->pollAttempts);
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
}
