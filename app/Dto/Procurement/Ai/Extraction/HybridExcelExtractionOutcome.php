<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Screening\ComplexityGuard;
use ControLlm\Domain\Enums\ComplexityTier;

/**
 * Immutable outcome of Track 2a HybridExcelTrack execution (either canonical estimates
 * or automatic escalation to Track 2b/3 full LLM extraction with explicit reason & telemetry).
 *
 * @phpstan-import-type AttachedResult from AttachedEstimateContract
 */
final readonly class HybridExcelExtractionOutcome
{
    /**
     * @param  list<array<string,mixed>>  $localSheets
     * @param  list<string>  $escalationTriggers
     * @param  AttachedResult|null  $attachedResult
     * @param  array<string, mixed>  $telemetry
     * @param  array<string, array<string, mixed>>  $column10Inspections
     * @param  array<string, string>  $resourceSourceLocations
     */
    public function __construct(
        public bool $escalated,
        public ?string $escalationReason,
        public ?string $targetTrack,
        public ?ComplexityTier $targetComplexityTier,
        public array $escalationTriggers,
        public ?array $attachedResult,
        public array $telemetry,
        public array $column10Inspections,
        public array $resourceSourceLocations = [],
        public array $localSheets = [],
    ) {}

    /**
     * @param  AttachedResult  $attachedResult
     * @param  array<string, mixed>  $telemetry
     * @param  array<string, array<string, mixed>>  $column10Inspections
     * @param  array<string, string>  $resourceSourceLocations
     */
    public static function succeeded(
        array $attachedResult,
        array $telemetry,
        array $column10Inspections = [],
        array $resourceSourceLocations = [],
    ): self {
        return new self(
            escalated: false,
            escalationReason: null,
            targetTrack: null,
            targetComplexityTier: null,
            escalationTriggers: [],
            attachedResult: $attachedResult,
            telemetry: $telemetry,
            column10Inspections: $column10Inspections,
            resourceSourceLocations: $resourceSourceLocations,
        );
    }

    /**
     * @param  list<array<string,mixed>>  $localSheets
     * @param  list<string>  $triggers
     * @param  array<string, mixed>  $telemetry
     * @param  array<string, array<string, mixed>>  $column10Inspections
     */
    public static function escalated(
        array $triggers,
        array $telemetry,
        array $column10Inspections = [],
        string $reason = HybridExcelTrack::ESCALATION_REASON,
        string $targetTrack = ComplexityGuard::TRACK_3_LLM,
        ComplexityTier $targetComplexityTier = ComplexityTier::Medium,
        array $localSheets = [],
    ): self {
        return new self(
            escalated: true,
            localSheets: $localSheets,
            escalationReason: $reason,
            targetTrack: $targetTrack,
            targetComplexityTier: $targetComplexityTier,
            escalationTriggers: array_values(array_unique($triggers)),
            attachedResult: null,
            telemetry: $telemetry,
            column10Inspections: $column10Inspections,
        );
    }
}
