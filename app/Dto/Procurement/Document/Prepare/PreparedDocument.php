<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Prepare;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class PreparedDocument implements ValidatedStageResult
{
    /**
     * @param  array<string, mixed>  $meta
     * @param  list<int>  $expandedChildDocumentIds
     */
    public function __construct(
        public DocumentHead $head,
        public PrepareOcrCheckpoint $manifest,
        public VerifiedArtifact $text,
        public RepresentationKind $kind = RepresentationKind::Text,
        public string $mime = 'text/plain',
        public array $meta = [],
        public CoverageUnit $coverageUnit = CoverageUnit::Page,
        public array $expandedChildDocumentIds = [],
        public ?int $coverageTotal = null,
        public ?int $pageCount = null,
        public ?int $tokenEstimate = null,
        public ?string $toolVersion = null,
    ) {
        if (! $manifest->coverage()->complete() || $head->versionId === null) {
            throw new \InvalidArgumentException('Required coverage is incomplete.');
        }
        if ($coverageTotal !== null && $coverageTotal < 1) {
            throw new \InvalidArgumentException('Coverage total must be positive.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Prepare;
    }
}
