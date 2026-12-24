<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Publication;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use App\Support\Process\FailureClassifier;

final readonly class EstimatePublicationHandler implements StageHandler
{
    public function __construct(private EstimatePublisher $publisher) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof PublicationInput) {
            throw new \InvalidArgumentException('Publication input required.');
        }
        $execution->tick();
        try {
            [$result, $documents] = $this->publisher->preview($input);

            return new StageSucceeded(app(AssembledRepairPlanner::class)->review($input, $result, $documents));
        } catch (PublicationBlocked $blocked) {
            if ($blocked->reason === BlockedReason::ExtractionIncomplete) {
                // Журнал живёт вне транзакции публикации. Исходные чанки и квитанции
                // остаются в анализе, а диагностика сохраняется даже при отказе записи.
                $lease = $execution->lease();
                (new AnalysisAttemptJournal)->recordSafely(
                    analysisRunId: $input->analysisRunId->value, workId: $lease->workId->value->value,
                    attemptId: $lease->attemptId->value, outcome: AnalysisAttemptOutcome::Blocked->value, stage: $lease->stage->value,
                    errorCode: $blocked->reason->value, errorSummary: $blocked->getPrevious()?->getMessage() ?? $blocked->getMessage(),
                    event: AnalysisAttemptEvent::ValidationBlocked->value,
                );
            }
            $classified = EstimatePipelineFailure::fromProcessReason($blocked->reason->value)
                ?? match ($blocked->reason) {
                    BlockedReason::InvalidRecipeConfiguration => EstimatePipelineFailure::InvalidRecipeConfiguration,
                    BlockedReason::DocumentQuality => EstimatePipelineFailure::DocumentQuality,
                    default => null,
                };
            if ($classified !== null) {
                FailureClassifier::record($classified);
            }

            return new StageBlocked($blocked->reason);
        }
    }
}
