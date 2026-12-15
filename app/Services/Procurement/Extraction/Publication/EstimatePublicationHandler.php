<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Publication;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Services\Procurement\Process\Contracts\StageHandler;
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
            $result = $this->publisher->result($input);

            return new StageSucceeded(app(AssembledRepairPlanner::class)->review($input, $result, $this->publisher));
        } catch (PublicationBlocked $blocked) {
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
