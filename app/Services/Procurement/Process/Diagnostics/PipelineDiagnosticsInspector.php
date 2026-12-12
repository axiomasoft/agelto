<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Enums\Procurement\Ai\AnalysisStep;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Process\Diagnostics\PipelineDiagnosticsRepository;
use Carbon\CarbonImmutable;
use LogicException;

final readonly class PipelineDiagnosticsInspector
{
    public function __construct(private AnalysisRunReadRepository $runs,
        private PipelineDiagnosticsRepository $diagnostics = new PipelineDiagnosticsRepository,
    ) {}

    /**
     * Анализы в `running` дольше порога при истёкшем лизе: extraction получает СВОЙ,
     * обычно больший порог (`checkpoint_stuck_minutes`) — self-requeue-цепочка легитимно
     * проходит через паузы между checkpoint-прогонами дольше, чем single-shot screening
     * (`analysis_stuck_minutes`); разные конфиг-ключи/finding-ключи не дают двум сигналам
     * схлопнуться в один при совместной агрегации.
     *
     * @return array<string, string>
     */
    public function stuckAnalyses(AnalysisStep $step, string $configKey, string $findingKey): array
    {
        $minutes = DiagnosticValues::intConfig("process.diagnostic_thresholds.{$configKey}", 30);

        $count = $this->diagnostics->stuckWork($step, $minutes);

        if ($count === 0) {
            return [];
        }

        return [$findingKey => "Зависших анализов ({$step->value}, running >{$minutes}мин, лиз истёк): {$count}"];
    }

    /** @return array<string,string> */
    public function stuckRuns(): array
    {
        $minutes = DiagnosticValues::intConfig('process.diagnostic_thresholds.document_stuck_minutes', 60);

        $count = $this->runs->stuckScreeningRuns($minutes);

        if ($count === 0) {
            return [];
        }

        return ['stuck_runs' => "Незакрытых прогонов (>{$minutes}мин): {$count}"];
    }

    /**
     * Документы, застрявшие в discovered/downloaded/prepared/screened сверх порога — разрыв
     * моста между стадиями (screened-затор возможен при выключенном `ai.extraction.enabled` или
     * перманентных фейлах extraction). `discovered` включает зависшее скачивание. `failed_permanently`
     * исключены — dead-letter не подбирается ни этой проверкой, ни `pipeline:retry-failed`.
     *
     * @return array<string, string>
     */
    public function stuckDocuments(): array
    {
        $minutes = DiagnosticValues::intConfig('process.diagnostic_thresholds.document_stuck_minutes', 60);

        $rows = $this->diagnostics->stuckDocuments($minutes);

        if ($rows->isEmpty()) {
            return [];
        }

        $breakdown = $rows->map(fn (\stdClass $row): string => sprintf(
            '%s=%d',
            DiagnosticValues::stringValue($row->status, 'document status'),
            DiagnosticValues::integerValue($row->total, 'document count'),
        ))->implode(', ');

        return ['stuck_documents' => "Документов застряло на стадии >{$minutes}мин: {$breakdown}"];
    }

    /**
     * Всплеск `unknown`-веток скрининга (`ScreeningOutcomeHandler::branchByType()`) за окно —
     * возможен дрейф классификатора/новый тип документа.
     *
     * @return array<string, string>
     */
    public function unknownSpike(): array
    {
        $windowHours = DiagnosticValues::intConfig('process.diagnostic_thresholds.spike_window_hours', 24);
        $threshold = DiagnosticValues::intConfig('process.diagnostic_thresholds.unknown_spike_threshold', 20);

        $count = $this->diagnostics->unknownScreenings($windowHours);

        if ($count <= $threshold) {
            return [];
        }

        return ['unknown_spike' => "Всплеск unknown в скрининге за {$windowHours}ч: {$count} (порог {$threshold})"];
    }

    /**
     * Всплеск терминального `unprocessable` за окно — вводная владельца «упёрлись в
     * лимит провайдера → сразу видно в системе».
     *
     * @return array<string, string>
     */
    public function unprocessableSpike(): array
    {
        $windowHours = DiagnosticValues::intConfig('process.diagnostic_thresholds.spike_window_hours', 24);
        $threshold = DiagnosticValues::intConfig('process.diagnostic_thresholds.unprocessable_spike_threshold', 5);

        $count = $this->diagnostics->unprocessable($windowHours);

        if ($count <= $threshold) {
            return [];
        }

        return ['unprocessable_spike' => "Всплеск unprocessable за {$windowHours}ч: {$count} (порог {$threshold})"];
    }

    /**
     * Расхождение rows_expected/extracted — сметы, детерминированно помеченные
     * `EstimateValidator` как suspicious/invalid, за окно.
     *
     * @return array<string, string>
     */
    public function estimateMismatchSpike(): array
    {
        $windowHours = DiagnosticValues::intConfig('process.diagnostic_thresholds.spike_window_hours', 24);
        $threshold = DiagnosticValues::intConfig('process.diagnostic_thresholds.estimate_mismatch_threshold', 5);

        $count = $this->diagnostics->mismatches($windowHours);

        if ($count <= $threshold) {
            return [];
        }

        return ['estimate_mismatch_spike' => "Расхождение rows_expected/extracted за {$windowHours}ч: {$count} suspicious/invalid смет (порог {$threshold})"];
    }

    /**
     * Модель активной политики маршрутизации ближе `config('ai.model_eol_warn_days', 30)` дней к `eol_date`
     * — защита от «модель молча умерла»; отрицательное число дней — модель УЖЕ прошла
     * `eol_date` (условие `<=` покрывает и этот случай).
     *
     * @return array<string, string>
     */
    public function eolModels(): array
    {
        $warnDays = DiagnosticValues::intConfig('ai.model_eol_warn_days', 30);
        $now = CarbonImmutable::now();

        $models = $this->diagnostics->routedModelsWithEndDate();

        $near = [];

        foreach ($models as $model) {
            if ($model->eol_date === null) {
                continue;
            }

            $eol = $model->eol_date;
            $daysLeft = (int) $now->diffInDays($eol, absolute: true);

            if ($eol->isPast()) {
                $daysLeft = -$daysLeft;
            }

            if ($daysLeft <= $warnDays) {
                $successor = $model->successor_model_key ?? '?';
                $near[] = "{$model->model_key} (осталось {$daysLeft}д, преемник {$successor})";
            }
        }

        if ($near === []) {
            return [];
        }

        return ['model_eol' => 'Модели активных маршрутов близки к EOL: '.implode('; ', $near)];
    }

    /**
     * Backlog — документов одновременно в downloaded/prepared/screened
     * (ждут следующей стадии) БЕЗ временного порога, в отличие от `stuckDocuments()` (там —
     * возраст конкретных документов); здесь — суммарный объём очереди.
     *
     * @return array<string, string>
     */
    public function backlogSpike(): array
    {
        $threshold = DiagnosticValues::intConfig('process.diagnostic_thresholds.backlog_threshold', 200);

        $count = $this->diagnostics->backlog();

        if ($count <= $threshold) {
            return [];
        }

        return ['backlog' => "Backlog документов (downloaded/prepared): {$count} (порог {$threshold})"];
    }

    /**
     * Доля failed среди завершённых анализов (оба шага) за короткое окно
     * — быстрый сигнал массового провала (например, протухший API-ключ), в отличие от
     * `spike_window_hours`-счётчиков (сутки).
     *
     * @return array<string, string>
     */
    public function failureRateSpike(): array
    {
        $windowHours = DiagnosticValues::intConfig('process.diagnostic_thresholds.failure_rate_window_hours', 1);
        $thresholdPercent = $this->floatConfig('process.diagnostic_thresholds.failure_rate_threshold_percent', 50.0);
        $counts = $this->diagnostics->outcomes($windowHours);
        $total = $counts !== null ? DiagnosticValues::integerValue($counts->total, 'total transitions') : 0;
        $failed = $counts !== null ? DiagnosticValues::integerValue($counts->failed, 'failed transitions') : 0;

        if ($total === 0) {
            return [];
        }

        $rate = round($failed / $total * 100, 1);

        if ($rate <= $thresholdPercent) {
            return [];
        }

        return ['failure_rate' => "Failure rate анализов за {$windowHours}ч: {$rate}% ({$failed}/{$total}, порог {$thresholdPercent}%)"];
    }

    /**
     * «Нет завершений стадии N минут» — ни одного succeeded-анализа за
     * окно ПРИ НЕПУСТОМ backlog (иначе «нечего обрабатывать» ложно читалось бы как «встал»).
     *
     * @return array<string, string>
     */
    public function noCompletions(): array
    {
        $minutes = DiagnosticValues::intConfig('process.diagnostic_thresholds.no_completions_minutes', 120);

        $hasBacklog = $this->diagnostics->hasBacklog();

        if (! $hasBacklog) {
            return [];
        }

        $recentCompletions = $this->diagnostics->recentCompletions($minutes);

        if ($recentCompletions) {
            return [];
        }

        return ['no_completions' => "Ни одного завершённого анализа за {$minutes}мин при непустом backlog — пайплайн, похоже, встал"];
    }

    private function floatConfig(string $key, float $default): float
    {
        $value = config($key, $default);

        if (! is_float($value) && ! is_int($value)) {
            throw new LogicException("{$key} должен быть числом.");
        }

        return (float) $value;
    }
}
