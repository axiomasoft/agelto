<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Intelligence;

use App\Services\Procurement\Intelligence\Storage\IntelPartitionManager;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Создаёт помесячные партиции (`epoch_month`) на `+3` месяца вперёд для всех динамически
 * обнаруженных партиционированных таблиц `intel_*` внешней БД `agelto_intel` и переводит
 * GIN-индексы старых партиций (> 2 мес.) в `fastupdate = off` + `gin_clean_pending_list()`.
 */
#[Description('Создать помесячные партиции intel_* на несколько месяцев вперёд и заморозить старые GIN-индексы')]
#[AsCommand(name: 'intel:partitions:ensure')]
#[Signature('intel:partitions:ensure
        {--months= : число месяцев pre-allocation вперёд (по умолчанию config(intel.partitions.premake_months))}
        {--freeze-after= : возраст партиций в месяцах для fastupdate=off (по умолчанию config(intel.partitions.gin_freeze_after_months))}
        {--reference-month= : опорный месяц в формате YYYY-MM (UTC, по умолчанию текущий)}
        {--json : машинный вывод JSON}')]
final class EnsureIntelPartitionsCommand extends Command
{
    public function __construct(
        private readonly IntelPartitionManager $manager = new IntelPartitionManager,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        try {
            $premakeMonths = $this->parseOptionalNonNegativeInt('months');
            $freezeAfterMonths = $this->parseOptionalNonNegativeInt('freeze-after');
            $referenceMonth = $this->parseOptionalReferenceMonth();
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $result = $this->manager->ensure(
            referenceMonth: $referenceMonth,
            premakeMonths: $premakeMonths,
            ginFreezeAfterMonths: $freezeAfterMonths,
        );

        if ((bool) $this->option('json')) {
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Таблиц intel_*: %d; создано партиций: %d; заморожено GIN-индексов: %d.',
            count($result['tables']),
            count($result['created_partitions']),
            count($result['frozen_gin_indexes']),
        ));

        return self::SUCCESS;
    }

    private function parseOptionalNonNegativeInt(string $optionName): ?int
    {
        $raw = $this->option($optionName);
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw) || preg_match('/^\d+$/D', $raw) !== 1) {
            throw new InvalidArgumentException("Опция --{$optionName} должна быть неотрицательным целым числом.");
        }

        return (int) $raw;
    }

    private function parseOptionalReferenceMonth(): ?CarbonImmutable
    {
        $raw = $this->option('reference-month');
        if ($raw === null || $raw === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}$/D', $raw) !== 1) {
            throw new InvalidArgumentException('Опция --reference-month должна иметь формат YYYY-MM.');
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m', $raw, 'UTC');
        if ($parsed === null || $parsed->format('Y-m') !== $raw) {
            throw new InvalidArgumentException("Некорректное значение --reference-month: '{$raw}'.");
        }

        return $parsed->startOfMonth();
    }
}
