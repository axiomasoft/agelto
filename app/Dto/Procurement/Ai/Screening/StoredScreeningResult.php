<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use App\Enums\Procurement\Ai\EstimateCardinality;
use InvalidArgumentException;

final readonly class StoredScreeningResult
{
    public const int SchemaVersion = 2;

    /**
     * @param  list<string>  $tags
     * @param  array<string, mixed>|null  $secondOpinion
     */
    public function __construct(
        public float $confidence,
        public string $summary,
        public EstimateCardinality $estimateCardinality,
        public array $tags,
        public ?string $classificationNote,
        public ?int $pageCountEstimate,
        public ScreeningDecision $decision,
        public ?bool $needsReview = null,
        public ?string $branchReason = null,
        public ?array $secondOpinion = null,
        public ?bool $isEstimateCandidate = null,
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
            needsReview: is_bool($value['needs_review'] ?? null) ? $value['needs_review'] : null,
            branchReason: is_string($value['branch_reason'] ?? null) && trim($value['branch_reason']) !== '' ? trim($value['branch_reason']) : null,
            secondOpinion: is_array($value['second_opinion'] ?? null) ? self::stringKeyed($value['second_opinion']) : null,
            isEstimateCandidate: is_bool($screening['is_estimate_candidate'] ?? null) ? $screening['is_estimate_candidate'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $screening = [
            'confidence' => $this->confidence,
            'summary' => $this->summary,
            'estimate_cardinality' => $this->estimateCardinality->value,
            'tags' => $this->tags,
            'classification_note' => $this->classificationNote,
            'page_count_estimate' => $this->pageCountEstimate,
        ];
        if ($this->isEstimateCandidate !== null) {
            $screening['is_estimate_candidate'] = $this->isEstimateCandidate;
        }

        $payload = [
            'schema_version' => self::SchemaVersion,
            'screening' => $screening,
            'decision' => $this->decision->toArray(),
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

    /**
     * @param  array<string, mixed>|null  $secondOpinion
     */
    private static function fromParts(
        mixed $confidence,
        mixed $summary,
        mixed $estimateCardinality,
        mixed $tags,
        mixed $classificationNote,
        mixed $pageCountEstimate,
        ScreeningDecision $decision,
        ?bool $needsReview = null,
        ?string $branchReason = null,
        ?array $secondOpinion = null,
        ?bool $isEstimateCandidate = null,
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
            needsReview: $needsReview,
            branchReason: $branchReason,
            secondOpinion: $secondOpinion,
            isEstimateCandidate: $isEstimateCandidate,
        );
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            if (is_string($k)) {
                $out[$k] = $v;
            }
        }

        return $out;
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
