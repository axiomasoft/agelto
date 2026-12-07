<?php

declare(strict_types=1);

use Illuminate\Support\Facades\ParallelTesting;
use Tests\Support\TestEnvironmentGuard;

test('bootstrap страж пропускает только exact agelto_test', function () {
    config(['database.connections.pgsql.database' => 'agelto_test']);

    TestEnvironmentGuard::assertBootstrapTestDatabase($this->app);
})->throwsNoExceptions();

test('страж изоляции аварийно прерывает прогон на не-тестовой БД', function () {
    config(['database.connections.pgsql.database' => 'agelto']);

    TestEnvironmentGuard::assertBootstrapTestDatabase($this->app);
})->throws(RuntimeException::class, 'ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА');

test('parallel страж принимает только exact Laravel DB активного token', function () {
    config(['database.connections.pgsql.database' => 'agelto_test_test_2']);

    TestEnvironmentGuard::assertParallelTestDatabase(
        app: $this->app,
        database: 'agelto_test_test_2',
        token: '2',
    );
})->throwsNoExceptions();

test('parallel страж не принимает DB другого token', function () {
    config(['database.connections.pgsql.database' => 'agelto_test_test_1']);

    TestEnvironmentGuard::assertParallelTestDatabase(
        app: $this->app,
        database: 'agelto_test_test_1',
        token: '2',
    );
})->throws(RuntimeException::class, 'Laravel parallel worker выбрал неверную БД');

test('active guard принимает serial agelto_test и matching parallel DB, отвергая чужую БД', function () {
    $currentDb = config('database.connections.pgsql.database');
    TestEnvironmentGuard::assertActiveTestDatabase($this->app);

    ParallelTesting::partialMock()->shouldReceive('token')->andReturn('7');
    config(['database.connections.pgsql.database' => 'agelto_test_test_7']);
    TestEnvironmentGuard::assertActiveTestDatabase($this->app);

    config(['database.connections.pgsql.database' => $currentDb]);
})->throwsNoExceptions();

test('active guard отвергает несовпадающий parallel token DB', function () {
    ParallelTesting::partialMock()->shouldReceive('token')->andReturn('7');
    config(['database.connections.pgsql.database' => 'agelto_test_test_8']);

    TestEnvironmentGuard::assertActiveTestDatabase($this->app);
})->throws(RuntimeException::class, 'Laravel parallel worker выбрал неверную БД');
