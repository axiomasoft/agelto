<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

trait UnwrappedPartitionRetentionDatabase
{
    /** @var list<string> */
    protected array $connectionsToTransact = [];
}

uses(UnwrappedPartitionRetentionDatabase::class);

function restorePartmanExtensionForRetentionTests(): void
{
    Config::set('partitioning', require config_path('partitioning.php'));

    $installed = (bool) DB::selectOne("SELECT 1 AS installed FROM pg_extension WHERE extname = 'pg_partman'");
    if ($installed) {
        return;
    }

    /** @var object{up: callable} $migration */
    $migration = require database_path('migrations/2026_07_04_100047_setup_pg_partman.php');
    $migration->up();
}

test('final partition retention excludes retired logs and financial or domain facts', function () {
    $retentionTables = array_keys(config('partitioning.retention'));

    expect($retentionTables)->toEqualCanonicalizing([]);

    expect($retentionTables)->not->toContain('prc_events', 'prc_revisions');
});

test('«вечные» таблицы (eternal) не пересекаются с DROP-retention списком', function () {
    $eternal = config('partitioning.eternal');
    $retentionTables = array_keys(config('partitioning.retention'));

    expect(array_intersect($eternal, $retentionTables))->toBeEmpty();
    expect($eternal)->toContain('prc_events', 'prc_revisions');
});

test('миграция выставляет partman.part_config.retention для эфемерных таблиц и не трогает prc_revisions', function () {
    $rows = DB::select(<<<'SQL'
        SELECT parent_table, retention, retention_keep_table
        FROM partman.part_config
        ORDER BY parent_table
        SQL);

    $byTable = collect($rows)->keyBy(fn (object $row): string => $row->parent_table);

    foreach (config('partitioning.retention') as $table => $rule) {
        $row = $byTable->get('public.'.$table);

        expect($row)->not->toBeNull();
        expect($row->retention)->toBe($rule['months'].' months');
        expect((bool) $row->retention_keep_table)->toBe($rule['keep_table']);
    }

    $revisions = $byTable->get('public.prc_revisions');

    expect($revisions)->not->toBeNull();
    expect($revisions->retention)->toBeNull();

    $events = $byTable->get('public.prc_events');

    expect($events)->not->toBeNull();
    expect($events->retention)->toBeNull();
});

test('чистая установка регистрирует только используемые партиционированные таблицы', function () {
    $parents = DB::table('partman.part_config')->pluck('parent_table')->all();
    $configured = array_map(static fn (string $table): string => 'public.'.$table, array_keys(config('partitioning.tables')));

    expect($parents)->toEqualCanonicalizing($configured);
});

test('fallback-путь дропает партиции старше retention-окна, когда pg_partman недоступен', function () {
    $old = Carbon::now('UTC')->startOfMonth()->subMonths(8);
    $oldPartition = 'test_retention_probe_'.$old->format('Y_m');

    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_retention_probe (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        DB::statement(sprintf(
            "CREATE TABLE %s PARTITION OF test_retention_probe FOR VALUES FROM ('%s') TO ('%s')",
            $oldPartition,
            $old->toIso8601String(),
            $old->copy()->addMonthNoOverflow()->toIso8601String(),
        ));

        Config::set('partitioning.tables', ['test_retention_probe' => 'created_at']);
        Config::set('partitioning.premake', 1);
        Config::set('partitioning.retention', [
            'test_retention_probe' => ['months' => 6, 'keep_table' => false],
        ]);

        DB::statement('DROP EXTENSION IF EXISTS pg_partman CASCADE');

        expect(Artisan::call('partitions:maintain'))->toBe(0);

        $exists = DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition]);

        expect($exists->exists)->toBeFalse();
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_retention_probe CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
        restorePartmanExtensionForRetentionTests();
    }
});

test('fallback-путь НЕ дропает партиции таблицы вне retention-конфига', function () {
    $old = Carbon::now('UTC')->startOfMonth()->subMonths(20);
    $oldPartition = 'test_retention_keep_probe_'.$old->format('Y_m');

    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_retention_keep_probe (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        DB::statement(sprintf(
            "CREATE TABLE %s PARTITION OF test_retention_keep_probe FOR VALUES FROM ('%s') TO ('%s')",
            $oldPartition,
            $old->toIso8601String(),
            $old->copy()->addMonthNoOverflow()->toIso8601String(),
        ));

        Config::set('partitioning.tables', ['test_retention_keep_probe' => 'created_at']);
        Config::set('partitioning.premake', 1);
        Config::set('partitioning.retention', []);

        DB::statement('DROP EXTENSION IF EXISTS pg_partman CASCADE');

        expect(Artisan::call('partitions:maintain'))->toBe(0);

        $exists = DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition]);

        expect($exists->exists)->toBeTrue();
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_retention_keep_probe CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
        restorePartmanExtensionForRetentionTests();
    }
});

test('таблицы из partitioning.eternal НИКОГДА не отцепляются и не удаляются даже при заданном retention', function () {
    $oldDay = Carbon::now('UTC')->startOfDay()->subDays(10);
    $oldPartition = 'test_eternal_guard_probe_'.$oldDay->format('Y_m_d');

    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_eternal_guard_probe (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        DB::statement(sprintf(
            "CREATE TABLE %s PARTITION OF test_eternal_guard_probe FOR VALUES FROM ('%s') TO ('%s')",
            $oldPartition,
            $oldDay->toIso8601String(),
            $oldDay->copy()->addDay()->toIso8601String(),
        ));

        Config::set('partitioning.tables', [
            'test_eternal_guard_probe' => [
                'column' => 'created_at',
                'interval' => 'daily',
                'premake' => 4,
                'retention_days' => 1,
                'keep_table' => false,
            ],
        ]);
        Config::set('partitioning.eternal', [
            ...config('partitioning.eternal'),
            'test_eternal_guard_probe',
        ]);

        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeTrue()
            ->and(DB::scalar(
                'SELECT EXISTS (SELECT 1 FROM pg_inherits WHERE inhparent = to_regclass(?) AND inhrelid = to_regclass(?))',
                ['test_eternal_guard_probe', $oldPartition],
            ))->toBeTrue();
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_eternal_guard_probe CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
    }
});
