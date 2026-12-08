<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Prepare;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;

/**
 * Reused complete representation referencing an existing immutable blob via content_hash.
 */
final readonly class ReusedPreparedDocument implements ValidatedStageResult
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public DocumentHead $head,
        public ContentHash $sourceContentHash,
        public ContentHash $preparationRecipeHash,
        public int $sourceRepresentationId,
        public RepresentationKind $kind,
        public ProcessUuid $blobId,
        public ProcessUuid $storageDomainId,
        public ContentHash $representationHash,
        public string $rangeKey,
        public string $toolVersion,
        public string $coverageManifestJson,
        public string $storagePath,
        public string $disk,
        public int $sizeBytes,
        public ?int $pageCount,
        public ?int $tokenEstimate,
        public string $mime,
        public array $meta = [],
    ) {
        if ($head->versionId === null || $sourceRepresentationId < 1 || $sizeBytes < 0 || $rangeKey !== 'complete') {
            throw new \InvalidArgumentException('Invalid reused prepared document identity.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Prepare;
    }
}
