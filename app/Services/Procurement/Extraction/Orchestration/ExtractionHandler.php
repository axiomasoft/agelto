<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Services\Procurement\Process\Contracts\StageHandler;

final readonly class ExtractionHandler implements StageHandler
{
    public function __construct(private AnalysisStageRouter $router) {}

    public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
    {
        if (! $input instanceof DocumentExtractionInput && ! $input instanceof ExtractionWindowInput) {
            throw new \InvalidArgumentException('Invalid analysis stage input.');
        }
        try {
            return $this->router->pipeline($input)->handler($input->stage())->execute($input, $execution);
        } catch (PublicationBlocked $blocked) {
            return new StageBlocked($blocked->reason);
        }
    }
}
