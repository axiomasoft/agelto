<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval\Gate;

use App\Models\Procurement\Ai\EvalResult;
use Illuminate\Support\Collection;

final readonly class EvalResultAggregation
{
    public function __construct(
        private EvalMetricValues $numbers,
    ) {}

    /**
     * @param  Collection<int, EvalResult>  $results
     * @param  list<string>  $holdoutCodes
     * @param  array<string, mixed>  $runMetrics
     * @return array{
     *     overall: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     tune: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     holdout: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     avg_latency_ms: float,
     * }
     */
    public function aggregateResults(Collection $results, array $holdoutCodes, array $runMetrics): array
    {
        $all = [];
        $tune = [];
        $holdout = [];

        foreach ($results as $result) {
            $all[] = $result;
            $code = $result->datasetExample?->fixture?->code;
            if ($code !== null && in_array($code, $holdoutCodes, true)) {
                $holdout[] = $result;
            } else {
                $tune[] = $result;
            }
        }

        $costMicros = $runMetrics['cost_micros'] ?? null;
        $promptTokens = $runMetrics['prompt_tokens'] ?? null;
        $completionTokens = $runMetrics['completion_tokens'] ?? null;
        $avgLatency = $runMetrics['avg_latency_ms'] ?? null;

        return [
            'overall' => $this->aggregateBucket($all),
            'tune' => $this->aggregateBucket($tune),
            'holdout' => $this->aggregateBucket($holdout),
            'cost_micros' => is_int($costMicros) || is_numeric($costMicros)
                ? (int) $costMicros
                : $this->sumDetailInt($results, 'cost_micros'),
            'prompt_tokens' => is_int($promptTokens) || is_numeric($promptTokens)
                ? (int) $promptTokens
                : $this->sumDetailInt($results, 'prompt_tokens'),
            'completion_tokens' => is_int($completionTokens) || is_numeric($completionTokens)
                ? (int) $completionTokens
                : $this->sumDetailInt($results, 'completion_tokens'),
            'avg_latency_ms' => is_float($avgLatency) || is_int($avgLatency)
                ? (float) $avgLatency
                : $this->averageLatency($results),
        ];
    }

    /**
     * @param  list<EvalResult>  $bucket
     * @return array{
     *     examples: int,
     *     succeeded_examples: int,
     *     failed_examples: int,
     *     unsupported_examples: int,
     *     supported_examples: int,
     *     f1: ?numeric-string,
     *     precision: ?numeric-string,
     *     recall: ?numeric-string,
     *     row_coverage: ?numeric-string,
     *     exact_kopek_total_accuracy: ?numeric-string,
     *     tax_regime_match: ?numeric-string,
     *     resources_f1: ?numeric-string,
     *     passport_f1: ?numeric-string,
     *     regulatory_base_f1: ?numeric-string,
     * }
     */
    private function aggregateBucket(array $bucket): array
    {
        if ($bucket === []) {
            return [
                'examples' => 0,
                'succeeded_examples' => 0,
                'failed_examples' => 0,
                'unsupported_examples' => 0,
                'supported_examples' => 0,
                'f1' => null,
                'precision' => null,
                'recall' => null,
                'row_coverage' => null,
                'exact_kopek_total_accuracy' => null,
                'tax_regime_match' => null,
                'resources_f1' => null,
                'passport_f1' => null,
                'regulatory_base_f1' => null,
            ];
        }

        $succeededCount = 0;
        $failedCount = 0;
        $unsupportedCount = 0;
        $supportedCount = 0;
        $f1Sum = '0';
        $f1Count = 0;
        $precSum = '0';
        $precCount = 0;
        $recSum = '0';
        $recCount = 0;
        $covSum = '0';
        $covCount = 0;
        $resSum = '0';
        $resCount = 0;
        $passSum = '0';
        $passCount = 0;
        $regSum = '0';
        $regCount = 0;
        $kopekMatched = 0;
        $kopekSupport = 0;
        $taxMatched = 0;
        $taxSupport = 0;

        foreach ($bucket as $result) {
            $details = $result->details?->all() ?? [];
            $outcome = $this->resolveEvaluationOutcome($result);

            if ($outcome === 'failed') {
                $failedCount++;
                $f1Sum = bcadd($f1Sum, '0', 8);
                $f1Count++;

                continue;
            }

            $succeededCount++;

            if ($outcome === 'unsupported') {
                $unsupportedCount++;
            } else {
                $primaryVal = $this->resolvePrimaryMetricValue($result, $outcome);
                if ($primaryVal !== null) {
                    $supportedCount++;
                    $f1Sum = bcadd($f1Sum, $primaryVal, 8);
                    $f1Count++;
                } else {
                    $unsupportedCount++;
                }
            }

            $prec = $this->numbers->nullableNumericString($details['precision'] ?? null);
            if ($prec !== null) {
                $precSum = bcadd($precSum, $prec, 8);
                $precCount++;
            }

            $rec = $this->numbers->nullableNumericString($details['recall'] ?? null);
            if ($rec !== null) {
                $recSum = bcadd($recSum, $rec, 8);
                $recCount++;
            }

            $cov = $this->numbers->nullableNumericString($details['row_coverage'] ?? null);
            if ($cov !== null) {
                $covSum = bcadd($covSum, $cov, 8);
                $covCount++;
            }

            $resF1 = $this->numbers->nullableNumericString($details['resources_f1'] ?? null);
            if ($resF1 !== null) {
                $resSum = bcadd($resSum, $resF1, 8);
                $resCount++;
            }

            $passF1 = $this->numbers->nullableNumericString($details['passport_f1'] ?? null);
            if ($passF1 !== null) {
                $passSum = bcadd($passSum, $passF1, 8);
                $passCount++;
            }

            $regF1 = $this->numbers->nullableNumericString($details['regulatory_base_f1'] ?? null);
            if ($regF1 !== null) {
                $regSum = bcadd($regSum, $regF1, 8);
                $regCount++;
            }

            $kopekSupport += $this->numbers->intFromMixed($details['exact_kopek_total_support'] ?? 0);
            $kopekMatched += $this->numbers->intFromMixed($details['exact_kopek_total_matched'] ?? 0);
            $taxSupport += $this->numbers->intFromMixed($details['tax_regime_support'] ?? 0);
            $taxMatched += $this->numbers->intFromMixed($details['tax_regime_matched'] ?? 0);
        }

        return [
            'examples' => count($bucket),
            'succeeded_examples' => $succeededCount,
            'failed_examples' => $failedCount,
            'unsupported_examples' => $unsupportedCount,
            'supported_examples' => $supportedCount,
            'f1' => $f1Count === 0 ? null : $this->numbers->bcRoundScale(bcdiv($f1Sum, (string) $f1Count, 8)),
            'precision' => $precCount === 0 ? null : $this->numbers->bcRoundScale(bcdiv($precSum, (string) $precCount, 8)),
            'recall' => $recCount === 0 ? null : $this->numbers->bcRoundScale(bcdiv($recSum, (string) $recCount, 8)),
            'row_coverage' => $covCount === 0 ? null : $this->numbers->bcRoundScale(bcdiv($covSum, (string) $covCount, 8)),
            'exact_kopek_total_accuracy' => $kopekSupport === 0
                ? null
                : $this->numbers->bcRoundScale(bcdiv((string) $kopekMatched, (string) $kopekSupport, 8)),
            'tax_regime_match' => $taxSupport === 0
                ? null
                : $this->numbers->bcRoundScale(bcdiv((string) $taxMatched, (string) $taxSupport, 8)),
            'resources_f1' => $resCount === 0 ? null : $this->numbers->bcRoundScale(bcdiv($resSum, (string) $resCount, 8)),
            'passport_f1' => $passCount === 0 ? null : $this->numbers->bcRoundScale(bcdiv($passSum, (string) $passCount, 8)),
            'regulatory_base_f1' => $regCount === 0 ? null : $this->numbers->bcRoundScale(bcdiv($regSum, (string) $regCount, 8)),
        ];
    }

    /**
     * @return 'supported'|'unsupported'|'failed'
     */
    public function resolveEvaluationOutcome(EvalResult $result): string
    {
        $details = $result->details?->all() ?? [];
        $explicit = $details['evaluation_outcome'] ?? null;
        if (in_array($explicit, ['supported', 'unsupported', 'failed'], true)) {
            return $explicit;
        }

        $error = $details['error'] ?? null;
        if (is_string($error) && $error !== '') {
            return 'failed';
        }

        if ($result->metric === 'f1' && array_key_exists('f1', $details)) {
            return $this->numbers->nullableNumericString($details['f1']) === null ? 'unsupported' : 'supported';
        }

        return $this->numbers->nullableNumericString($result->value) === null ? 'unsupported' : 'supported';
    }

    /**
     * @return numeric-string|null
     */
    private function resolvePrimaryMetricValue(EvalResult $result, string $outcome): ?string
    {
        if ($outcome !== 'supported') {
            return null;
        }

        $details = $result->details?->all() ?? [];
        if ($result->metric === 'f1' && array_key_exists('f1', $details)) {
            return $this->numbers->nullableNumericString($details['f1']);
        }

        return $this->numbers->nullableNumericString($result->value);
    }

    /**
     * @param  Collection<int, EvalResult>  $results
     */
    private function sumDetailInt(Collection $results, string $key): int
    {
        $total = 0;
        foreach ($results as $result) {
            $total += $this->numbers->intFromMixed($result->details?->get($key));
        }

        return $total;
    }

    /**
     * @param  Collection<int, EvalResult>  $results
     */
    private function averageLatency(Collection $results): float
    {
        if ($results->isEmpty()) {
            return 0.0;
        }

        $sum = $this->sumDetailInt($results, 'latency_ms');

        return (float) bcround(bcdiv((string) $sum, (string) $results->count(), 4), 2, \RoundingMode::HalfAwayFromZero);
    }

    /**
     * @param  Collection<int, EvalResult>  $results
     * @param  list<string>  $holdoutCodes
     * @return array<string, numeric-string>
     */
    public function holdoutFixtureScores(Collection $results, array $holdoutCodes): array
    {
        $scores = [];
        foreach ($results as $result) {
            $code = $result->datasetExample?->fixture?->code;
            if ($code === null || ! in_array($code, $holdoutCodes, true)) {
                continue;
            }
            $outcome = $this->resolveEvaluationOutcome($result);
            if ($outcome !== 'supported') {
                continue;
            }
            $val = $this->resolvePrimaryMetricValue($result, $outcome);
            if ($val !== null) {
                $scores[$code] = $this->numbers->bcRoundScale($val);
            }
        }

        return $scores;
    }
}
