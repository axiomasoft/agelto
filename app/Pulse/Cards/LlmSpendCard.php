<?php

declare(strict_types=1);

namespace App\Pulse\Cards;

use ControLlm\Domain\Dto\Reporting\UsageQuery;
use ControLlm\Domain\Dto\Reporting\UsageRow;
use ControLlm\Contracts\Billing\UsageSource;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Settings\BudgetAndLimitsSettings;
use Carbon\CarbonImmutable;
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
        $report = $source->usage(new UsageQuery(from: $to->subDay(), to: $to, byPurpose: true));

        /** @var Collection<int, UsageRow> $rows */
        $rows = Collection::make($report->rows);

        return view('livewire.pulse.llm-spend', [
            'rows' => $rows,
            'rubPerUsd' => $this->rubPerUsd(),
            'totalCostMicros' => $rows->reduce(
                static fn (int $total, UsageRow $row): int => $total + $row->costMicros,
                initial: 0,
            ),
            'signature' => $report->signature->toLine(),
        ]);
    }

    private function rubPerUsd(): float
    {
        return app(SafeLlmSettings::class)->budget()['usd_to_rub_rate'];
    }
}
