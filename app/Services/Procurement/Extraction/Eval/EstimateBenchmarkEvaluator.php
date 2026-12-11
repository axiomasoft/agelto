<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Eval;

use App\Support\Numbers\EstimateBcMath;

/**
 * Multi-axis benchmark evaluator for comparing extraction runs across models
 * (e.g. Grok vs Gemini 4 Hydrogen vs Gemini 4 Neon / reference baseline).
 */
final readonly class EstimateBenchmarkEvaluator
{
    /**
     * @param  array{rows_count: int, total_amount: ?string, item_totals: list<string>}  $reference
     * @param  array{rows_count: int, total_amount: ?string, item_totals: list<string>, total_tokens: int, validation_status: ?string}  $candidate
     * @return array{
     *     row_recall: float,
     *     numeric_exact_match_rate: float,
     *     grand_total_match: bool,
     *     grand_total_delta_rub: ?string,
     *     tokens_per_row: float,
     *     total_tokens: int,
     *     validation_status: ?string
     * }
     */
    public function compare(array $reference, array $candidate): array
    {
        $refRows = max(0, $reference['rows_count']);
        $candRows = max(0, $candidate['rows_count']);
        $rowRecall = $refRows === 0 ? 1.0 : min(1.0, round($candRows / $refRows, 4));

        // Order-insensitive numeric multiset match within ±0.01 RUB tolerance.
        $refNums = $this->normalizeMoneyList($reference['item_totals']);
        $candNums = $this->normalizeMoneyList($candidate['item_totals']);
        $matched = 0;
        $used = [];
        foreach ($refNums as $rVal) {
            foreach ($candNums as $ci => $cVal) {
                if (isset($used[$ci])) {
                    continue;
                }
                $diff = EstimateBcMath::sub($rVal, $cVal, 2);
                $abs = str_starts_with($diff, '-') ? substr($diff, 1) : $diff;
                if (bccomp($abs, '0.01', 2) <= 0) {
                    $used[$ci] = true;
                    $matched++;
                    break;
                }
            }
        }
        $exactMatchRate = count($refNums) === 0 ? 1.0 : round($matched / count($refNums), 4);

        $refTotal = EstimateBcMath::parse($reference['total_amount']);
        $candTotal = EstimateBcMath::parse($candidate['total_amount']);
        $delta = null;
        $grandMatch = false;
        if ($refTotal !== null && $candTotal !== null) {
            $delta = EstimateBcMath::sub($candTotal, $refTotal, 2);
            $absDelta = str_starts_with($delta, '-') ? substr($delta, 1) : $delta;
            $grandMatch = bccomp($absDelta, '0.05', 2) <= 0;
        } elseif ($refTotal === null && $candTotal === null) {
            $grandMatch = true;
        }

        $tokensPerRow = $candRows > 0 ? round($candidate['total_tokens'] / $candRows, 1) : (float) $candidate['total_tokens'];

        return [
            'row_recall' => $rowRecall,
            'numeric_exact_match_rate' => $exactMatchRate,
            'grand_total_match' => $grandMatch,
            'grand_total_delta_rub' => $delta,
            'tokens_per_row' => $tokensPerRow,
            'total_tokens' => $candidate['total_tokens'],
            'validation_status' => $candidate['validation_status'],
        ];
    }

    /**
     * @param  list<string>  $raw
     * @return list<numeric-string>
     */
    private function normalizeMoneyList(array $raw): array
    {
        $out = [];
        foreach ($raw as $val) {
            $parsed = EstimateBcMath::parse($val);
            if ($parsed !== null) {
                $out[] = bcadd($parsed, '0', 2);
            }
        }

        return $out;
    }
}
