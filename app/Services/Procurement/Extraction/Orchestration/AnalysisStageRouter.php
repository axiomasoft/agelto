<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Contracts\SupportsAnalysisPipeline;
use App\Services\Procurement\Process\Contracts\StageResultRepository;

/** Выполнение и запись результата выбирают один тип из неизменяемого скрининга прогона. */
final readonly class AnalysisStageRouter implements StageResultRepository
{
    public function __construct(private AnalysisRepository $runs, private DocumentAnalyzerRegistry $registry) {}

    public function pipeline(WorkInput $input): SupportsAnalysisPipeline
    {
        if (! $input instanceof DocumentExtractionInput && ! $input instanceof ExtractionWindowInput && ! $input instanceof PublicationInput) {
            throw new \InvalidArgumentException('Unsupported analysis stage.');
        }
        $type = $this->runs->screenedType($input->analysisRunId, $input->recipeHash);

        return $this->registry->pipeline($type) ?? throw new PublicationBlocked(BlockedReason::InvalidRecipeConfiguration);
    }

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        $this->pipeline($input)->results($input->stage())->storeProgress($input, $progress);
    }

    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        return $this->pipeline($input)->results($input->stage())->storeResult($input, $result);
    }
}
