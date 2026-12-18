<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\ScreeningComplexitySignals;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisTrack;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;

/**
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 * @phpstan-import-type AttachedPassport from AttachedEstimateContract
 */
final readonly class NativeScreening
{
    /**
     * @param  array<string,mixed>  $meta
     * @param  AttachedEstimate  $estimate
     */
    public function build(string $tool, array $meta, array $estimate): ScreeningOutputV2
    {
        $passport = $estimate['passport'] ?? null;

        $subtype = $this->resolveScreeningSubtype($tool, $meta, $passport);
        $itemCount = count(array_filter($estimate['rows'], static fn (array $row): bool => $row['row_type'] === RowType::Item->value));
        $bucket = match (true) {
            $itemCount <= 30 => EstimatedPositionsBucket::Small,
            $itemCount <= 250 => EstimatedPositionsBucket::Medium,
            $itemCount <= 1500 => EstimatedPositionsBucket::Large,
            default => EstimatedPositionsBucket::Huge,
        };

        $calcMethod = $passport['calc_method'] ?? null;
        $hasTwoLevel = $calcMethod === CalcMethod::BaseIndex->value || $calcMethod === CalcMethod::ResourceIndex->value;
        $formVariant = is_string($passport['form_variant'] ?? null)
            ? EstimateFormVariant::tryFrom($passport['form_variant'])
            : null;
        $taxRegime = is_string($passport['tax_regime'] ?? null)
            ? TaxRegime::tryFrom($passport['tax_regime'])
            : null;
        $detectedSignals = array_values(array_unique(array_filter([
            'deterministic_native',
            $tool !== '' ? $tool : null,
            is_string($meta['schema_family'] ?? null) && $meta['schema_family'] !== '' ? $meta['schema_family'] : null,
            $calcMethod,
            $formVariant?->value,
            $taxRegime?->value,
        ], static fn (mixed $v): bool => is_string($v) && $v !== '')));

        return new ScreeningOutputV2(
            document_type: AiDocumentType::Estimate,
            confidence: 1.0,
            summary: $this->buildSummary($tool, $estimate, $itemCount),
            estimate_cardinality: EstimateCardinality::Single,
            tags: array_values(array_unique(array_filter([
                'deterministic_native',
                $tool,
                $subtype->value,
                $meta['schema_family'] ?? null,
            ], static fn (mixed $v): bool => is_string($v) && $v !== ''))),
            complexity_tier: ScreeningComplexityTier::Low,
            complexity_signals: new ScreeningComplexitySignals(
                has_two_level_pricing: $hasTwoLevel,
                has_multi_row_headers: false,
                has_multiple_estimates: false,
                ocr_degraded: false,
                requires_raw_pdf_vision: false,
                estimated_positions_bucket: $bucket,
            ),
            is_estimate_candidate: true,
            detected_signals: $detectedSignals,
            estimate_subtype: $subtype,
            estimate_form_variant: $formVariant,
            tax_regime: $taxRegime,
            recommended_track: AnalysisTrack::Track1Native,
            classification_note: 'Track 1 deterministic_native ($0 LLM cost)',
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  AttachedPassport|null  $passport
     */
    private function resolveScreeningSubtype(string $tool, array $meta, ?array $passport): EstimateSubtype
    {
        if ($tool === 'gge-xml-parser') {
            $family = $meta['schema_family'] ?? null;

            return match ($family) {
                'gge_rim' => EstimateSubtype::LsrRim,
                'gge_bim' => EstimateSubtype::LsrBim,
                'gge_vor' => EstimateSubtype::Vor,
                'gge_market_analysis' => EstimateSubtype::MarketAnalysis,
                'gge_object_estimate', 'gge_summary_estimate', 'gge_costs_summary' => EstimateSubtype::OsSsrss,
                default => EstimateSubtype::Other,
            };
        }

        if ($tool === 'arps-110-parser') {
            return ($passport['estimate_type'] ?? null) === EstimateType::Act->value
                ? EstimateSubtype::Ks2
                : EstimateSubtype::LsrBim;
        }

        return match ($passport['calc_method'] ?? null) {
            CalcMethod::Resource->value => EstimateSubtype::LsrResource,
            CalcMethod::ResourceIndex->value => EstimateSubtype::LsrRim,
            default => EstimateSubtype::LsrBim,
        };
    }

    /**
     * @param  AttachedEstimate  $estimate
     */
    private function buildSummary(string $tool, array $estimate, int $itemCount): string
    {
        $num = $estimate['estimate_number'] ?? null;
        $total = $estimate['total_amount'] ?? null;
        $parts = [
            "Нативная смета ({$tool})",
            $num !== null && $num !== '' ? "№ {$num}" : null,
            "позиций: {$itemCount}",
            $total !== null ? "итого: {$total} RUB" : null,
        ];

        return implode(', ', array_filter($parts, static fn (?string $p): bool => $p !== null));
    }
}
