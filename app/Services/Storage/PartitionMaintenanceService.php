<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Telemetry\LogChannel;
use App\Repositories\Storage\PartitionRepository;
use App\Services\PartitionCoverage;
use Illuminate\Support\Carbon;
use RuntimeException;

final readonly class PartitionMaintenanceService
{
    public const string ADVISORY_LOCK_KEY = 'agelto:partitions:maintain';

    public function __construct(
        private ?PartitionRepository $repository = null,
        private ?PartitionCoverage $coverage = null,
    ) {}

    public function acquireAdvisoryLock(): bool
    {
        return $this->repository()->tryAdvisoryLock(self::ADVISORY_LOCK_KEY);
    }

    public function releaseAdvisoryLock(): void
    {
        $this->repository()->releaseAdvisoryLock(self::ADVISORY_LOCK_KEY);
    }

    /**
     * @return bool true when maintained via pg_partman, false when maintained via SQL fallback
     */
    public function maintain(): bool
    {
        $tables = $this->partitionedTables();

        if ($this->repository()->isPgPartmanAvailable()) {
            foreach ($tables as $table => $spec) {
                $this->maintainPartmanTable($table, $spec);
            }

            return true;
        }

        foreach ($tables as $table => $spec) {
            $this->maintainFallback($table, $spec);
        }

        return false;
    }

    private function maintainPartmanTable(string $table, mixed $spec): void
    {
        $partmanParent = $this->partmanParentName($table);
        $partmanConfig = $this->repository()->partmanConfig($partmanParent);

        if ($partmanConfig !== null) {
            $this->repository()->runPartmanMaintenance($partmanParent);
            $this->ensureTableCoverage($table, $spec);

            // Если авто-retention в pg_partman выключен (например, таблицы с pre-DROP hook / DETACH CONCURRENTLY),
            // выполняем безопасное снятие просроченных партиций вне транзакции.
            if ($partmanConfig->retention === null) {
                $this->detachAndDropExpired($table, $spec);
                $this->ensureTableCoverage($table, $spec);
            }

            return;
        }

        $this->maintainFallback($table, $spec);
    }

    private function partmanParentName(string $table): string
    {
        $parent = $this->repository()->resolveParentTable($table);
        if ($parent !== null) {
            return $parent->schema_name.'.'.$parent->table_name;
        }

        return str_contains($table, '.') ? $table : 'public.'.$table;
    }

    private function maintainFallback(string $table, mixed $spec): void
    {
        $this->ensureTableCoverage($table, $spec);
        $this->detachAndDropExpired($table, $spec);
        $this->ensureTableCoverage($table, $spec);
    }

    /**
     * Безопасное снятие просроченных партиций:
     * 1) защита eternal-таблиц;
     * 2) короткая TX для OID-проверки родителя и снимка дочерних партиций;
     * 3) строго вне TX: PartitionPreDropHook -> ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY -> DROP TABLE IF EXISTS;
     * 4) идемпотентный подбор уже detached-партиций от прерванного прогона.
     */
    private function detachAndDropExpired(string $table, mixed $spec): void
    {
        if ($this->isEternal($table)) {
            return;
        }

        $rule = $this->resolveRetentionRule($table, $spec);
        if ($rule === null || $rule['keep_table']) {
            return;
        }

        $cutoff = $this->computeCutoff($rule);
        $interval = PartitionCoverage::tableInterval($table, $spec);
        $hook = $this->resolvePreDropHook($table, $spec, $rule['pre_drop_hook']);

        $snapshot = $this->repository()->listAttachedPartitionsLocked($table);
        if ($snapshot === null) {
            return;
        }

        $parentQualified = $snapshot['parent_schema'].'.'.$snapshot['parent_name'];

        foreach ($snapshot['partitions'] as $partition) {
            $bounds = $partition['bounds'];
            if ($bounds === 'DEFAULT'
                || preg_match("/FROM \\('([^']+)'\\) TO \\('([^']+)'\\)/", $bounds, $groups) !== 1) {
                continue;
            }

            $lower = Carbon::parse($groups[1])->utc();
            $upper = Carbon::parse($groups[2])->utc();

            if ($upper->gt($cutoff)) {
                continue;
            }

            $childQualified = $partition['child_schema'].'.'.$partition['child_name'];

            if ($hook !== null) {
                $verdict = $hook->verifyAndPrepareBeforeDetach(
                    parentTable: $table,
                    partitionName: $childQualified,
                    from: $lower->toDateTimeImmutable(),
                    to: $upper->toDateTimeImmutable(),
                );

                if ($verdict->isBlocked()) {
                    LogChannel::Storage->warning('Снятие партиции заблокировано pre-DROP хуком.', [
                        'parent_table' => $table,
                        'partition' => $childQualified,
                        'reason' => $verdict->reason,
                    ]);

                    continue;
                }
            }

            $this->repository()->detachPartitionConcurrently($parentQualified, $childQualified);
            $this->repository()->dropDetachedPartition($childQualified);
        }

        $orphans = $this->repository()->findDetachedExpiredPartitions(
            parentSchema: $snapshot['parent_schema'],
            parentName: $snapshot['parent_name'],
            interval: $interval,
            cutoff: $cutoff,
        );

        foreach ($orphans as $orphan) {
            if ($hook !== null) {
                $verdict = $hook->verifyAndPrepareBeforeDetach(
                    parentTable: $table,
                    partitionName: $orphan['qualified'],
                    from: $orphan['from'],
                    to: $orphan['to'],
                );

                if ($verdict->isBlocked()) {
                    LogChannel::Storage->warning('Удаление отцепленной партиции заблокировано pre-DROP хуком.', [
                        'parent_table' => $table,
                        'partition' => $orphan['qualified'],
                        'reason' => $verdict->reason,
                    ]);

                    continue;
                }
            }

            $this->repository()->dropDetachedPartition($orphan['qualified']);
        }
    }

    private function ensureTableCoverage(string $table, mixed $spec): void
    {
        $interval = PartitionCoverage::tableInterval($table, $spec);
        $premake = PartitionCoverage::tablePremake($table, $spec);

        if ($interval === PartitionCoverage::INTERVAL_DAILY) {
            $start = Carbon::now('UTC')->startOfDay();
            $to = $start->copy()->addDays($premake + 1);
        } else {
            $start = Carbon::now('UTC')->startOfMonth();
            $to = $start->copy()->addMonthsNoOverflow($premake + 1);
        }

        $this->coverage()->ensure(
            table: $table,
            from: $start,
            to: $to,
            interval: $interval,
        );
    }

    /** @return array<string, mixed> */
    private function partitionedTables(): array
    {
        $tables = config('partitioning.tables');

        if (! is_array($tables)) {
            throw new RuntimeException('partitioning.tables должен быть массивом.');
        }

        $result = [];

        foreach ($tables as $table => $spec) {
            if (! is_string($table) || preg_match(PartitionRepository::TABLE_IDENTIFIER_PATTERN, $table) !== 1) {
                throw new RuntimeException('partitioning.tables содержит невалидное имя таблицы.');
            }

            PartitionCoverage::tableColumn($table, $spec);
            PartitionCoverage::tableInterval($table, $spec);

            $result[$table] = $spec;
        }

        return $result;
    }

    private function isEternal(string $table): bool
    {
        $eternal = config('partitioning.eternal');
        if (! is_array($eternal)) {
            return false;
        }

        $unqualified = str_contains($table, '.') ? substr($table, (int) strrpos($table, '.') + 1) : $table;

        return in_array($table, $eternal, true) || in_array($unqualified, $eternal, true);
    }

    /**
     * @return array{unit: 'hours'|'days'|'months', value: int, keep_table: bool, pre_drop_hook: mixed}|null
     */
    private function resolveRetentionRule(string $table, mixed $spec): ?array
    {
        if (is_array($spec)) {
            if (array_key_exists('retention', $spec) && $spec['retention'] !== null) {
                return $this->parseRetentionArray($table, $spec['retention'], requireExplicitKeepTable: false);
            }

            $hasInline = array_key_exists('retention_days', $spec)
                || array_key_exists('retention_months', $spec)
                || array_key_exists('retention_hours', $spec);

            if ($hasInline) {
                $keepTable = $spec['keep_table'] ?? false;
                if (! is_bool($keepTable)) {
                    throw new RuntimeException("partitioning.tables.{$table}.keep_table должен быть булевым значением.");
                }

                if (array_key_exists('retention_hours', $spec) && $spec['retention_hours'] !== null) {
                    return [
                        'unit' => 'hours',
                        'value' => $this->nonNegativeInt($spec['retention_hours'], "partitioning.tables.{$table}.retention_hours"),
                        'keep_table' => $keepTable,
                        'pre_drop_hook' => $spec['pre_drop_hook'] ?? null,
                    ];
                }

                if (array_key_exists('retention_days', $spec) && $spec['retention_days'] !== null) {
                    return [
                        'unit' => 'days',
                        'value' => $this->nonNegativeInt($spec['retention_days'], "partitioning.tables.{$table}.retention_days"),
                        'keep_table' => $keepTable,
                        'pre_drop_hook' => $spec['pre_drop_hook'] ?? null,
                    ];
                }

                return [
                    'unit' => 'months',
                    'value' => $this->nonNegativeInt($spec['retention_months'] ?? null, "partitioning.tables.{$table}.retention_months"),
                    'keep_table' => $keepTable,
                    'pre_drop_hook' => $spec['pre_drop_hook'] ?? null,
                ];
            }
        }

        $retentionMap = config('partitioning.retention');
        $rule = is_array($retentionMap) ? ($retentionMap[$table] ?? null) : null;

        if ($rule === null) {
            return null;
        }

        return $this->parseRetentionArray($table, $rule, requireExplicitKeepTable: true);
    }

    /**
     * @return array{unit: 'hours'|'days'|'months', value: int, keep_table: bool, pre_drop_hook: mixed}
     */
    private function parseRetentionArray(string $table, mixed $rule, bool $requireExplicitKeepTable): array
    {
        if (! is_array($rule)) {
            throw new RuntimeException("partitioning.retention.{$table} содержит невалидное правило.");
        }

        $keepTable = $rule['keep_table'] ?? ($requireExplicitKeepTable ? null : false);
        if (! is_bool($keepTable)) {
            throw new RuntimeException("partitioning.retention.{$table} содержит невалидное правило.");
        }

        if (array_key_exists('hours', $rule) && $rule['hours'] !== null) {
            return [
                'unit' => 'hours',
                'value' => $this->nonNegativeInt($rule['hours'], "partitioning.retention.{$table}.hours"),
                'keep_table' => $keepTable,
                'pre_drop_hook' => $rule['pre_drop_hook'] ?? null,
            ];
        }

        if (array_key_exists('days', $rule) && $rule['days'] !== null) {
            return [
                'unit' => 'days',
                'value' => $this->nonNegativeInt($rule['days'], "partitioning.retention.{$table}.days"),
                'keep_table' => $keepTable,
                'pre_drop_hook' => $rule['pre_drop_hook'] ?? null,
            ];
        }

        return [
            'unit' => 'months',
            'value' => $this->nonNegativeInt($rule['months'] ?? null, "partitioning.retention.{$table}.months"),
            'keep_table' => $keepTable,
            'pre_drop_hook' => $rule['pre_drop_hook'] ?? null,
        ];
    }

    /**
     * @param  array{unit: 'hours'|'days'|'months', value: int, keep_table: bool, pre_drop_hook: mixed}  $rule
     */
    private function computeCutoff(array $rule): Carbon
    {
        return match ($rule['unit']) {
            'hours' => Carbon::now('UTC')->subHours($rule['value']),
            'days' => Carbon::now('UTC')->startOfDay()->subDays($rule['value']),
            'months' => Carbon::now('UTC')->startOfMonth()->subMonths($rule['value']),
        };
    }

    private function resolvePreDropHook(string $table, mixed $spec, mixed $ruleHook): ?PartitionPreDropHook
    {
        $configured = is_array($spec) && array_key_exists('pre_drop_hook', $spec) && $spec['pre_drop_hook'] !== null
            ? $spec['pre_drop_hook']
            : $ruleHook;

        if ($configured === null) {
            return null;
        }

        if ($configured instanceof PartitionPreDropHook) {
            return $configured;
        }

        if (is_string($configured) && $configured !== '') {
            $instance = app($configured);
            if ($instance instanceof PartitionPreDropHook) {
                return $instance;
            }
        }

        throw new RuntimeException("pre_drop_hook для {$table} должен реализовывать ".PartitionPreDropHook::class.'.');
    }

    private function nonNegativeInt(mixed $value, string $key): int
    {
        if (! is_int($value) || $value < 0) {
            throw new RuntimeException("{$key} должен быть неотрицательным целым числом.");
        }

        return $value;
    }

    private function repository(): PartitionRepository
    {
        return $this->repository ?? new PartitionRepository;
    }

    private function coverage(): PartitionCoverage
    {
        return $this->coverage ?? app(PartitionCoverage::class);
    }
}
