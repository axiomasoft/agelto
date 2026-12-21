<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Pipeline;

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;

/**
 * Фиксация прогресса v6 (`DocumentExtractionProgress`) и выдача `PublicationInput`
 * для не-оконной ветки ТЗ под защитой `WorkFinalizer`.
 *
 * Не содержит прямого SQL: делегирует все записи в `AnalysisRepository`,
 * `AnalysisRequestRepository` и `RequestRepository`.
 */
final readonly class TechSpecExtractionResultRepository implements StageResultRepository
{
    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisRequestRepository $requests,
        private RequestRepository $ledger,
    ) {}

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        CallerTransaction::require('Tech spec extraction progress');
        if ($input instanceof DocumentExtractionInput && $progress instanceof ExtractionProgress && $progress == new ExtractionProgress) {
            return;
        }
        if (! $input instanceof DocumentExtractionInput || ! $progress instanceof DocumentExtractionProgress) {
            throw new \InvalidArgumentException('Tech spec extraction progress binding mismatch.');
        }

        $run = $this->analyses->getRun($input->analysisRunId);
        if ($run->recipe->hash != $input->recipeHash) {
            throw new \InvalidArgumentException('Tech spec extraction recipe drift.');
        }

        if ($progress->physicalCallId === null) {
            return;
        }

        $receipt = $progress->receipt ?? throw new \LogicException('Tech spec extraction requires verified receipt evidence.');
        $physical = $progress->physicalCallId->value;
        $link = $this->requests->physicalForInput(physical: $physical, run: $run, input: $input);
        if ($link === null) {
            throw new \LogicException('Tech spec extraction receipt/input identity mismatch.');
        }

        $expectedLlm = $this->requests->effectiveContext($run, $link->workId, TaskPurpose::ExtractTechSpecProposal);
        $expectedInputHash = TechSpecExtractionHandler::inputHash($run)->hex;

        if ($receipt->call->authorization->physicalCallId !== $physical
            || $receipt->call->recipeHash !== $run->recipe->hash->hex
            || $receipt->call->context != $expectedLlm
            || $receipt->call->inputHash !== $expectedInputHash
            || $receipt->call->purpose !== OperationPurpose::Generate
            || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
            throw new \LogicException('Tech spec extraction receipt/input identity mismatch.');
        }

        $this->ledger->acceptReceiptLocked($receipt);
        $this->requests->consumeLocked(work: $link->workId, physical: $physical);
    }

    /**
     * @return list<WorkInput>
     */
    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Tech spec extraction completion');
        if (! $input instanceof DocumentExtractionInput || ! $result instanceof DocumentExtractionEnvelope) {
            throw new \InvalidArgumentException('Tech spec extraction result binding mismatch.');
        }

        $run = $this->analyses->getRun($input->analysisRunId);
        if ($run->recipe->hash != $input->recipeHash) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        return [
            new PublicationInput(
                analysisRunId: $run->id,
                recipeHash: $run->recipe->hash,
                resultGeneration: $run->generation,
            ),
        ];
    }
}
