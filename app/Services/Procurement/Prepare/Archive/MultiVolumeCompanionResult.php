<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Archive;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Process\Core\StageCode;

/**
 * Terminal prepare result for companion volumes (part2..partN, .r00..rNN, .z01..zNN).
 * Companion documents are marked deduplicated_sibling with reason `archive_companion`
 * referencing the primary archive document, and protected from premature GC.
 */
final readonly class MultiVolumeCompanionResult implements ValidatedStageResult
{
    public const string REASON = 'archive_companion';

    public function __construct(
        public DocumentHead $head,
        public int $parentDocumentId,
        public ?int $parentVersionId,
        public string $groupKey,
    ) {
        if ($head->versionId === null) {
            throw new \InvalidArgumentException('Multi-volume companion result requires a document version.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Prepare;
    }
}
