<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Contracts\SupportsAnalysisPipeline;
use App\Services\Procurement\Process\Contracts\StagePublicationPreparation;
use App\Services\Procurement\Process\Contracts\StageResultRepository;

/** Выполнение и запись результата выбирают один тип из неизменяемого скрининга прогона. */
final readonly class AnalysisStageRouter implements StagePublicationPreparation, StageResultRepository
{
    public function __construct(private AnalysisRepository $runs, private DocumentAnalyzerRegistry $registry) {}

    public function pipeline(WorkInput $input): SupportsAnalysisPipeline
    {
        if (! $input instanceof DocumentExtractionInput && ! $input instanceof ExtractionWindowInput && ! $input instanceof PublicationInput) {
            throw new \InvalidArgumentException('Unsupported analysis stage.');
        }
        $type = $this->runs->screenedType($input->analysisRunId, $input->recipeHash,
            $input instanceof PublicationInput ? $input->resultGeneration : null);
        $pipeline = $this->registry->registeredPipeline($type);
        if ($pipeline === null || ($input instanceof ExtractionWindowInput && ! $pipeline->usesWindowPlan())) {
            throw new PublicationBlocked(BlockedReason::InvalidRecipeConfiguration);
        }
        try {
            $this->runs->getRun($input->analysisRunId);
        } catch (\InvalidArgumentException $error) {
            throw new PublicationBlocked(BlockedReason::InvalidRecipeConfiguration, previous: $error);
        }

        return $pipeline;
    }

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        try {
            return $this->pipeline($input)->handler($input->stage())->execute($input, $execution);
        } catch (PublicationBlocked $blocked) {
            return new StageBlocked($blocked->reason);
        }
    }

    public function preparePublication(ValidatedStageResult $result): void
    {
        if (! $result instanceof PublicationCompleted) {
            return;
        }
        $results = $this->pipeline(new PublicationInput($result->runId, $result->recipeHash, $result->generation))->results($result->stage());
        if ($results instanceof StagePublicationPreparation) {
            $results->preparePublication($result);
        }
    }

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        if ($progress->stage() !== $input->stage()) {
            throw new \InvalidArgumentException('Analysis checkpoint stage mismatch.');
        }
        $this->pipeline($input)->results($input->stage())->storeProgress($input, $progress);
    }

    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        if ($result->stage() !== $input->stage()) {
            throw new \InvalidArgumentException('Analysis result stage mismatch.');
        }

        return $this->pipeline($input)->results($input->stage())->storeResult($input, $result);
    }
}
