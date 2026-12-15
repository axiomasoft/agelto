<?php

declare(strict_types=1);

use App\Repositories\Database\MigrationSessionTimeoutRepository;
use Illuminate\Database\Events\MigrationFailed;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

afterEach(function (): void {
    DB::connection('pgsql')->statement('RESET lock_timeout');
    DB::connection('pgsql')->statement('RESET statement_timeout');
});

test('MigrationsStarted выставляет сессионные таймауты, SET LOCAL переопределяет их в транзакции, а MigrationsEnded сбрасывает', function (): void {
    config([
        'database.connections.pgsql.migration_lock_timeout' => '5s',
        'database.connections.pgsql.migration_statement_timeout' => '60s',
    ]);

    Event::dispatch(new MigrationsStarted('up'));

    expect(DB::scalar("SELECT current_setting('lock_timeout')"))->toBe('5s')
        ->and(DB::scalar("SELECT current_setting('statement_timeout')"))->toBe('1min');

    DB::transaction(function (): void {
        DB::statement("SET LOCAL statement_timeout = '120s'");
        expect(DB::scalar("SELECT current_setting('statement_timeout')"))->toBe('2min');
    });

    Event::dispatch(new MigrationsEnded('up'));

    expect(DB::scalar("SELECT current_setting('lock_timeout')"))->toBe('0')
        ->and(DB::scalar("SELECT current_setting('statement_timeout')"))->toBe('0');

    Event::dispatch(new MigrationsStarted('up'));
    expect(DB::scalar("SELECT current_setting('lock_timeout')"))->toBe('5s');

    Event::dispatch(new NoPendingMigrations('up'));
    expect(DB::scalar("SELECT current_setting('lock_timeout')"))->toBe('0')
        ->and(DB::scalar("SELECT current_setting('statement_timeout')"))->toBe('0');
});

test('валидация таймаутов миграций принимает 0 и единицы ms/s/min, но отклоняет неверный формат', function (): void {
    expect(MigrationSessionTimeoutRepository::validateTimeout('0', 'migration_lock_timeout'))->toBe('0')
        ->and(MigrationSessionTimeoutRepository::validateTimeout(0, 'migration_lock_timeout'))->toBe('0')
        ->and(MigrationSessionTimeoutRepository::validateTimeout('250ms', 'migration_lock_timeout'))->toBe('250ms')
        ->and(MigrationSessionTimeoutRepository::validateTimeout('5s', 'migration_lock_timeout'))->toBe('5s')
        ->and(MigrationSessionTimeoutRepository::validateTimeout('15min', 'migration_statement_timeout'))->toBe('15min');

    foreach (['', '-5s', '1h', '5s; DROP TABLE users', 123] as $invalid) {
        expect(fn (): string => MigrationSessionTimeoutRepository::validateTimeout($invalid, 'migration_lock_timeout'))
            ->toThrow(InvalidArgumentException::class);
    }

    config([
        'database.connections.pgsql.migration_lock_timeout' => '0',
        'database.connections.pgsql.migration_statement_timeout' => '0',
    ]);

    Event::dispatch(new MigrationsStarted('up'));
    expect(DB::scalar("SELECT current_setting('lock_timeout')"))->toBe('0')
        ->and(DB::scalar("SELECT current_setting('statement_timeout')"))->toBe('0');
});

test('миграция с lock_timeout падает с SQLSTATE 55P03 при занятой таблице вместо бесконечного ожидания', function (): void {
    config([
        'database.connections.pgsql.migration_lock_timeout' => '100ms',
        'database.connections.pgsql.migration_statement_timeout' => '60s',
    ]);

    $blocker = 'pgsql_migration_lock_holder';
    config(["database.connections.{$blocker}" => config('database.connections.pgsql')]);
    DB::purge($blocker);

    $blockerConnection = DB::connection($blocker);
    $blockerConnection->beginTransaction();
    $blockerConnection->statement('LOCK TABLE cache IN ACCESS EXCLUSIVE MODE');

    try {
        Event::dispatch(new MigrationsStarted('up'));

        $caught = null;
        try {
            DB::transaction(static function (): void {
                DB::statement('LOCK TABLE cache IN SHARE MODE');
            });
        } catch (QueryException $exception) {
            $caught = $exception;
            Event::dispatch(new MigrationFailed(new class extends Migration {}, 'up', 'lock_timeout_probe', $exception));
        }

        expect($caught)->toBeInstanceOf(QueryException::class)
            ->and($caught?->getCode())->toBe('55P03')
            ->and(DB::scalar("SELECT current_setting('lock_timeout')"))->toBe('0')
            ->and(DB::scalar("SELECT current_setting('statement_timeout')"))->toBe('0');
    } finally {
        $blockerConnection->rollBack();
        DB::disconnect($blocker);
    }
});
