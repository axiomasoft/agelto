<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\ContractDraft\Pipeline;

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use InvalidArgumentException;

/**
 * Фиксация прогресса и выдача `PublicationInput` для не-оконной ветки проекта договора (`contract_draft`).
 * Не содержит прямого SQL: делегирует чтение в `AnalysisRepository`.
 */
final readonly class ContractDraftExtractionResultRepository implements StageResultRepository
{
    public function __construct(
        private AnalysisRepository $analyses,
    ) {}

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        CallerTransaction::require('Contract draft extraction progress');
        if ($input instanceof DocumentExtractionInput && $progress instanceof ExtractionProgress && $progress == new ExtractionProgress) {
            return;
        }
        if (! $input instanceof DocumentExtractionInput || ! $progress instanceof DocumentExtractionProgress) {
            throw new InvalidArgumentException('Contract draft extraction progress binding mismatch.');
        }

        $run = $this->analyses->getRun($input->analysisRunId);
        if ($run->recipe->hash != $input->recipeHash) {
            throw new InvalidArgumentException('Contract draft extraction recipe drift.');
        }
    }

    /**
     * @return list<WorkInput>
     */
    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Contract draft extraction completion');
        if (! $input instanceof DocumentExtractionInput || ! $result instanceof DocumentExtractionEnvelope) {
            throw new InvalidArgumentException('Contract draft extraction result binding mismatch.');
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
