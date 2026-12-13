<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Ai;

use App\Exceptions\Procurement\OperationFailed;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use ControLlm\Application\Billing\BillingExportCsvReader;
use ControLlm\Application\Billing\BillingReconciler;
use ControLlm\Contracts\Billing\UsageSource;
use ControLlm\Domain\Dto\Reporting\ReconciliationReport;
use ControLlm\Domain\Dto\Reporting\ReconciliationRow;
use ControLlm\Errors\BillingExportUnreadable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Процедура сверки трекинга с биллингом провайдера: печатает дельту, НЕ падает и НЕ шлёт алерт (лаг биллинга ≥24ч делает
 * автоматический вердикт недостоверным) — ненулевой код возврата только под `--fail-on-breach`.
 * Периодичность (ежемесячно + после смены модели/маршрута) назначена документом
 * (`docs/dev/runbooks/billing-reconcile.md`), не планировщиком.
 */
#[Description('Сверка нашего трекинга LLM-расхода с ручной выгрузкой биллинга провайдера')]
#[AsCommand(name: 'ai:cost-reconcile')]
#[Signature('ai:cost-reconcile
        {--from= : начало периода YYYY-MM-DD, включительно}
        {--to= : конец периода YYYY-MM-DD, исключительно}
        {--file= : путь к нормализованному CSV выгрузки биллинга (колонки date,cost[,currency,service,sku])}
        {--fail-on-breach : ненулевой код возврата, если расхождение выше порога}')]
final class CostReconcileCommand extends Command
{
    public function handle(UsageSource $usageSource, BillingExportCsvReader $csvReader): int
    {
        $from = $this->parseDateOption('from');
        $to = $this->parseDateOption('to');
        $file = (string) $this->option('file');

        if ($from === null || $to === null || $file === '') {
            $this->error('Обязательны --from=YYYY-MM-DD --to=YYYY-MM-DD --file=<путь к выгрузке>.');

            return self::FAILURE;
        }

        if ($from->gte($to)) {
            $this->error("Некорректный период сверки: --from ({$from->toDateString()}) должен быть меньше --to ({$to->toDateString()}).");

            return self::FAILURE;
        }

        try {
            $reconciler = new BillingReconciler(
                usageSource: $usageSource,
                csvReader: $csvReader,
                thresholdPercent: config()->float('ai.reconcile.threshold_percent', 10.0),
                timezone: config()->string('app.timezone'),
            );
            $report = $reconciler->reconcile($from, $to, $file);
        } catch (BillingExportUnreadable|OperationFailed $e) {
            $this->error(str_replace('Unknown columns in billing export header', 'Незнакомые колонки выгрузки', $e->getMessage()));

            return self::FAILURE;
        }

        if ($report->exportEmpty) {
            $this->warn('Выгрузка не содержит строк за указанный период — сравнить не с чем.');
            $this->line($report->signature->toLine());

            return self::SUCCESS;
        }

        $this->renderTable($report);
        $this->renderTotals($report);
        $this->line($report->signature->toLine());

        if (! $report->exceedsThreshold) {
            $this->info(sprintf('Расхождение %.2f%% в пределах порога %.2f%%.', $report->deltaPercent, $report->thresholdPercent));

            return self::SUCCESS;
        }

        if (! $report->totalExceedsThreshold && $report->dailyExceedsThreshold) {
            $this->warn(sprintf(
                'Дневное расхождение до %.2f%% (%d дн., сумма |дельта| %s при итоговой дельте %.2f%%) превышает порог %.2f%% (config(ai.reconcile.threshold_percent)) — см. docs/dev/runbooks/billing-reconcile.md.',
                $report->maxDailyDeltaPercent,
                $report->daysExceedingThreshold,
                $this->formatUsd($report->sumAbsoluteDeltaMicros),
                $report->deltaPercent,
                $report->thresholdPercent,
            ));
        } else {
            $this->warn(sprintf(
                'Расхождение %.2f%% превышает порог %.2f%% (config(ai.reconcile.threshold_percent)) — см. docs/dev/runbooks/billing-reconcile.md.',
                $report->deltaPercent,
                $report->thresholdPercent,
            ));
        }

        return $this->option('fail-on-breach') ? self::FAILURE : self::SUCCESS;
    }

    private function renderTable(ReconciliationReport $report): void
    {
        $this->table(
            ['day', 'наш трекинг', 'выгрузка', 'дельта', 'дельта %'],
            array_map(fn (ReconciliationRow $row): array => [
                $row->day->toDateString(),
                $this->formatUsd($row->trackedMicros),
                $this->formatUsd($row->exportedMicros),
                $this->formatUsd($row->deltaMicros),
                sprintf('%.2f%%', $row->deltaPercent),
            ], $report->rows),
        );
    }

    private function renderTotals(ReconciliationReport $report): void
    {
        $this->line(sprintf(
            'Итого: наш трекинг %s, выгрузка %s, дельта %s (%.2f%%)',
            $this->formatUsd($report->trackedTotalMicros),
            $this->formatUsd($report->exportedTotalMicros),
            $this->formatUsd($report->deltaTotalMicros),
            $report->deltaPercent,
        ));
    }

    private function parseDateOption(string $name): ?CarbonImmutable
    {
        $value = $this->option($name);

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }

        $timezone = config('app.timezone');
        $tz = is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $tz);
            $errors = CarbonImmutable::getLastErrors();
            if (! $date instanceof CarbonImmutable
                || ($errors !== false && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))
                || $date->format('Y-m-d') !== $value) {
                return null;
            }

            return $date->startOfDay();
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private function formatUsd(int $micros): string
    {
        $sign = $micros < 0 ? '-' : '';
        $absMicros = $micros < 0 ? ltrim((string) $micros, '-') : (string) $micros;
        $rounded = bcdiv(bcadd($absMicros, '50', 0), '100', 0);

        return $sign.'$'.bcdiv($rounded, '10000', 4);
    }
}
