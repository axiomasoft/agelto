<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionCompleted;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\RepairDeclined;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\AnalysisDocumentResultRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\AssembledRepairRepository;
use App\Repositories\Procurement\Ai\ChunkRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Services\Procurement\Extraction\Provider\AnalysisAssetRecovery;
use App\Services\Procurement\Extraction\Tracks\HybridPositionRows;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;

/** Invoked exclusively by the guarded WorkFinalizer/checkpoint transaction. */
final readonly class ChunkCommitter implements StageResultRepository
{
    public function __construct(private AnalysisRepository $analyses, private ChunkRepository $chunks,
        private AnalysisRequestRepository $requests, private CoverageValidator $coverage,
        private RequestRepository $ledger, private AnalysisAssetRecovery $assetRecovery, private AnalysisDocumentResultRepository $documents) {}

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        CallerTransaction::require('Extraction chunk/progress publication');
        if ($input instanceof DocumentExtractionInput && ($progress instanceof AttachedDocumentUpload || $progress == new ExtractionProgress)) {
            return;
        }
        if (! $input instanceof ExtractionWindowInput || ! $progress instanceof ExtractionProgress) {
            throw new \InvalidArgumentException('Extraction progress binding mismatch.');
        }
        $window = $this->analyses->windowFor($input);
        if ($progress->recoveredAsset !== null) {
            if ($progress->checkpoint !== null) {
                $this->coverage->assertPartition($window, $progress->checkpoint);
            }
            $this->assetRecovery->storeLocked($input, $window->run, $progress->recoveredAsset);

            return;
        }
        if ($progress->checkpoint === null) {
            if ($progress->chunks !== [] || $progress->physicalCallId !== null) {
                throw new \InvalidArgumentException('Uninitialized progress cannot consume output.');
            }

            return;
        }
        if ($progress->physicalCallId !== null) {
            $receipt = $progress->receipt ?? throw new \LogicException('Operation consumption requires verified receipt evidence.');
            if ($progress->consumedRange === null) {
                throw new \LogicException('Receipt consumption identity/outcome mismatch.');
            }
            $expectedInputHash = $progress->consumedRepairTargetIdentity !== null
                ? $window->subrangeInputHash($progress->consumedRange, TaskPurpose::Repair, $progress->consumedRepairTargetIdentity)->hex
                : $window->subrangeInputHash($progress->consumedRange)->hex;
            if ($receipt->call->authorization->physicalCallId !== $progress->physicalCallId->value
                || $receipt->call->recipeHash !== $input->recipeHash->hex
                || $receipt->call->purpose !== OperationPurpose::Generate
                || $receipt->call->inputHash !== $expectedInputHash
                || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
                throw new \LogicException('Receipt consumption identity/outcome mismatch.');
            }
            $this->ledger->acceptReceiptLocked($receipt);
        }
        if ($progress->local) {
            // Под блокировкой воспроизводим только проекцию принятого маппинга.
            // Это исключает фиксацию произвольных строк без квитанции.
            $output = HybridPositionRows::output($window, $this->requests->hybridEscalation($window->run->id));
            if ($output === null || ! $window->range instanceof PositionRange || $window->run->source?->positions === null || ! isset($progress->chunks[0])) {
                throw new \LogicException('Missing local evidence.');
            }
            $batch = ExtractionSemanticValidator::positions($window->run->source->positions, $window->range, $output->rows);
            [$next,$chunks] = $batch->project($window, new ExtractionCheckpoint([$window->range], []), $output, $progress->chunks[0]->outputRef);
            if ($next != $progress->checkpoint || $chunks != $progress->chunks) {
                throw new \LogicException('Local projection drift.');
            }
        }
        // Одна транзакция фиксирует все отрезки и только затем потребляет связь квитанции.
        foreach ($progress->chunks as $chunk) {
            if ($chunk->window != $window || ($progress->consumedRange !== null && ($chunk->projectedFrom ?? $chunk->range) != $progress->consumedRange)
                || $chunk->outputRef != $progress->chunks[0]->outputRef) {
                throw new \InvalidArgumentException('Chunk belongs to another window.');
            }
            if ($chunk->outputOrdinal !== ($input->repairKey === null ? 0 : 1)
                || ($input->repairKey !== null && $progress->consumedRepairTargetIdentity === null)) {
                throw new \InvalidArgumentException('Repair revision binding mismatch.');
            }
            if (! $progress->local && $progress->physicalCallId === null && (
                $input->repairKey !== null
                || ! in_array($progress->repairReason, RepairDeclined::REASONS, true)
                || ! $this->requests->hasConsumedPrimaryGeneration($window->run->id, $input->recipeHash, $window->subrangeInputHash($chunk->range))
            )) {
                throw new \LogicException('Fallback chunk commit requires an already consumed primary generation.');
            }
            $this->chunks->storeLocked($chunk);
        }
        $this->coverage->assertPartition($window, $progress->checkpoint);
        if ($progress->physicalCallId !== null) {
            $mapping = $this->requests->physicalForInput(
                physical: $progress->physicalCallId->value,
                run: $window->run,
                input: $input,
            );
            if ($mapping === null) {
                throw new \LogicException('Consumed operation belongs to another immutable input.');
            }
            if ($progress->geminiContinuation !== null
                && $progress->geminiContinuation['document_bearing']
                && $progress->blocked === null
                && $progress->chunks !== []) {
                $this->requests->storeInteractionCheckpointLocked(
                    runId: $window->run->id,
                    interactionId: $progress->geminiContinuation['interaction_id'],
                    account: $progress->geminiContinuation['account'],
                    model: $progress->geminiContinuation['model'],
                    predecessorId: $progress->geminiContinuation['predecessor_id'],
                    scope: $progress->geminiContinuation['scope'],
                    documentBearing: true,
                    catalogAccountId: $progress->geminiContinuation['catalog_account_id'] ?? null,
                    usedTokens: $progress->geminiContinuation['used_tokens'] ?? null,
                );
            }
            $this->requests->consumeLocked(work: $mapping->workId, physical: $progress->physicalCallId->value);
        }
        if ($progress->repairAttempts > 0 || $progress->repairReason !== null) {
            $this->requests->recordRunRepairState(
                runId: $window->run->id,
                attempts: max($progress->repairAttempts, $this->requests->documentRepairAttempts($window->run->documentVersionId)),
                reason: $progress->repairReason,
            );
        }
        if ($input->repairKey === null) {
            $this->analyses->storeWindowProgressLocked(window: $window, checkpoint: $progress->checkpoint);
        }
    }

    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Extraction completion');
        if ($result instanceof RepairDeclined && ($input instanceof DocumentExtractionInput || $input instanceof ExtractionWindowInput)
            && $input->repairKey == $result->repairKey) {
            (new AssembledRepairRepository)->assertUnsent($input);
            $run = $this->analyses->getRun($input->analysisRunId);
            $this->requests->recordRunRepairState($run->id, $this->requests->documentRepairAttempts($run->documentVersionId), $result->reason);

            return [new PublicationInput($run->id, $input->recipeHash, $run->generation, $result->repairKey)];
        }
        if ($input instanceof DocumentExtractionInput && $result instanceof DocumentExtractionCompleted) {
            $publication = $this->documents->storeLocked($input, $result);

            return $publication === null ? [] : [$publication];
        }
        if (! $input instanceof ExtractionWindowInput || ! $result instanceof ExtractionCompleted) {
            throw new \InvalidArgumentException('Extraction result binding mismatch.');
        }
        $window = $this->analyses->windowFor($input);
        $this->coverage->assertPartition($window, $result->checkpoint);

        return $this->analyses->completeWindowLocked($window)
            ? [new PublicationInput(
                analysisRunId: $input->analysisRunId,
                recipeHash: $input->recipeHash,
                resultGeneration: $window->run->generation,
                repairKey: $input->repairKey,
            )]
            : [];
    }
}
