<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Enums\Procurement\Document\DocumentFormat;

interface StagePrepareStrategy
{
    public function supports(DocumentFormat $format): bool;

    public function execute(
        PrepareSource $source,
        DocumentFormatEvidence $evidence,
        PrepareReservations $reservations,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
    ): StageOutcome;
}
