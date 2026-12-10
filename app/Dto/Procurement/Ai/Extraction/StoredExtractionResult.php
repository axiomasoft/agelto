<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use InvalidArgumentException;

final readonly class StoredExtractionResult
{
    public const int SchemaVersion = 3;

    public function __construct(
        public ProcessUuid $runId,
        public ContentHash $publicationDigest,
    ) {}

    /** @param array<array-key, mixed> $value */
    public static function fromArray(array $value): self
    {
        $runId = $value['analysis_run_id'] ?? null;
        $digest = $value['publication_digest'] ?? null;

        if (($value['schema_version'] ?? null) !== self::SchemaVersion || ! is_string($runId) || ! is_string($digest)) {
            throw new InvalidArgumentException('Invalid stored extraction result.');
        }

        return new self(new ProcessUuid($runId), new ContentHash($digest));
    }

    /** @return array{schema_version: 3, analysis_run_id: string, publication_digest: string} */
    public function toArray(): array
    {
        return [
            'schema_version' => self::SchemaVersion,
            'analysis_run_id' => $this->runId->value,
            'publication_digest' => $this->publicationDigest->hex,
        ];
    }
}
