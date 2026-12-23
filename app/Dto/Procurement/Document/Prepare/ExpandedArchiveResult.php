<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Prepare;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class ExpandedArchiveResult implements ValidatedStageResult
{
    /**
     * @param  list<int>  $expandedChildDocumentIds
     * @param  list<array{path_sha256:string, bytes:int,reason?:string}>  $exclusions
     * @param  list<ArchiveEntry>  $entries
     */
    public function __construct(
        public DocumentHead $head,
        public array $expandedChildDocumentIds,
        public int $skippedEntries = 0,
        public array $exclusions = [],
        public ?int $expectedFiles = null,
        public array $entries = [],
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
