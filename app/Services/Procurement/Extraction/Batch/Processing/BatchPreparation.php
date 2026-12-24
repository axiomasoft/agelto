<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch\Processing;

use App\Dto\Procurement\Ai\Batch\DirectBatchItemRecord;
use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Enums\Procurement\Ai\Batch\DirectBatchDenial;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Extraction\Batch\DirectBatchProcessWake;
use App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Throwable;

final readonly class BatchPreparation
{
    public function __construct(
        private DirectBatchRepository $batches,
        private DirectBatchWireStorage $wires,
        private DirectBatchProcessWake $wake,
        private RequestRepository $requests,
        private ProcessTransaction $transactions,
        private BatchFailureTransitions $failures,
        private BatchWireReader $payloads,
    ) {}

    public function pruneBatchItemsBeforeSeal(DirectBatchRecord $batch): ?DirectBatchRecord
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
                    lastErrorCode: DirectBatchDenial::Empty->value,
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
                    lastErrorCode: DirectBatchDenial::PrunedEmpty->value,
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

    public function handleUnsealedBatch(DirectBatchRecord $batch): ?DirectBatchRecord
    {
        $pruned = $this->pruneBatchItemsBeforeSeal($batch);
        if ($pruned === null || $pruned->state->isTerminal()) {
            return null;
        }

        $items = $this->batches->itemsForBatch($pruned->id);
        if ($items === []) {
            $this->failures->cancelBatchBeforeSubmit($pruned, DirectBatchDenial::Empty->value);

            return null;
        }

        try {
            $wires = $this->payloads->restoreWires($items);
            $directBatch = new DirectBatch($wires);
        } catch (DaemonStopRequested $stop) {
            throw $stop;
        } catch (Throwable) {
            $this->failures->cancelBatchBeforeSubmit($pruned, DirectBatchDenial::ManifestInvalid->value);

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

    public function isValidationRowActive(DirectBatchItemRecord $item, ?LedgerRow $row): bool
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
}
