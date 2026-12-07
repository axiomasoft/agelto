<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Services\Procurement\Prepare\StagePrepareStrategy;

final readonly class UnsupportedFormatStrategy implements StagePrepareStrategy
{
    public function supports(DocumentFormat $format): bool
    {
        return false;
    }

    public function execute(
        PrepareSource $source,
        DocumentFormatEvidence $evidence,
        PrepareReservations $reservations,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
    ): StageOutcome {
        return self::outcomeForEvidence($source->head, $evidence);
    }

    public static function outcomeForEvidence(DocumentHead $head, DocumentFormatEvidence $evidence): StageSucceeded
    {
        return new StageSucceeded(new UnprocessableDocumentResult(
            head: $head,
            reason: $evidence->reason ?? UnprocessableReason::UnsupportedFormat,
            detail: (string) ($evidence->detail ?? 'Неподдерживаемый формат документа.'),
        ));
    }
}
