<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Ai;

use App\Enums\Llm\BillingMode;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Support\Numbers\EstimateBcMath;
use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\LlmSpendReporter;
use ControLlm\Application\Billing\ReportMoney;
use ControLlm\Domain\Dto\Reporting\LlmSpendRow;
use ControLlm\Domain\Dto\Reporting\UsageRow;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/** Physical provider ledger report: settled costs, unknown usage/charge and retained reserves. */
#[Description('Учтённая стоимость и незакрытые резервы provider ledger')]
#[AsCommand(name: 'ai:cost-report')]
#[Signature('ai:cost-report {--days=7 : окно отчёта в днях} {--currency=USD : валюта provider accounts}')]
final class CostReportCommand extends Command
{
    private string $currency = 'USD';

    public function __construct(
        private readonly LlmSpendReporter $reporter,
        private readonly ?SafeLlmSettings $settings = null,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $rawDays = $this->option('days');
        $days = is_numeric($rawDays)
            ? filter_var($rawDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($days === false) {
            $this->error('Параметр --days должен быть положительным целым числом.');

            return self::INVALID;
        }
        $to = CarbonImmutable::now();
        $since = $to->subDays($days);

        $currency = $this->option('currency');
        if (! is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            $this->error('Валюта должна содержать три заглавные латинские буквы.');

            return self::FAILURE;
        }
        $this->currency = $currency;
        $report = $this->reporter->report(from: $since, to: $to, currency: $currency);

        if ($report->rows->isEmpty()) {
            $this->info("Вызовов LLM за последние {$days} дн. не найдено.");
            $this->line($report->signature->toLine());
            $this->warnBeyondHorizon($report->beyondHorizon, $report->signature->horizonMonths);

            return self::SUCCESS;
        }

        $rubPerUsd = ($this->settings ?? app(SafeLlmSettings::class))->budget()['usd_to_rub_rate'];

        $hasMeteredRows = $report->rows->contains(static fn (LlmSpendRow $row): bool => ! self::isSubscriptionRow($row));

        $this->table(
            ['provider', 'model', 'purpose', 'calls', 'prompt_tokens', 'cached_tokens', 'cache_write_tokens', 'completion_tokens', 'thinking_tokens', 'cost '.$currency, 'unknown usage/charge', 'reserved '.$currency],
            $report->rows->map(fn ($row): array => [
                $row->provider,
                $row->model,
                $row->purpose,
                $row->calls,
                $row->promptTokens,
                $row->cachedTokens,
                $row->cacheWrite30mTokens + $row->cacheWrite12hTokens,
                $row->completionTokens,
                $row->thinkingTokens,
                self::isSubscriptionRow($row) ? '— (подписка)' : $this->formatAmount($row->costMicros),
                $row->unknownCalls,
                self::isSubscriptionRow($row) ? '— (подписка)' : $this->formatAmount($row->reservedMicros),
            ])->all(),
        );

        if ($hasMeteredRows) {
            $this->line(sprintf('Учтено за %d дн.: %s', $days, $this->formatAmount($report->totalCostMicros)));
            if ($currency === 'USD') {
                $this->line(sprintf('%s по курсу %.2f ₽/$ (BudgetAndLimitsSettings)',
                    $this->formatRub($report->totalCostMicros, $rubPerUsd), $rubPerUsd));
            }
        } else {
            $this->line(sprintf('Учтено за %d дн.: — (подписка)', $days));
        }
        $this->line('Экономия кэша: цена сравнения не зафиксирована.');
        if ($hasMeteredRows && ($report->unknownCalls > 0 || $report->reservedMicros > 0)) {
            $this->warn(sprintf('Неуточнённые usage/charge: %d; остаётся зарезервировано %s.',
                $report->unknownCalls, $this->formatAmount($report->reservedMicros)));
        } elseif (! $hasMeteredRows && $report->unknownCalls > 0) {
            $this->warn(sprintf('Неуточнённые usage/charge: %d.', $report->unknownCalls));
        }

        $this->renderDaily($report->dailyRows);
        $this->line($report->signature->toLine());
        $this->warnBeyondHorizon($report->beyondHorizon, $report->signature->horizonMonths);

        return self::SUCCESS;
    }

    /**
     * @param  list<UsageRow>  $dailyRows
     */
    private function renderDaily(array $dailyRows): void
    {
        if ($dailyRows === []) {
            return;
        }

        $this->newLine();
        $this->line('Расход по календарным дням (пояс '.$this->timezone().'):');
        $this->table(
            ['day', 'provider', 'model', 'calls', 'cost '.$this->currency, 'unknown usage/charge', 'reserved '.$this->currency],
            array_map(fn (UsageRow $row): array => [
                $row->day?->toDateString(),
                $row->provider,
                $row->model,
                $row->calls,
                self::isSubscriptionRow($row) ? '— (подписка)' : $this->formatAmount($row->costMicros),
                $row->unknownCalls,
                self::isSubscriptionRow($row) ? '— (подписка)' : $this->formatAmount($row->reservedMicros),
            ], $dailyRows),
        );
    }

    /**
     * Запрос за пределом горизонта хранения не отвечает молча пустой серией (контракт §4): часть
     * окна старше retention уехала вместе с партициями, и это говорится словами.
     */
    private function warnBeyondHorizon(bool $beyondHorizon, ?int $horizonMonths): void
    {
        if (! $beyondHorizon) {
            return;
        }

        $this->warn(sprintf(
            'Часть окна за горизонтом хранения (%d мес.): данных за эти дни нет — партиции удалены.',
            $horizonMonths ?? throw new \LogicException('Retention cutoff is absent.'),
        ));
    }

    private static function isSubscriptionRow(LlmSpendRow|UsageRow $row): bool
    {
        return $row->billingMode === BillingMode::SubscriptionQuota->value;
    }

    private function formatAmount(int $micros): string
    {
        return ReportMoney::format($micros, $this->currency);
    }

    private function formatRub(int $micros, float $rubPerUsd): string
    {
        $rate = EstimateBcMath::fromScalar($rubPerUsd);
        if ($rate === null || bccomp($rate, '0', 10) < 0) {
            throw new \UnexpectedValueException('ai.cost_report.rub_per_usd must be numeric.');
        }

        $rub = bcmul(num1: bcdiv(num1: (string) $micros, num2: '1000000', scale: 8), num2: $rate, scale: 6);
        $rounded = EstimateBcMath::roundMoney($rub);

        return $rounded.' ₽';
    }

    private function timezone(): string
    {
        $timezone = config('app.timezone');

        if (! is_string($timezone)) {
            throw new \UnexpectedValueException('app.timezone must be a string.');
        }

        return $timezone;
    }
}
