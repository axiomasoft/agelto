<?php

declare(strict_types=1);

namespace App\Console\Commands\Llm;

use App\Repositories\Llm\CostDailyRepository;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Идемпотентная команда пересчёта дневной витрины стоимости и токенов LLM (`llm_cost_daily`).
 */
#[AsCommand(name: 'llm:cost:rollup-daily')]
#[Description('Идемпотентная агрегация дневной стоимости и токенов LLM в llm_cost_daily')]
#[Signature('llm:cost:rollup-daily {--date= : Конкретная UTC-дата (YYYY-MM-DD)} {--days= : Число последних UTC-дней для пересчёта (1..366)}')]
final class RollupLlmCostDailyCommand extends Command
{
    private const int MAX_DAYS = 366;

    public function handle(CostDailyRepository $repository): int
    {
        $rawDate = $this->option('date');
        $rawDays = $this->option('days');

        $hasDate = is_string($rawDate) && trim($rawDate) !== '';
        $hasDays = is_string($rawDays) && trim($rawDays) !== '';

        if ($hasDate && $hasDays) {
            $this->error('Нельзя одновременно указывать --date и --days.');

            return self::INVALID;
        }

        if ($hasDate) {
            $targetDay = $this->parseStrictUtcDate(trim($rawDate));
            if ($targetDay === null) {
                $this->error("Некорректная дата --date={$rawDate}. Ожидается YYYY-MM-DD (UTC).");

                return self::INVALID;
            }
            $dates = [$targetDay];
        } else {
            $days = 1;
            if ($hasDays) {
                $trimmedDays = trim($rawDays);
                if (preg_match('/^\d+$/', $trimmedDays) !== 1) {
                    $this->error("Некорректное значение --days={$rawDays}. Ожидается целое число 1..".self::MAX_DAYS.'.');

                    return self::INVALID;
                }
                $days = (int) $trimmedDays;
                if ($days < 1 || $days > self::MAX_DAYS) {
                    $this->error("Некорректное значение --days={$rawDays}. Допустимый диапазон: 1..".self::MAX_DAYS.'.');

                    return self::INVALID;
                }
            }

            $todayUtc = CarbonImmutable::now('UTC')->startOfDay();
            $dates = [];
            for ($offset = $days - 1; $offset >= 0; $offset--) {
                $dates[] = $todayUtc->subDays($offset)->toDateTimeImmutable();
            }
        }

        $totalRows = 0;
        foreach ($dates as $day) {
            $totalRows += $repository->rollupDate($day);
        }

        $firstDay = $dates[0]->format('Y-m-d');
        $lastDay = $dates[array_key_last($dates)]->format('Y-m-d');
        $rangeLabel = $firstDay === $lastDay ? $firstDay : "{$firstDay}..{$lastDay}";

        $this->info(sprintf('Агрегация llm_cost_daily завершена за %s (UTC): обновлено строк — %d.', $rangeLabel, $totalRows));

        return self::SUCCESS;
    }

    private function parseStrictUtcDate(string $value): ?DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            return null;
        }

        return $parsed;
    }
}
