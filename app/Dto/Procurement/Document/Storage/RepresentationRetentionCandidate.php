<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Storage;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;

/** До и после чтения хранилища должны совпасть и архивируемая ссылка, и её замена. */
final readonly class RepresentationRetentionCandidate
{
    public function __construct(
        public int $id,
        public int $documentId,
        public int $versionId,
        public string $sourceHash,
        public ProcessUuid $blobId,
        public ProcessUuid $domainId,
        public ProcessUuid $runId,
        public int $replacementId,
        public BlobReference $replacement,
        public int $replacementGeneration,
        public string $storageRevision,
    ) {}
}
