<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Storage;

final readonly class BlobRetentionCandidate
{
    public function __construct(
        public BlobReference $blob,
        public int $generation,
        public int $procurementId,
        public int $documentId,
        public int $versionId,
        public ?string $runId,
        public ?BlobReference $representation,
        public string $snapshotHash,
        public int $sourceDocumentId,
        public int $sourceVersionId,
        public ?BlobReference $archive,
        public ?string $archiveFormat,
        public ?string $archiveMemberPath,
        public bool $candidateDue,
    ) {}
}
