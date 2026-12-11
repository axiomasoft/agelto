<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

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
