<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\Postgres\FixtureTables;
use Tests\Support\Postgres\TestDatabaseBaseline;
use Tests\Support\WithoutTestTransaction;

// Like the Proxyma package replay: no wrapping transaction, every write is committed at once.
uses(WithoutTestTransaction::class);

test('тест без обёртывающей транзакции коммитит строки сразу', function () {
    expect(DB::transactionLevel())->toBe(0);
    DB::table('cache')->insert(['key' => 'wrapperless-probe', 'value' => 'committed', 'expiration' => 1]);

    expect(DB::table('cache')->where('key', 'wrapperless-probe')->exists())->toBeTrue();
});

test('следующий тест не наследует строки теста без обёртывающей транзакции', function () {
    expect(DB::table('cache')->where('key', 'wrapperless-probe')->exists())->toBeFalse();
});

test('изменение схемы без новых строк требует восстановления базы', function () {
    expect(DB::transactionLevel())->toBe(0);
    DB::statement('CREATE TABLE wrapperless_schema_probe (id bigint PRIMARY KEY)');

    expect(TestDatabaseBaseline::isPristine(DB::connection()))->toBeFalse();
});

test('следующий тест получает исходную схему после committed DDL без строк', function () {
    expect(DB::getSchemaBuilder()->hasTable('wrapperless_schema_probe'))->toBeFalse()
        ->and(TestDatabaseBaseline::restore(DB::connection()))->toBeTrue();
});

test('очистка пустых таблиц сохраняет файлы, но замечает строки в секции зависимой таблицы', function () {
    DB::statement('CREATE TABLE fixture_parent (id int PRIMARY KEY)');
    try {
        DB::statement('CREATE TABLE fixture_child (id int, parent_id int REFERENCES fixture_parent) PARTITION BY RANGE (id)');
        DB::statement('CREATE TABLE fixture_leaf PARTITION OF fixture_child DEFAULT');
        $file = static fn () => DB::scalar("SELECT pg_relation_filenode('fixture_parent')");
        $before = $file();
        FixtureTables::truncateCascade(['fixture_parent']);
        expect($file())->toBe($before);

        DB::table('fixture_leaf')->insert(['id' => 1, 'parent_id' => null]);
        FixtureTables::truncateCascade(['fixture_parent']);
        expect($file())->not->toBe($before)
            ->and(DB::table('fixture_leaf')->count())->toBe(0);
    } finally {
        DB::statement('DROP TABLE IF EXISTS fixture_child, fixture_parent');
    }
});

test('очистка вызывает триггер TRUNCATE даже на пустой таблице', function () {
    DB::statement('CREATE TABLE fixture_truncate (id int)');
    try {
        DB::statement(<<<'SQL'
            CREATE FUNCTION fixture_truncated() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO fixture_truncate VALUES (1);
                RETURN NULL;
            END $$
            SQL);
        DB::statement('CREATE TRIGGER fixture_truncate_hook AFTER TRUNCATE ON fixture_truncate EXECUTE FUNCTION fixture_truncated()');

        FixtureTables::truncateCascade(['fixture_truncate']);
        expect(DB::table('fixture_truncate')->count())->toBe(1);
    } finally {
        DB::statement('DROP TABLE fixture_truncate');
        DB::statement('DROP FUNCTION IF EXISTS fixture_truncated()');
    }
});

test('очистка повторно сверяет данные после получения блокировки', function () {
    DB::statement('CREATE TABLE fixture_race (id int)');
    try {
        $committed = false;
        DB::beforeExecuting(static function (string $sql) use (&$committed): void {
            if (! $committed && str_starts_with($sql, 'LOCK TABLE ') && str_contains($sql, 'fixture_race')) {
                $child = ConcurrentTransactions::execute(<<<'WORKER'
                    return ['written' => \Illuminate\Support\Facades\DB::table('fixture_race')->insert(['id' => 1])];
                    WORKER);
                $committed = $child['written'];
            }
        });

        FixtureTables::truncateCascade(['fixture_race']);
        expect($committed)->toBeTrue()
            ->and(DB::table('fixture_race')->count())->toBe(0);
    } finally {
        DB::statement('DROP TABLE fixture_race');
    }
});
