<?php

declare(strict_types=1);

namespace App\Pulse\Cards;

use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Settings\BudgetAndLimitsSettings;
use App\Support\Numbers\EstimateBcMath;
use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\ReportMoney;
use ControLlm\Contracts\Billing\UsageSource;
use ControLlm\Domain\Dto\Reporting\UsageQuery;
use ControLlm\Domain\Dto\Reporting\UsageRow;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Laravel\Pulse\Livewire\Card;
use Livewire\Attributes\Lazy;

/**
 * Pulse-карточка токенов и стоимости за последние 24 часа с группировкой по `purpose`.
 * Читает {@see UsageSource} и показывает подпись источника. Пересчёт в рубли использует
 * {@see BudgetAndLimitsSettings::$usd_to_rub_rate} через {@see SafeLlmSettings}.
 */
#[Lazy]
final class LlmSpendCard extends Card
{
    public function render(): View
    {
        // Livewire создаёт компонент как `new $class` (`Factory::create()`) и зовёт `render()` без
        // аргументов — ни конструкторной инъекции, ни инъекции в метод у Pulse-карточки быть не
        // может. Резолв из контейнера ЗДЕСЬ — граница фреймворка, а не сервис-локатор из лени.
        $source = app(UsageSource::class);

        $to = CarbonImmutable::now();
        $report = $source->usage(new UsageQuery(from: $to->subDay(), to: $to, byPurpose: true, byBillingMode: true));

        /** @var Collection<int, UsageRow> $rows */
        $rows = Collection::make($report->rows);
        $rubPerUsd = $this->rubPerUsd();
        $hasMeteredRows = $rows->contains(static fn (UsageRow $row): bool => ! self::isSubscriptionRow($row));
        $totalCostMicros = $rows->reduce(
            static fn (int $total, UsageRow $row): int => $total + (! self::isSubscriptionRow($row) && $row->currency === 'USD' ? $row->costMicros : 0),
            initial: 0,
        );

        $safeUsdMicros = max(0, $totalCostMicros);
        $formattedTotalUsd = ReportMoney::format($safeUsdMicros, 'USD');
        $rateStr = EstimateBcMath::fromScalar($rubPerUsd) ?? '0';
        $totalUsdExact = bcdiv((string) $safeUsdMicros, '1000000', 8);
        $formattedTotalRub = EstimateBcMath::roundMoney(bcmul($totalUsdExact, $rateStr, 8));

        /** @var list<string> $formattedRowCosts */
        $formattedRowCosts = $rows->map(static fn (UsageRow $row): string => self::formatRowCost($row))->all();

        return view('livewire.pulse.llm-spend', [
            'cardRows' => $this->rows,
            'usageRows' => $rows,
            'rows' => $rows,
            'hasMeteredRows' => $hasMeteredRows,
            'rubPerUsd' => $rubPerUsd,
            'totalCostMicros' => $totalCostMicros,
            'formattedTotalUsd' => $formattedTotalUsd,
            'formattedTotalRub' => $formattedTotalRub,
            'formattedRowCosts' => $formattedRowCosts,
            'signature' => $report->signature->toLine(),
        ]);
    }

    private static function formatRowCost(UsageRow $row): string
    {
        if (self::isSubscriptionRow($row)) {
            return '— (подписка)';
        }
        if ($row->costMicros < 0) {
            return '—';
        }

        return ReportMoney::format($row->costMicros, $row->currency);
    }

    private static function isSubscriptionRow(UsageRow $row): bool
    {
        return $row->billingMode === 'subscription_quota';
    }

    private function rubPerUsd(): float
    {
        return app(SafeLlmSettings::class)->budget()['usd_to_rub_rate'];
    }
}
