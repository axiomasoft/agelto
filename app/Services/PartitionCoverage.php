<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\Storage\PartitionRepository;
use Illuminate\Support\Carbon;
use RuntimeException;

/** Coverage is derived from PostgreSQL bounds, independent of partman naming. */
final readonly class PartitionCoverage
{
    public const string INTERVAL_DAILY = 'daily';

    public const string INTERVAL_MONTHLY = 'monthly';

    public const int DEFAULT_DAILY_PREMAKE = 4;

    public function __construct(
        private ?PartitionRepository $repository = null,
    ) {}

    public static function normalizeInterval(mixed $value, string $key): string
    {
        if (! is_string($value)) {
            throw new RuntimeException("{$key} должен быть строкой ('daily', '1 day', 'monthly' или '1 month').");
        }

        return match (strtolower(trim($value))) {
            'daily', '1 day', '1 days' => self::INTERVAL_DAILY,
            'monthly', '1 month', '1 months' => self::INTERVAL_MONTHLY,
            default => throw new RuntimeException("{$key} содержит неподдерживаемый интервал партиционирования: {$value}."),
        };
    }

    public static function tableInterval(string $table, mixed $spec = null): string
    {
        if ($spec === null) {
            $tables = config('partitioning.tables', []);
            if (is_array($tables) && array_key_exists($table, $tables)) {
                $spec = $tables[$table];
            }
        }

        if (is_array($spec) && array_key_exists('interval', $spec) && $spec['interval'] !== null) {
            return self::normalizeInterval($spec['interval'], "partitioning.tables.{$table}.interval");
        }

        $defaultInterval = config('partitioning.interval', '1 month');

        return self::normalizeInterval($defaultInterval, 'partitioning.interval');
    }

    public static function tableColumn(string $table, mixed $spec): string
    {
        if (is_string($spec) && $spec !== '') {
            return $spec;
        }

        if (is_array($spec) && is_string($spec['column'] ?? null) && $spec['column'] !== '') {
            return $spec['column'];
        }

        throw new RuntimeException("partitioning.tables.{$table} должен задавать имя колонки партиционирования.");
    }

    public static function tablePremake(string $table, mixed $spec = null): int
    {
        $interval = self::tableInterval($table, $spec);

        if (is_array($spec) && array_key_exists('premake', $spec) && $spec['premake'] !== null) {
            $value = $spec['premake'];
            if (! is_int($value) || $value < 0) {
                throw new RuntimeException("partitioning.tables.{$table}.premake должен быть неотрицательным целым числом.");
            }

            return $value;
        }

        $globalPremake = config('partitioning.premake');
        if (! is_int($globalPremake) || $globalPremake < 0) {
            throw new RuntimeException('partitioning.premake должен быть неотрицательным целым числом.');
        }

        return $interval === self::INTERVAL_DAILY
            ? max(self::DEFAULT_DAILY_PREMAKE, $globalPremake)
            : $globalPremake;
    }

    /** @param list<Carbon> $dates */
    public function ensureMonths(string $table, array $dates): void
    {
        $months = [];
        foreach ($dates as $date) {
            $month = $date->copy()->utc()->startOfMonth();
            $months[$month->format('Y_m')] = $month;
        }

        foreach ($months as $key => $month) {
            if (! $this->repository()->isPartitionAttached($table, $table.'_'.$key)) {
                $this->ensure(
                    table: $table,
                    from: $month,
                    to: $month->copy()->addMonthNoOverflow(),
                    interval: self::INTERVAL_MONTHLY,
                );
            }
        }
    }

    /** @param list<Carbon> $dates */
    public function ensureDays(string $table, array $dates): void
    {
        $days = [];
        foreach ($dates as $date) {
            $day = $date->copy()->utc()->startOfDay();
            $days[$day->format('Y_m_d')] = $day;
        }

        foreach ($days as $key => $day) {
            if (! $this->repository()->isPartitionAttached($table, $table.'_'.$key)) {
                $this->ensure(
                    table: $table,
                    from: $day,
                    to: $day->copy()->addDay(),
                    interval: self::INTERVAL_DAILY,
                );
            }
        }
    }

    public function ensure(string $table, Carbon $from, Carbon $to, ?string $interval = null): void
    {
        $resolvedInterval = $interval !== null
            ? self::normalizeInterval($interval, 'interval')
            : self::tableInterval($table);

        $this->repository()->withLockedParentBounds($table, function (array $boundExpressions) use ($table, $from, $to, $resolvedInterval): void {
            $intervals = [];
            foreach ($boundExpressions as $bounds) {
                if ($bounds === 'DEFAULT') {
                    continue;
                }
                if (preg_match("/FROM \\('([^']+)'\\) TO \\('([^']+)'\\)/", $bounds, $match) !== 1) {
                    throw new RuntimeException("Unsupported partition bounds for {$table}.");
                }
                $intervals[] = [Carbon::parse($match[1])->utc(), Carbon::parse($match[2])->utc()];
            }
            usort($intervals, static fn (array $a, array $b): int => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());
            $cursor = $from->copy()->utc();
            $toUtc = $to->copy()->utc();
            foreach ($intervals as [$lower, $upper]) {
                if ($upper->lte($cursor) || $lower->gte($toUtc)) {
                    continue;
                }
                if ($lower->gt($cursor)) {
                    $this->createGap(table: $table, from: $cursor, to: $lower, interval: $resolvedInterval);
                }
                $cursor = $upper->copy();
            }
            if ($cursor->lt($toUtc)) {
                $this->createGap(table: $table, from: $cursor, to: $toUtc, interval: $resolvedInterval);
            }
        });
    }

    public function hasCoverageFor(string $table, Carbon $date): bool
    {
        $dateUtc = $date->copy()->utc();
        foreach ($this->repository()->attachedPartitionBounds($table) as $bounds) {
            if ($bounds === 'DEFAULT') {
                continue;
            }
            if (preg_match("/FROM \\('([^']+)'\\) TO \\('([^']+)'\\)/", $bounds, $match) !== 1) {
                throw new RuntimeException("Unsupported partition bounds for {$table}.");
            }
            if (Carbon::parse($match[1])->utc()->lte($dateUtc) && $dateUtc->lt(Carbon::parse($match[2])->utc())) {
                return true;
            }
        }

        return false;
    }

    private function createGap(string $table, Carbon $from, Carbon $to, string $interval): void
    {
        // Split on day or month boundaries for retention. A partial window uses a deterministic suffix.
        while ($from->lt($to)) {
            if ($interval === self::INTERVAL_DAILY) {
                $end = $from->copy()->startOfDay()->addDay();
                if ($end->gt($to)) {
                    $end = $to->copy();
                }
                $suffix = $from->isStartOfDay() && $end->equalTo($from->copy()->addDay())
                    ? $from->format('Y_m_d')
                    : 'r_'.substr(hash('sha256', $from->toIso8601String().$end->toIso8601String()), 0, 12);
            } else {
                $end = $from->copy()->startOfMonth()->addMonth();
                if ($end->gt($to)) {
                    $end = $to->copy();
                }
                $suffix = $from->isStartOfDay() && $from->day === 1 && $end->equalTo($from->copy()->addMonthNoOverflow())
                    ? $from->format('Y_m')
                    : 'r_'.substr(hash('sha256', $from->toIso8601String().$end->toIso8601String()), 0, 12);
            }

            $this->repository()->createPartitionRange(
                parentTable: $table,
                partitionName: $table.'_'.$suffix,
                fromIso: $from->toIso8601String(),
                toIso: $end->toIso8601String(),
            );
            $from = $end;
        }
    }

    private function repository(): PartitionRepository
    {
        return $this->repository ?? new PartitionRepository;
    }
}
