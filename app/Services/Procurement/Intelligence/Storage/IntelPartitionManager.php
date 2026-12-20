<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Storage;

use App\Repositories\Procurement\Intelligence\Storage\IntelPartitionRepository;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Управляет pre-allocation помесячных партиций (`epoch_month`) на `+3` месяца вперёд
 * и переводом GIN-индексов партиций старше 2 мес. в `fastupdate = off` для всех
 * партиционированных таблиц `intel_*` во внешней БД `agelto_intel` (S11 §2).
 */
final readonly class IntelPartitionManager
{
    public function __construct(
        private IntelPartitionRepository $repository = new IntelPartitionRepository,
    ) {}

    /**
     * @return array{
     *     tables: list<string>,
     *     created_partitions: list<string>,
     *     frozen_gin_indexes: list<string>
     * }
     */
    public function ensure(
        ?CarbonImmutable $referenceMonth = null,
        ?int $premakeMonths = null,
        ?int $ginFreezeAfterMonths = null,
    ): array {
        $premake = $this->resolveNonNegativeInt(
            $premakeMonths ?? config('intel.partitions.premake_months', 3),
            'intel.partitions.premake_months',
        );
        $freezeAfter = $this->resolveNonNegativeInt(
            $ginFreezeAfterMonths ?? config('intel.partitions.gin_freeze_after_months', 2),
            'intel.partitions.gin_freeze_after_months',
        );

        $baseMonth = ($referenceMonth ?? CarbonImmutable::now('UTC'))->utc()->startOfMonth();
        $freezeCutoff = $baseMonth->subMonthsNoOverflow($freezeAfter);

        $tables = $this->repository->discoverPartitionedTables();
        $createdPartitions = [];
        $frozenGinIndexes = [];

        foreach ($tables as $table) {
            for ($offset = -1; $offset <= $premake; $offset++) {
                $targetMonth = $baseMonth->addMonthsNoOverflow($offset);
                if ($this->repository->ensureMonthlyPartition($table, $targetMonth)) {
                    $createdPartitions[] = sprintf('%s_%s', $table, $targetMonth->format('Y_m'));
                }
            }

            foreach ($this->repository->freezeOldGinIndexes($table, $freezeCutoff) as $indexName) {
                $frozenGinIndexes[] = $indexName;
            }
        }

        return [
            'tables' => $tables,
            'created_partitions' => $createdPartitions,
            'frozen_gin_indexes' => $frozenGinIndexes,
        ];
    }

    private function resolveNonNegativeInt(mixed $value, string $key): int
    {
        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException("{$key} должен быть неотрицательным целым числом.");
        }

        return $value;
    }
}
