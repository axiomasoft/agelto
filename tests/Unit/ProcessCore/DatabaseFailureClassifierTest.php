<?php

declare(strict_types=1);

use App\Services\Procurement\Process\Infrastructure\DatabaseFailureClassifier;
use Illuminate\Database\QueryException;

function classifierSqlFailure(string $state, string $message): QueryException
{
    $previous = new PDOException("SQLSTATE[{$state}]: {$message}");
    $previous->errorInfo = [$state, 7, $message];

    return new QueryException('pgsql', 'select 1', [], $previous);
}

test('outages, timeouts and exhausted contention are transient', function (string $state, string $message): void {
    expect(DatabaseFailureClassifier::isTransient(classifierSqlFailure($state, $message)))->toBeTrue();
})->with([
    'connection failure' => ['08006', 'could not connect to server'],
    'too many connections' => ['53300', 'too many connections'],
    'admin shutdown' => ['57P01', 'terminating connection due to administrator command'],
    'statement timeout' => ['57014', 'canceling statement due to statement timeout'],
    'serialization failure' => ['40001', 'could not serialize access'],
    'deadlock' => ['40P01', 'deadlock detected'],
    'lock not available' => ['55P03', 'canceling statement due to lock timeout'],
    'lost connection as HY000' => ['HY000', 'General error: 7 server closed the connection unexpectedly'],
    'dead socket as HY000' => ['HY000', 'General error: 7 no connection to the server'],
]);

test('programming, constraint and unknown generic errors stay visible', function (string $state, string $message): void {
    expect(DatabaseFailureClassifier::isTransient(classifierSqlFailure($state, $message)))->toBeFalse();
})->with([
    'unique violation' => ['23505', 'duplicate key value violates unique constraint'],
    'check violation mentioning a lost connection' => ['23514', 'new row violates check constraint "Lost connection"'],
    'undefined column' => ['42703', 'column "x" does not exist'],
    'generic error' => ['HY000', 'General error: 1 unexpected'],
]);

test('non-PDO failures and malformed states are not transient', function (): void {
    $malformed = new PDOException('server closed the connection unexpectedly');

    expect(DatabaseFailureClassifier::isTransient(new RuntimeException('server closed the connection unexpectedly')))->toBeFalse()
        ->and(DatabaseFailureClassifier::isTransient($malformed))->toBeFalse();
});

test('only serialization, deadlock and lock timeout count as contention', function (): void {
    expect(DatabaseFailureClassifier::isContention(classifierSqlFailure('40P01', 'deadlock detected')))->toBeTrue()
        ->and(DatabaseFailureClassifier::isContention(classifierSqlFailure('40001', 'could not serialize access')))->toBeTrue()
        ->and(DatabaseFailureClassifier::isContention(classifierSqlFailure('55P03', 'lock timeout')))->toBeTrue()
        ->and(DatabaseFailureClassifier::isContention(classifierSqlFailure('08006', 'connection failure')))->toBeFalse()
        ->and(DatabaseFailureClassifier::isContention(new RuntimeException('deadlock detected')))->toBeFalse();
});

test('текст запроса с упоминанием обрыва связи не маскирует ошибку драйвера', function (): void {
    $driver = new PDOException('General error');
    $driver->errorInfo = ['HY000', 1, 'General error'];
    $failure = new QueryException('pgsql', 'select ?', ['Lost connection'], $driver);

    expect($failure->getMessage())->toContain('Lost connection')
        ->and(DatabaseFailureClassifier::isTransient($failure))->toBeFalse();
});
