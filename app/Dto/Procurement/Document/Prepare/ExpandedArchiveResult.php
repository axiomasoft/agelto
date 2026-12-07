<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Prepare;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class ExpandedArchiveResult implements ValidatedStageResult
{
    /** @param list<int> $expandedChildDocumentIds */
    public function __construct(
        public DocumentHead $head,
        public array $expandedChildDocumentIds,
        public int $skippedEntries = 0,
    ) {
        if ($head->versionId === null || $skippedEntries < 0) {
            throw new \InvalidArgumentException('Expanded archive result requires a document version and non-negative skip count.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Prepare;
    }
}
