<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

/**
 * Изменение корневого документа между двумя срезами `H3-min` (05.4, D05).
 */
final readonly class PackageDocumentChange
{
    public function __construct(
        public PackageDocumentChangeKind $kind,
        public int $documentId,
        public ?string $title,
        public ?int $oldVersionId,
        public ?int $newVersionId,
        public ?string $oldContentHash,
        public ?string $newContentHash,
        public ?string $sourceRevisionRef,
        public bool $bytesChanged,
        public bool $hadIntermediateRoundTrip = false,
        public ?string $note = null,
    ) {}
}
