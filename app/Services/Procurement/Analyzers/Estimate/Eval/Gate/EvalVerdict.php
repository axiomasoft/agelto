<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval\Gate;

use App\Models\Procurement\Ai\EvalRun;
use App\Repositories\Procurement\Ai\EvalRunReadRepository;

final readonly class EvalVerdict
{
    public function __construct(
        private EvalRunReadRepository $evalRunReads,
        private EvalDataset $dataset,
        private EvalResultAggregation $aggregation,
        private EvalMetricValues $numbers,
    ) {}

    /**
     * Оценка уже сохранённого EvalRun (и опционально сравнение с baseline) — всегда fail-closed.
     *
     * @param  array{exists: bool, holdout: list<string>, tune: list<string>, overlap: list<string>}|null  $splitMetaOverride
     * @return array{
     *     verdict: 'accept'|'reject',
     *     passed: bool,
     *     reasons: list<string>,
     *     baseline_run_id: ?int,
     *     deltas: array<string, mixed>,
     *     metrics: array<string, mixed>,
     * }
     */
    public function evaluateRun(EvalRun $candidate, ?EvalRun $baseline = null, ?array $splitMetaOverride = null): array
    {
        $reasons = [];
        $candidateMetrics = $candidate->metrics?->all() ?? [];
        $resultsRun = $this->resolveCanonicalRun($candidate);

        if ($candidate->provider === 'dry-run'
            || $candidate->model === 'dry-run'
            || $candidate->ci_status === 'dry_run'
            || ($candidateMetrics['is_dry_run'] ?? false) === true) {
            $reasons[] = 'Прогон является симуляцией (dry-run) — допуск запрещён.';
        }

        if ($candidate->ci_status === 'insufficient_data' || ($candidateMetrics['insufficient_data'] ?? false) === true) {
            $reasons[] = 'Недостаточно данных для оценки (insufficient_data) — допуск запрещён.';
        }

        if ($candidateMetrics === []) {
            $reasons[] = 'Метрики прогона отсутствуют — допуск запрещён.';
        }

        if ($candidate->prompt_version_set === null || $candidate->prompt_version_set->isEmpty()) {
            $reasons[] = 'Отсутствует закреплённый prompt_version_set.';
        }

        if (! is_string($candidateMetrics['rules_hash'] ?? null) || $candidateMetrics['rules_hash'] === '') {
            $reasons[] = 'Отсутствует закреплённый rules_hash.';
        }

        $results = $this->evalRunReads->orderedResults($resultsRun);

        if ($results->isEmpty()) {
            $reasons[] = 'Датасет эталонов пуст — нет ни одного результата оценки.';
        }

        $splitMeta = $splitMetaOverride ?? $this->dataset->loadSplitMetadata();
        if (! $splitMeta['exists']) {
            $reasons[] = 'Файл разбиения holdout/tune не найден — невозможно подтвердить отсутствие регрессии на holdout.';
        } else {
            if ($splitMeta['overlap'] !== []) {
                $reasons[] = 'Обнаружена утечка holdout: коды ['.implode(', ', $splitMeta['overlap']).'] присутствуют одновременно в holdout и tune.';
            }
            if ($splitMeta['holdout'] === []) {
                $reasons[] = 'Подвыборка holdout пуста — невозможно подтвердить отсутствие регрессии.';
            }
        }

        $aggregated = $this->aggregation->aggregateResults($results, $splitMeta['holdout'], $candidateMetrics);

        if ($splitMeta['exists'] && $splitMeta['holdout'] !== []) {
            if ($aggregated['holdout']['examples'] === 0) {
                $reasons[] = 'В прогоне нет ни одного результата на holdout-подвыборке — допуск запрещён.';
            } elseif ($aggregated['holdout']['succeeded_examples'] <= 0 || $aggregated['holdout']['supported_examples'] <= 0) {
                $reasons[] = 'На holdout-подвыборке нет ни одной успешной поддержанной оценки — допуск запрещён.';
            } elseif ($aggregated['holdout']['failed_examples'] > 0) {
                $reasons[] = 'На holdout есть ошибки извлечения — допуск запрещён.';
            } elseif (bccomp($aggregated['holdout']['f1'] ?? '0', '0', 4) <= 0) {
                $reasons[] = 'Для допуска требуется положительный F1 на holdout.';
            }
        }

        $leakageVersions = $this->dataset->detectVersionLeakage($results, $splitMeta['holdout']);
        if ($leakageVersions !== []) {
            $reasons[] = 'Утечка holdout через общие document_version_id или одинаковое содержимое в tune: ['.implode(', ', $leakageVersions).'].';
        }

        if (($candidateMetrics['examples_evaluated'] ?? $aggregated['overall']['succeeded_examples']) <= 0
            || $aggregated['overall']['succeeded_examples'] <= 0
            || $aggregated['overall']['supported_examples'] <= 0) {
            $reasons[] = 'Ни один пример датасета не оценён успешно с поддержанной метрикой.';
        }

        $deltas = [];
        if ($baseline !== null) {
            $baselineRun = $this->resolveCanonicalRun($baseline);
            $baselineReasons = $this->validateBaseline($baselineRun);
            if ($resultsRun->metrics?->get('metrics_version') !== $baselineRun->metrics?->get('metrics_version')) {
                $baselineReasons[] = 'Разные версии метрик. Для нового эталона задайте отдельный --dataset-version.';
            }
            if ($baselineReasons !== []) {
                array_push($reasons, ...$baselineReasons);
            } else {
                $baselineResults = $this->evalRunReads->orderedResults($baselineRun);
                $baselineMetrics = $baselineRun->metrics?->all() ?? [];
                $baselineAgg = $this->aggregation->aggregateResults($baselineResults, $splitMeta['holdout'], $baselineMetrics);

                $deltas = $this->computeDeltas($baselineAgg, $aggregated);

                foreach (['f1', 'row_coverage', 'exact_kopek_total_accuracy', 'tax_regime_match', 'resources_f1', 'passport_f1', 'regulatory_base_f1'] as $metricKey) {
                    $baseHoldoutVal = $baselineAgg['holdout'][$metricKey] ?? null;
                    $candHoldoutVal = $aggregated['holdout'][$metricKey] ?? null;

                    if ($baseHoldoutVal !== null && $candHoldoutVal === null) {
                        $reasons[] = "Метрика holdout.{$metricKey} исчезла относительно baseline #{$baselineRun->id}.";

                        continue;
                    }

                    if ($baseHoldoutVal !== null && bccomp($candHoldoutVal, $baseHoldoutVal, EvalMetricValues::METRIC_SCALE) < 0) {
                        $reasons[] = "Регрессия holdout.{$metricKey}: {$baseHoldoutVal} -> {$candHoldoutVal} (baseline #{$baselineRun->id}).";
                    }
                }

                // Per-fixture holdout regression guard
                $candScores = $this->aggregation->holdoutFixtureScores($results, $splitMeta['holdout']);
                foreach ($this->aggregation->holdoutFixtureScores($baselineResults, $splitMeta['holdout']) as $code => $baseScore) {
                    $candScore = $candScores[$code] ?? null;
                    if ($candScore === null) {
                        $reasons[] = "Эталон holdout {$code} отсутствует (или не оценён успешно) в прогоне-кандидате.";
                    } elseif (bccomp($candScore, $baseScore, EvalMetricValues::METRIC_SCALE) < 0) {
                        $reasons[] = "Регрессия holdout-эталона {$code}: {$baseScore} -> {$candScore}.";
                    }
                }
            }
        }

        $passed = $reasons === [];

        return [
            'verdict' => $passed ? 'accept' : 'reject',
            'passed' => $passed,
            'reasons' => $reasons,
            'baseline_run_id' => $baseline?->id,
            'deltas' => $deltas,
            'metrics' => $aggregated,
        ];
    }

    /**
     * @return array{verdict: 'accept'|'reject', passed: bool, reasons: list<string>, baseline_run_id: ?int, deltas: array<string, mixed>, metrics: array<string, mixed>}
     */
    public function evaluateFinalizedHit(EvalRun $existing): array
    {
        $canonical = $this->resolveCanonicalRun($existing);
        $metricsSource = $existing->metrics?->all() ?? [];
        $canonicalMetrics = $canonical->metrics?->all() ?? [];
        $recordedGate = $metricsSource['gate'] ?? $canonicalMetrics['gate'] ?? null;

        if (is_array($recordedGate)
            && array_key_exists('verdict', $recordedGate)
            && array_key_exists('passed', $recordedGate)) {
            $recordedBaselineId = $recordedGate['baseline_run_id'] ?? null;
            $baselineRunId = is_int($recordedBaselineId) || (is_string($recordedBaselineId) && ctype_digit($recordedBaselineId))
                ? (int) $recordedBaselineId
                : null;

            $passed = $existing->ci_status === 'pass' && (bool) $recordedGate['passed'];
            $reasons = array_values(array_filter(
                is_array($recordedGate['reasons'] ?? null) ? $recordedGate['reasons'] : [],
                is_string(...),
            ));
            if (! $passed && $reasons === []) {
                $reasons = ["Прогон #{$existing->id} ранее отклонён (ci_status={$existing->ci_status})."];
            }

            /** @var array<string, mixed> $deltas */
            $deltas = [];
            if (is_array($recordedGate['deltas'] ?? null)) {
                foreach ($recordedGate['deltas'] as $k => $v) {
                    if (is_string($k)) {
                        $deltas[$k] = $v;
                    }
                }
            }

            $storedMetrics = $metricsSource !== [] ? $metricsSource : $canonicalMetrics;
            if (is_array($storedMetrics['overall'] ?? null)
                && is_array($storedMetrics['tune'] ?? null)
                && is_array($storedMetrics['holdout'] ?? null)) {
                $metrics = [
                    'overall' => $storedMetrics['overall'],
                    'tune' => $storedMetrics['tune'],
                    'holdout' => $storedMetrics['holdout'],
                    'cost_micros' => $this->numbers->intFromMixed($storedMetrics['cost_micros'] ?? 0),
                    'prompt_tokens' => $this->numbers->intFromMixed($storedMetrics['prompt_tokens'] ?? 0),
                    'completion_tokens' => $this->numbers->intFromMixed($storedMetrics['completion_tokens'] ?? 0),
                    'avg_latency_ms' => is_float($storedMetrics['avg_latency_ms'] ?? null) || is_int($storedMetrics['avg_latency_ms'] ?? null)
                        ? (float) $storedMetrics['avg_latency_ms']
                        : 0.0,
                ];
            } else {
                $splitSnap = is_array($storedMetrics['split_snapshot'] ?? null) ? $storedMetrics['split_snapshot'] : null;
                $holdout = is_array($splitSnap['holdout'] ?? null)
                    ? array_values(array_filter($splitSnap['holdout'], is_string(...)))
                    : $this->dataset->loadSplitMetadata()['holdout'];
                $results = $this->evalRunReads->orderedResults($canonical);
                $metrics = $this->aggregation->aggregateResults($results, $holdout, $storedMetrics);
            }

            return [
                'verdict' => $passed ? 'accept' : 'reject',
                'passed' => $passed,
                'reasons' => $reasons,
                'baseline_run_id' => $baselineRunId,
                'deltas' => $deltas,
                'metrics' => $metrics,
            ];
        }

        // Legacy rows without a recorded gate payload fall back to live evaluation against latest passed baseline.
        $baseline = $this->evalRunReads->latestPassedBaseline(
            $canonical->task,
            $canonical->document_type,
            $canonical->dataset_version,
            $canonical->id,
        );

        $gate = $this->evaluateRun($existing, $baseline);

        if ($existing->ci_status !== 'pass') {
            $gate['passed'] = false;
            $gate['verdict'] = 'reject';
            if ($gate['reasons'] === []) {
                $gate['reasons'] = ["Прогон #{$existing->id} ранее отклонён (ci_status={$existing->ci_status})."];
            }
        }

        return $gate;
    }

    public function resolveCanonicalRun(EvalRun $run): EvalRun
    {
        $seen = [$run->id => true];
        $current = $run;

        while (true) {
            $linkedId = $current->metrics?->get('canonical_eval_run_id');
            if (! is_int($linkedId) && ! (is_string($linkedId) && ctype_digit($linkedId))) {
                return $current;
            }
            $nextId = (int) $linkedId;
            if (isset($seen[$nextId])) {
                return $current;
            }
            $seen[$nextId] = true;
            $next = $this->evalRunReads->find($nextId);
            if ($next === null) {
                return $current;
            }
            $current = $next;
        }
    }

    /**
     * @return list<string>
     */
    private function validateBaseline(EvalRun $baseline): array
    {
        $reasons = [];
        $metrics = $baseline->metrics?->all() ?? [];

        if ($baseline->provider === 'dry-run' || $baseline->model === 'dry-run' || ($metrics['is_dry_run'] ?? false) === true) {
            $reasons[] = "Baseline #{$baseline->id} является симуляцией (dry-run).";
        }
        if ($baseline->prompt_version_set === null || $baseline->prompt_version_set->isEmpty()) {
            $reasons[] = "Baseline #{$baseline->id} не имеет prompt_version_set.";
        }
        if ($metrics === []) {
            $reasons[] = "Baseline #{$baseline->id} не имеет метрик.";
        }

        return $reasons;
    }

    /**
     * @param  array{
     *     overall: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     tune: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     holdout: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     avg_latency_ms: float,
     * }  $baseAgg
     * @param  array{
     *     overall: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     tune: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     holdout: array{examples: int, succeeded_examples: int, failed_examples: int, unsupported_examples?: int, supported_examples: int, f1: ?numeric-string, precision: ?numeric-string, recall: ?numeric-string, row_coverage: ?numeric-string, exact_kopek_total_accuracy: ?numeric-string, tax_regime_match: ?numeric-string, resources_f1: ?numeric-string, passport_f1: ?numeric-string, regulatory_base_f1: ?numeric-string},
     *     cost_micros: int,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     avg_latency_ms: float,
     * }  $candAgg
     * @return array<string, mixed>
     */
    private function computeDeltas(array $baseAgg, array $candAgg): array
    {
        $deltas = [];
        foreach (['overall', 'tune', 'holdout'] as $split) {
            $baseSplit = $baseAgg[$split];
            $candSplit = $candAgg[$split];
            foreach (['f1', 'row_coverage', 'exact_kopek_total_accuracy', 'tax_regime_match', 'resources_f1', 'passport_f1', 'regulatory_base_f1'] as $metric) {
                $b = $baseSplit[$metric];
                $c = $candSplit[$metric];
                $deltas["{$split}_{$metric}_delta"] = ($b !== null && $c !== null)
                    ? bcsub($c, $b, EvalMetricValues::METRIC_SCALE)
                    : null;
            }
        }

        $deltas['cost_micros_delta'] = $candAgg['cost_micros'] - $baseAgg['cost_micros'];
        $baseLat = $this->numbers->nullableNumericString($baseAgg['avg_latency_ms']) ?? '0';
        $candLat = $this->numbers->nullableNumericString($candAgg['avg_latency_ms']) ?? '0';
        $deltas['avg_latency_ms_delta'] = bcsub($candLat, $baseLat, 2);

        return $deltas;
    }
}
