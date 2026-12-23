<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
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
