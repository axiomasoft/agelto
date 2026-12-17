<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use InvalidArgumentException;

final readonly class StoredExtractionResult
{
    public const int SchemaVersion = 3;

    /**
     * @param  array<string, mixed>|null  $secondOpinion
     */
    public function __construct(
        public ProcessUuid $runId,
        public ContentHash $publicationDigest,
        public ?bool $needsReview = null,
        public ?string $branchReason = null,
        public ?array $secondOpinion = null,
    ) {}

    /** @param array<array-key, mixed> $value */
    public static function fromArray(array $value): self
    {
        $runId = $value['analysis_run_id'] ?? null;
        $digest = $value['publication_digest'] ?? null;

        if (($value['schema_version'] ?? null) !== self::SchemaVersion || ! is_string($runId) || ! is_string($digest)) {
            throw new InvalidArgumentException('Invalid stored extraction result.');
        }

        $secondOpinion = null;
        if (is_array($value['second_opinion'] ?? null)) {
            $secondOpinion = array_filter($value['second_opinion'], is_string(...), ARRAY_FILTER_USE_KEY);
        }

        return new self(
            runId: new ProcessUuid($runId),
            publicationDigest: new ContentHash($digest),
            needsReview: is_bool($value['needs_review'] ?? null) ? $value['needs_review'] : null,
            branchReason: is_string($value['branch_reason'] ?? null) && trim($value['branch_reason']) !== '' ? trim($value['branch_reason']) : null,
            secondOpinion: $secondOpinion,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $payload = [
            'schema_version' => self::SchemaVersion,
            'analysis_run_id' => $this->runId->value,
            'publication_digest' => $this->publicationDigest->hex,
        ];
        if ($this->needsReview !== null) {
            $payload['needs_review'] = $this->needsReview;
        }
        if ($this->branchReason !== null) {
            $payload['branch_reason'] = $this->branchReason;
        }
        if ($this->secondOpinion !== null) {
            $payload['second_opinion'] = $this->secondOpinion;
        }

        return $payload;
    }
}
