<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * db:migration-sql feeds Squawk in CI preflight: it must print exactly what up() would run,
 * inside the transaction Laravel would open, and must never execute anything.
 */

function migrationSqlFixtureDir(): string
{
    return sys_get_temp_dir().'/migration-sql-'.getmypid();
}

function migrationSqlFixture(string $body): string
{
    if (! is_dir(migrationSqlFixtureDir())) {
        mkdir(migrationSqlFixtureDir());
    }
    $path = migrationSqlFixtureDir().'/'.bin2hex(random_bytes(6)).'.php';
    file_put_contents($path, "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;\n\n".$body);

    return $path;
}

afterEach(function (): void {
    array_map(unlink(...), glob(migrationSqlFixtureDir().'/*.php') ?: []);
    if (is_dir(migrationSqlFixtureDir())) {
        rmdir(migrationSqlFixtureDir());
    }
});

test('печатает SQL миграции в её транзакции, без чтений схемы и без выполнения', function (): void {
    $path = migrationSqlFixture(<<<'PHP'
return new class extends Migration
{
    public function up(): void
    {
        DB::select('select 1');
        Schema::create('migration_sql_probe', function (Blueprint $table): void {
            $table->id();
            $table->text('name');
        });
        DB::statement('CREATE INDEX migration_sql_probe_name_idx ON migration_sql_probe (name)');
    }
};
PHP);

    expect(Artisan::call('db:migration-sql', ['paths' => [$path]]))->toBe(0);
    $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => $line !== ''));

    expect($lines[0])->toBe('-- '.$path)
        ->and($lines[1])->toBe('BEGIN;')
        ->and($lines[2])->toStartWith('create table "migration_sql_probe"')->toEndWith(';')
        ->and($lines[3])->toBe('CREATE INDEX migration_sql_probe_name_idx ON migration_sql_probe (name);')
        ->and($lines[4])->toBe('COMMIT;')
        ->and($lines)->toHaveCount(5)
        ->and(implode("\n", $lines))->not->toContain('select 1');
});

test('миграция без транзакции печатается без BEGIN/COMMIT', function (): void {
    $path = migrationSqlFixture(<<<'PHP'
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('CREATE INDEX CONCURRENTLY migration_sql_probe_name_idx ON migration_sql_probe (name)');
    }
};
PHP);

    expect(Artisan::call('db:migration-sql', ['paths' => [$path]]))->toBe(0)
        ->and(Artisan::output())->toBe("-- {$path}\nCREATE INDEX CONCURRENTLY migration_sql_probe_name_idx ON migration_sql_probe (name);\n");
});

test('отклоняет отсутствующий файл и файл, который не возвращает миграцию', function (): void {
    $notMigration = migrationSqlFixture("return 42;\n");

    expect(Artisan::call('db:migration-sql', ['paths' => [migrationSqlFixtureDir().'/missing.php']]))->toBe(2)
        ->and(Artisan::call('db:migration-sql', ['paths' => [$notMigration]]))->toBe(2)
        ->and(Artisan::output())->toContain('must return an anonymous Migration instance');
});

test('начальные настройки Ops вставляются одним запросом без чтения сгенерированных id', function (): void {
    $path = database_path('migrations/2026_12_18_130100_create_ops_supervisor_settings.php');
    expect(Artisan::call('db:migration-sql', ['paths' => [$path]]))->toBe(0);
    $sql = Artisan::output();
    expect(substr_count($sql, 'insert into "prc_settings"'))->toBe(1)
        ->and(substr_count($sql, "'ops_supervisor'"))->toBe(10)
        ->and($sql)->toContain("'mode', '\"off\"'", "'disk_critical_pct', '90'")
        ->not->toContain('returning');
});

test('исключения при замене таблиц ограничены переносом имён и удалением проверенных источников', function (string $file, array $tables): void {
    $path = database_path('migrations/'.$file);
    expect(Artisan::call('db:migration-sql', ['paths' => [$path]]))->toBe(0);
    $sql = Artisan::output();
    expect($sql)->toContain("BEGIN;\nSET LOCAL lock_timeout = '5s';")
        ->and(trim($sql))->toEndWith('COMMIT;')
        ->and(substr_count($sql, 'DROP TABLE '))->toBe(count($tables))
        ->and($sql)->not->toContain('DROP CONSTRAINT', 'ON CONFLICT');
    foreach ($tables as $table) {
        expect($sql)->toContain("-- squawk-ignore renaming-table\nALTER TABLE {$table} RENAME TO {$table}_legacy;")
            ->toContain("CREATE TABLE {$table} (", "INSERT INTO {$table} (")
            ->toContain("-- squawk-ignore ban-drop-table\nDROP TABLE {$table}_legacy;")
            ->and(strpos($sql, "RAISE EXCEPTION 'Incomplete"))->toBeInt()->toBeLessThan(strpos($sql, "DROP TABLE {$table}_legacy;"));
    }
    foreach (explode("\n", $sql) as $i => $line) {
        if (str_starts_with($line, '-- squawk-ignore ')) {
            expect($line)->toBeIn(['-- squawk-ignore renaming-table', '-- squawk-ignore renaming-object', '-- squawk-ignore ban-drop-table']);
            if ($line === '-- squawk-ignore renaming-object') {
                expect(explode("\n", $sql)[$i + 1] ?? '')->toMatch('/^ALTER (INDEX|TABLE) .* RENAME (CONSTRAINT .* )?TO prc_process_\w+_legacy_\w+;$/');
            }
        }
    }
})->with([
    ['2026_12_21_110000_partition_prc_process_outbox.php', ['prc_process_outbox']],
    ['2026_12_21_150000_partition_transitions_and_receipts.php', ['prc_process_projection_receipts', 'prc_process_transitions']],
]);

test('сохраняет границы явной транзакции после конкурентной сборки индекса', function (): void {
    $path = migrationSqlFixture(<<<'PHP'
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('CREATE INDEX CONCURRENTLY sample_id ON sample (id)');
        DB::transaction(static function (): void {
            DB::statement('ALTER TABLE sample SET (fillfactor = 80)');
        });
    }
};
PHP);
    $connection = DB::connection();
    $events = $connection->getEventDispatcher();
    expect(Artisan::call('db:migration-sql', ['paths' => [$path]]))->toBe(0)
        ->and(Artisan::output())->toBe("-- {$path}\nCREATE INDEX CONCURRENTLY sample_id ON sample (id);\nBEGIN;\nALTER TABLE sample SET (fillfactor = 80);\nCOMMIT;\n")
        ->and($connection->getEventDispatcher())->toBe($events);
});
