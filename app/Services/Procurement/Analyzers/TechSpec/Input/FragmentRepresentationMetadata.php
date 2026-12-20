<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

use InvalidArgumentException;

/**
 * Снимок метаданных подготовленного представления, прочитанный через `FragmentMetadataReader`.
 */
final readonly class FragmentRepresentationMetadata
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public int $documentVersionId,
        public int $representationId,
        public string $kind,
        public string $contentHash,
        public ?string $disk = null,
        public ?string $storagePath = null,
        public ?int $sizeBytes = null,
        public ?int $pageCount = null,
        public ?int $coverageSchemaVersion = null,
        public ?string $coverageManifestJson = null,
        public array $meta = [],
    ) {
        if ($this->documentVersionId <= 0) {
            throw new InvalidArgumentException('Document version ID must be a positive integer.');
        }

        if ($this->representationId <= 0) {
            throw new InvalidArgumentException('Representation ID must be a positive integer.');
        }

        if (trim($this->contentHash) === '') {
            throw new InvalidArgumentException('Representation content_hash must not be empty.');
        }
    }
}
