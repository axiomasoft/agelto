<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval\Gate;

use App\Services\Procurement\Analyzers\Estimate\Core\DecimalNormalizer;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalMetrics;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;

final readonly class ExtractionScore
{
    public function __construct(
        private EvalMetrics $evalMetrics,
        private EvalMetricValues $numbers,
    ) {}

    /**
     * Подсчёт метрик одного примера extraction строго в BCMath (включая exact-kopek, tax_regime,
     * passport/regulatory_base и resources).
     *
     * @param  list<array<string, mixed>>  $goldEstimates
     * @param  list<array<string, mixed>>  $predictedEstimates
     * @return array{
     *     precision: ?string,
     *     recall: ?string,
     *     f1: ?string,
     *     row_coverage: string,
     *     per_field: array<string, array{precision: ?float, recall: ?float, f1: ?float}>,
     *     passport: array<string, array{precision: ?float, recall: ?float, f1: ?float}>,
     *     resources: array<string, array{precision: ?float, recall: ?float, f1: ?float}>,
     *     totals: array<string, array{precision: ?float, recall: ?float, f1: ?float}>,
     *     passport_f1: ?string,
     *     regulatory_base_f1: ?string,
     *     resources_f1: ?string,
     *     exact_kopek_total_matched: int,
     *     exact_kopek_total_support: int,
     *     exact_kopek_total_accuracy: ?string,
     *     tax_regime_matched: int,
     *     tax_regime_support: int,
     *     tax_regime_match: ?string,
     * }
     */
    public function scoreExtractionExample(array $goldEstimates, array $predictedEstimates): array
    {
        $eval = $this->evalMetrics->compare($goldEstimates, $predictedEstimates);
        $matches = $this->evalMetrics->matchEstimates($goldEstimates, $predictedEstimates);

        $kopekMatched = 0;
        $kopekSupport = 0;
        $taxMatched = 0;
        $taxSupport = 0;

        foreach ($matches as $slot) {
            $goldEst = $slot['gold_index'] !== null ? ($goldEstimates[$slot['gold_index']] ?? null) : null;
            $predEst = $slot['predicted_index'] !== null ? ($predictedEstimates[$slot['predicted_index']] ?? null) : null;

            $goldTotal = $goldEst !== null ? $this->extractGrandTotalKopeks($goldEst) : null;
            if ($goldTotal !== null) {
                $kopekSupport++;
                $predTotal = $predEst !== null ? $this->extractGrandTotalKopeks($predEst) : null;
                if ($predTotal !== null && bccomp($goldTotal, $predTotal, 2) === 0) {
                    $kopekMatched++;
                }
            }

            $goldTax = $goldEst !== null ? $this->extractTaxRegime($goldEst) : null;
            if ($goldTax !== null) {
                $taxSupport++;
                $predTax = $predEst !== null ? $this->extractTaxRegime($predEst) : null;
                if ($predTax !== null && $goldTax === $predTax) {
                    $taxMatched++;
                }
            }
        }

        return [
            'precision' => $eval['overall']['precision'] === null ? null : $this->formatMetricDecimal((string) $eval['overall']['precision']),
            'recall' => $eval['overall']['recall'] === null ? null : $this->formatMetricDecimal((string) $eval['overall']['recall']),
            'f1' => $eval['overall']['f1'] === null ? null : $this->formatMetricDecimal((string) $eval['overall']['f1']),
            'row_coverage' => $this->formatMetricDecimal((string) $eval['row_coverage']),
            'per_field' => $eval['per_field'],
            'passport' => $eval['passport'],
            'resources' => $eval['resources'],
            'totals' => $eval['totals'],
            'passport_f1' => $this->averageNonNullF1($eval['passport']),
            'regulatory_base_f1' => $this->formatNullableMetric($eval['passport']['regulatory_base']['f1'] ?? null),
            'resources_f1' => $this->averageNonNullF1($eval['resources']),
            'exact_kopek_total_matched' => $kopekMatched,
            'exact_kopek_total_support' => $kopekSupport,
            'exact_kopek_total_accuracy' => $kopekSupport === 0
                ? null
                : bcround(bcdiv((string) $kopekMatched, (string) $kopekSupport, 8), EvalMetricValues::METRIC_SCALE, \RoundingMode::HalfAwayFromZero),
            'tax_regime_matched' => $taxMatched,
            'tax_regime_support' => $taxSupport,
            'tax_regime_match' => $taxSupport === 0
                ? null
                : bcround(bcdiv((string) $taxMatched, (string) $taxSupport, 8), EvalMetricValues::METRIC_SCALE, \RoundingMode::HalfAwayFromZero),
        ];
    }

    /**
     * @param  array<string, array{precision: ?float, recall: ?float, f1: ?float}>  $fields
     * @return ?numeric-string
     */
    private function averageNonNullF1(array $fields): ?string
    {
        $sum = '0';
        $count = 0;
        foreach ($fields as $entry) {
            $f1 = $this->numbers->nullableNumericString($entry['f1'] ?? null);
            if ($f1 !== null) {
                $sum = bcadd($sum, $f1, 8);
                $count++;
            }
        }

        return $count === 0 ? null : $this->numbers->bcRoundScale(bcdiv($sum, (string) $count, 8));
    }

    /**
     * @return ?numeric-string
     */
    private function formatNullableMetric(mixed $value): ?string
    {
        $num = $this->numbers->nullableNumericString($value);

        return $num === null ? null : $this->numbers->bcRoundScale($num);
    }

    /**
     * @param  array<string, mixed>  $estimate
     * @return numeric-string|null
     */
    private function extractGrandTotalKopeks(array $estimate): ?string
    {
        $totals = is_array($estimate['totals'] ?? null) ? $estimate['totals'] : [];
        $rawTotal = $estimate['total_amount'] ?? null;
        $explicit = is_string($rawTotal) || is_int($rawTotal) || is_float($rawTotal)
            ? (string) $rawTotal
            : null;

        return (new EstimateArithmeticVerifier)->resolveAuthoritativeGrandTotalFromRaw($totals, $explicit);
    }

    /**
     * @param  array<string, mixed>  $estimate
     */
    private function extractTaxRegime(array $estimate): ?string
    {
        $raw = is_array($estimate['passport'] ?? null)
            ? ($estimate['passport']['tax_regime'] ?? $estimate['tax_regime'] ?? null)
            : ($estimate['tax_regime'] ?? null);

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = mb_strtolower(trim($raw));

        return $trimmed !== '' ? $trimmed : null;
    }

    private function formatMetricDecimal(string $value): string
    {
        $norm = DecimalNormalizer::normalize($value) ?? '0';

        return bcround($norm, EvalMetricValues::METRIC_SCALE, \RoundingMode::HalfAwayFromZero);
    }
}
