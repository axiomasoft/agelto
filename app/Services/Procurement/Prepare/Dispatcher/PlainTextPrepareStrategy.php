<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Dispatcher;

use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Services\Procurement\Prepare\StagePrepareStrategy;
use App\Services\Procurement\Prepare\Tools\PlainTextReader;

final readonly class PlainTextPrepareStrategy implements StagePrepareStrategy
{
    public function __construct(private PreparedArtifactPublisher $publisher) {}

    public function supports(DocumentFormat $format): bool
    {
        return $format === DocumentFormat::Text;
    }

    public function execute(
        PrepareSource $source,
        DocumentFormatEvidence $evidence,
        PrepareReservations $reservations,
        string $workspaceDir,
        ExecutionContext $execution,
        float $deadline,
    ): StageOutcome {
        $input = PlainTextReader::read($workspaceDir.'/source.'.$evidence->extension, $this->publisher->artifactMaxBytes());
        if ($input === null) {
            return new StageBlocked(BlockedReason::DocumentQuality);
        }

        return $this->publisher->publishString(
            $source, $reservations, $execution, $deadline, $input['text'], RepresentationKind::Text, 'text/plain',
            CoverageUnit::Section, 1, meta: $input['meta'],
        );
    }
}
