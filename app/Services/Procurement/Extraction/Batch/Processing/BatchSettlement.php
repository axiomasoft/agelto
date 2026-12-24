<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch\Processing;

use App\Dto\Procurement\Ai\Batch\DirectBatchError;
use App\Dto\Procurement\Ai\Batch\DirectBatchItemRecord;
use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchPolicy;
use App\Services\Procurement\Extraction\Batch\DirectBatchProcessWake;
use App\Services\Procurement\Extraction\Batch\DirectBatchReceiptMapper;
use App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Errors\OperationDenied;
use ControLlm\Errors\ReceiptUnavailable;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use InvalidArgumentException;
use Throwable;

final readonly class BatchSettlement
{
    public function __construct(
        private DirectBatchPolicy $policy,
        private DirectBatchRepository $batches,
        private DirectBatchWireStorage $wires,
        private DirectBatchReceiptMapper $mapper,
        private DirectBatchProcessWake $wake,
        private RequestRepository $requests,
        private ReceiptStore $receipts,
        private ProcessTransaction $transactions,
        private BatchWireReader $payloads,
    ) {}

    /** @param (\Closure(bool=): void)|null $heartbeat */
    public function settleDefiniteSubmitRejection(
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

        $chunkSize = $this->policy->settlementChunkSize;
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
                lastErrorCode: DirectBatchError::submit('rejected_http_'.$status)->value,
            );
        });
    }

    /** @param (\Closure(bool=): void)|null $heartbeat */
    public function handleSettling(DirectBatchRecord $batch, ?\Closure $heartbeat): void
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
        $wires = $this->payloads->restoreWires($items);
        $directBatch = new DirectBatch($wires);
        $inspect = $directBatch->inspect($batch->remoteJobId, $jobJson, $files);

        $unsettled = array_values(array_filter(
            $items,
            static fn (DirectBatchItemRecord $item): bool => in_array($item->financialState, [
                DirectBatchItemFinancialState::Queued,
                DirectBatchItemFinancialState::Claimed,
            ], true),
        ));

        $chunkSize = $this->policy->settlementChunkSize;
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
}
