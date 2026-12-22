<?php

declare(strict_types=1);

use App\Models\Procurement\ProcurementEvent;
use App\Models\Procurement\ProcurementRevision;
use App\Services\PartitionCoverage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('fresh schema has a continuous rolling historical and premake window for every configured partitioned table', function () {
    $coverage = app(PartitionCoverage::class);
    $history = [
        'prc_events' => 12,
        'prc_revisions' => 12,
        'prc_process_outbox' => 1,
        'prc_process_transitions' => 3,
        'prc_process_projection_receipts' => 7,
    ];
    $today = now('UTC')->startOfDay();
    foreach (config('partitioning.tables') as $table => $settings) {
        $daily = is_array($settings) && $settings['interval'] === 'daily';
        $premake = is_array($settings) ? $settings['premake'] : config('partitioning.premake');
        for ($offset = -$history[$table]; $offset <= $premake; $offset++) {
            $at = $daily
                ? $today->copy()->addDays($offset)
                : $today->copy()->startOfMonth()->addMonthsNoOverflow($offset);
            expect($coverage->hasCoverageFor($table, $at))->toBeTrue($table.' '.$at->toDateString());
        }
    }
});

test('покрытие добавляет отсутствующие месяцы и допускает повторный вызов', function () {
    DB::statement(<<<'SQL'
        CREATE TABLE test_partition_coverage_probe (
            id bigint GENERATED ALWAYS AS IDENTITY,
            created_at timestamptz NOT NULL,
            PRIMARY KEY (id, created_at)
        ) PARTITION BY RANGE (created_at)
        SQL);
    $start = Carbon::parse('2025-10-01 UTC');
    $end = Carbon::parse('2026-11-01 UTC');
    $coverage = app(PartitionCoverage::class);
    $coverage->ensure('test_partition_coverage_probe', $start, $end);
    $coverage->ensure('test_partition_coverage_probe', $start, $end);

    expect(partitionMonths('test_partition_coverage_probe'))
        ->toEqual(monthRange('test_partition_coverage_probe', $start, $end->copy()->subMonthNoOverflow()));
});

test('дневное покрытие создаёт партиции по суточным границам Y_m_d идемпотентно', function () {
    DB::statement(<<<'SQL'
        CREATE TABLE test_daily_coverage_probe (
            id bigint GENERATED ALWAYS AS IDENTITY,
            created_at timestamptz NOT NULL,
            PRIMARY KEY (id, created_at)
        ) PARTITION BY RANGE (created_at)
        SQL);

    Config::set('partitioning.tables', [
        'test_daily_coverage_probe' => [
            'column' => 'created_at',
            'interval' => '1 day',
            'premake' => 4,
        ],
    ]);

    $start = Carbon::parse('2026-08-01 UTC');
    $end = Carbon::parse('2026-08-06 UTC');
    $coverage = app(PartitionCoverage::class);
    $coverage->ensure('test_daily_coverage_probe', $start, $end);
    $coverage->ensure('test_daily_coverage_probe', $start, $end);

    expect(partitionDays('test_daily_coverage_probe'))->toEqual([
        'test_daily_coverage_probe_2026_08_01',
        'test_daily_coverage_probe_2026_08_02',
        'test_daily_coverage_probe_2026_08_03',
        'test_daily_coverage_probe_2026_08_04',
        'test_daily_coverage_probe_2026_08_05',
    ]);

    $coverage->ensureDays('test_daily_coverage_probe', [Carbon::parse('2026-08-07 15:30:00 UTC')]);

    expect($coverage->hasCoverageFor('test_daily_coverage_probe', Carbon::parse('2026-08-01 23:59:59 UTC')))->toBeTrue()
        ->and($coverage->hasCoverageFor('test_daily_coverage_probe', Carbon::parse('2026-08-07 12:00:00 UTC')))->toBeTrue()
        ->and($coverage->hasCoverageFor('test_daily_coverage_probe', Carbon::parse('2026-08-06 12:00:00 UTC')))->toBeFalse();
});

test('last historical month keeps domain events and revisions without legacy fetch schema', function () {
    $historicalMonth = now('UTC')->startOfMonth()->subMonthNoOverflow()->addDay();

    ProcurementEvent::factory()->create(['occurred_at' => $historicalMonth]);
    ProcurementRevision::factory()->create(['detected_at' => $historicalMonth]);

    expect(Schema::hasTable('prc_fetches'))->toBeFalse()
        ->and(DB::table('prc_events')->where('occurred_at', $historicalMonth)->count())->toBe(1)
        ->and(DB::table('prc_revisions')->where('detected_at', $historicalMonth)->count())->toBe(1);
});

test('все месяцы фиксированного корпуса 2025 принимают доменные события и переживают maintenance', function () {
    foreach (range(1, 12) as $month) {
        ProcurementEvent::factory()->create([
            'occurred_at' => Carbon::create(year: 2025, month: $month, day: 15, timezone: 'UTC'),
        ]);
    }

    expect(DB::table('prc_events')->count())->toBe(12)
        ->and(Artisan::call('partitions:maintain'))->toBe(0)
        ->and(DB::table('prc_events')->count())->toBe(12);

    foreach (range(1, 12) as $month) {
        expect(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [sprintf('prc_events_2025_%02d', $month)])->exists)->toBeTrue();
    }
});

function partitionMonths(string $table): array
{
    $rows = DB::select(
        'SELECT child.relname AS name FROM pg_inherits inheritance '
        .'JOIN pg_class child ON child.oid = inheritance.inhrelid '
        .'JOIN pg_class parent ON parent.oid = inheritance.inhparent '
        .'WHERE parent.relname = ? ORDER BY child.relname',
        [$table],
    );

    return collect($rows)
        ->map(fn (object $row): string => $row->name)
        ->filter(fn (string $name): bool => preg_match('/_(\d{4})_(\d{2})$/', $name) === 1)
        ->sort()
        ->values()
        ->all();
}

function partitionDays(string $table): array
{
    $rows = DB::select(
        'SELECT child.relname AS name FROM pg_inherits inheritance '
        .'JOIN pg_class child ON child.oid = inheritance.inhrelid '
        .'JOIN pg_class parent ON parent.oid = inheritance.inhparent '
        .'WHERE parent.relname = ? ORDER BY child.relname',
        [$table],
    );

    return collect($rows)
        ->map(fn (object $row): string => $row->name)
        ->filter(fn (string $name): bool => preg_match('/_(\d{4})_(\d{2})_(\d{2})$/', $name) === 1)
        ->sort()
        ->values()
        ->all();
}

function monthRange(string $table, Carbon $start, Carbon $end): array
{
    $months = [];

    while ($start->lte($end)) {
        $months[] = $table.'_'.$start->format('Y_m');
        $start = $start->copy()->addMonthNoOverflow();
    }

    return $months;
}
