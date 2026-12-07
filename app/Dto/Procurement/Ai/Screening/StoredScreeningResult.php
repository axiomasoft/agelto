<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use App\Enums\Procurement\Ai\EstimateCardinality;
use InvalidArgumentException;

final readonly class StoredScreeningResult
{
    private const int SchemaVersion = 2;

    public function __construct(
        public float $confidence,
        public string $summary,
        public EstimateCardinality $estimateCardinality,
        /** @var list<string> */
        public array $tags,
        public ?string $classificationNote,
        public ?int $pageCountEstimate,
        public ScreeningDecision $decision,
    ) {}

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromArray(array $value): self
    {
        if (($value['schema_version'] ?? null) !== self::SchemaVersion) {
            throw new InvalidArgumentException('Stored screening result must have schema_version=2.');
        }

        $screening = $value['screening'] ?? null;
        $decision = $value['decision'] ?? null;

        if (! is_array($screening) || ! is_array($decision)) {
            throw new InvalidArgumentException('Stored screening result must contain screening and decision objects.');
        }

        /** @var array<string, mixed> $screening */
        /** @var array<string, mixed> $decision */

        return self::fromParts(
            confidence: $screening['confidence'] ?? null,
            summary: $screening['summary'] ?? null,
            estimateCardinality: $screening['estimate_cardinality'] ?? null,
            tags: $screening['tags'] ?? null,
            classificationNote: $screening['classification_note'] ?? null,
            pageCountEstimate: $screening['page_count_estimate'] ?? null,
            decision: ScreeningDecision::fromArray($decision),
        );
    }

    /**
     * @return array{schema_version: 2, screening: array{confidence: float, summary: string, estimate_cardinality: string, tags: list<string>, classification_note: ?string, page_count_estimate: ?int}, decision: array{disposition: string, reason: string, extraction_dispatched: bool}}
     */
    public function toArray(): array
    {
        return [
            'schema_version' => self::SchemaVersion,
            'screening' => [
                'confidence' => $this->confidence,
                'summary' => $this->summary,
                'estimate_cardinality' => $this->estimateCardinality->value,
                'tags' => $this->tags,
                'classification_note' => $this->classificationNote,
                'page_count_estimate' => $this->pageCountEstimate,
            ],
            'decision' => $this->decision->toArray(),
        ];
    }

    private static function fromParts(
        mixed $confidence,
        mixed $summary,
        mixed $estimateCardinality,
        mixed $tags,
        mixed $classificationNote,
        mixed $pageCountEstimate,
        ScreeningDecision $decision,
    ): self {
        if (! is_int($confidence) && ! is_float($confidence)) {
            throw new InvalidArgumentException('Stored screening confidence must be numeric.');
        }

        $typedConfidence = (float) $confidence;

        if (! is_finite($typedConfidence) || $typedConfidence < 0 || $typedConfidence > 1) {
            throw new InvalidArgumentException('Stored screening confidence must be finite and in [0, 1].');
        }

        if (! is_string($summary)) {
            throw new InvalidArgumentException('Stored screening summary is required.');
        }

        $typedCardinality = $estimateCardinality instanceof EstimateCardinality
            ? $estimateCardinality
            : (is_string($estimateCardinality) ? EstimateCardinality::tryFrom($estimateCardinality) : null);

        if ($typedCardinality === null) {
            throw new InvalidArgumentException('Stored screening estimate cardinality is invalid.');
        }

        $typedSummary = ScreeningValueNormalizer::requiredText($summary, maximumLength: 1000, field: 'summary');
        $typedTags = ScreeningValueNormalizer::tags($tags);
        $typedNote = ScreeningValueNormalizer::optionalText($classificationNote, maximumLength: 500, field: 'classification note');
        $typedPageCount = self::normalizePageCount($pageCountEstimate);

        return new self(
            confidence: $typedConfidence,
            summary: $typedSummary,
            estimateCardinality: $typedCardinality,
            tags: $typedTags,
            classificationNote: $typedNote,
            pageCountEstimate: $typedPageCount,
            decision: $decision,
        );
    }

    private static function normalizePageCount(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException('Stored screening page_count_estimate must be a non-negative integer or null.');
        }

        return $value;
    }
}
