<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Acquisition\Detail;

use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\SnapshotConsistency;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class DetailResult implements ValidatedStageResult
{
    public function __construct(
        public ProcurementSnapshot $snapshot,
        public DetailProgress $progress,
        public SnapshotConsistency $consistency,
        public \DateTimeImmutable $observedAt,
        public ?string $desktopTaskId = null,
    ) {
        if (! $snapshot->complete() || $snapshot->title === '' || $consistency === SnapshotConsistency::Unstable) {
            throw new \InvalidArgumentException('Unpublishable detail snapshot.');
        }
        // An adapter must explicitly mark an unavailable stage as an optional section.
        $missingStage = array_any($snapshot->parts, static fn (SnapshotPart $part): bool => $part->name === 'source_stage'
            && ! $part->required && $part->completeness === Completeness::Partial);
        if ($missingStage !== (trim($snapshot->sourceStage) === '')) {
            throw new \InvalidArgumentException('Unpublishable detail snapshot.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Detail;
    }
}
