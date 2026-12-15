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
    'in failed sql transaction on idle' => ['25P04', 'idle-in-transaction session timeout'],
    'admin shutdown' => ['57P01', 'terminating connection due to administrator command'],
    'crash shutdown' => ['57P02', 'terminating connection due to crash of another server process'],
    'cannot connect now' => ['57P03', 'the database system is starting up'],
    'statement timeout' => ['57014', 'canceling statement due to statement timeout'],
    'serialization failure' => ['40001', 'could not serialize access'],
    'deadlock' => ['40P01', 'deadlock detected'],
    'lock not available' => ['55P03', 'canceling statement due to lock timeout'],
    'lost connection as HY000' => ['HY000', 'General error: 7 server closed the connection unexpectedly'],
    'dead socket as HY000' => ['HY000', 'General error: 7 no connection to the server'],
]);

test('direct PDOException outages with HY000 or pdo_pgsql code=7 are transient', function (Closure $build): void {
    expect(DatabaseFailureClassifier::isTransient($build()))->toBeTrue();
})->with([
    'direct HY000 lost connection' => [function (): PDOException {
        $exception = new PDOException('General error: 7 server closed the connection unexpectedly');
        $exception->errorInfo = ['HY000', 7, 'server closed the connection unexpectedly'];

        return $exception;
    }],
    'errorInfo null with 5-char string code 08006' => [function (): PDOException {
        $exception = new PDOException('connection failure', 0);
        $exception->errorInfo = null;
        $ref = new ReflectionProperty($exception, 'code');
        $ref->setValue($exception, '08006');

        return $exception;
    }],
    'errorInfo null with code 7 and SQLSTATE[08006] message' => [function (): PDOException {
        $exception = new PDOException('SQLSTATE[08006] [7] timeout expired', 7);
        $exception->errorInfo = null;

        return $exception;
    }],
    'errorInfo null with code 7 and could not connect to server' => [function (): PDOException {
        $exception = new PDOException('Could not connect to server: No route to host', 7);
        $exception->errorInfo = null;

        return $exception;
    }],
    'errorInfo null with code 7 and connection refused' => [function (): PDOException {
        $exception = new PDOException('Connection refused while opening socket', 7);
        $exception->errorInfo = null;

        return $exception;
    }],
    'errorInfo[0] wins over message without SQLSTATE and non-zero errorInfo[1]' => [function (): PDOException {
        $exception = new PDOException('General error', 0);
        $exception->errorInfo = ['08006', '23505', 'General error'];

        return $exception;
    }],
    'QueryException wrapping code=7 SQLSTATE[08006]' => [function (): QueryException {
        $previous = new PDOException('SQLSTATE[08006] [7] timeout expired', 7);
        $previous->errorInfo = null;

        return new QueryException('pgsql', 'select 1', [], $previous);
    }],
]);

test('programming, constraint and unknown generic errors stay visible', function (string $state, string $message): void {
    expect(DatabaseFailureClassifier::isTransient(classifierSqlFailure($state, $message)))->toBeFalse();
})->with([
    'unique violation' => ['23505', 'duplicate key value violates unique constraint'],
    'check violation mentioning a lost connection' => ['23514', 'new row violates check constraint "Lost connection"'],
    'undefined column' => ['42703', 'column "x" does not exist'],
    'generic error' => ['HY000', 'General error: 1 unexpected'],
]);

test('non-PDO failures, malformed states and generic code=7 errors are not transient', function (): void {
    $malformed = new PDOException('server closed the connection unexpectedly');
    $genericCode7 = new PDOException('General error', 7);
    $genericCode7->errorInfo = null;
    $duplicateCode7 = new PDOException('duplicate key value violates unique constraint', 7);
    $duplicateCode7->errorInfo = null;
    $intFiveDigits = new PDOException('General error', 12345);
    $intFiveDigits->errorInfo = null;
    $queryWithoutPrevious = new QueryException('pgsql', 'select 1', [], new PDOException('General error'));
    $queryWithoutPrevious->errorInfo = ['HY000', 7, 'server closed the connection unexpectedly'];
    $prevProp = new ReflectionProperty(Exception::class, 'previous');
    $prevProp->setValue($queryWithoutPrevious, null);

    $nonPdo08006 = new class('SQLSTATE[08006]: could not connect to server') extends Exception
    {
        public function __construct(string $message)
        {
            parent::__construct($message);
            $this->code = '08006';
        }
    };
    $nonPdo40P01 = new class('deadlock detected') extends Exception
    {
        public function __construct(string $message)
        {
            parent::__construct($message);
            $this->code = '40P01';
        }
    };

    expect(DatabaseFailureClassifier::isTransient(new RuntimeException('server closed the connection unexpectedly')))->toBeFalse()
        ->and(DatabaseFailureClassifier::isTransient($malformed))->toBeTrue()
        ->and(DatabaseFailureClassifier::isTransient($genericCode7))->toBeFalse()
        ->and(DatabaseFailureClassifier::isTransient($duplicateCode7))->toBeFalse()
        ->and(DatabaseFailureClassifier::isTransient($intFiveDigits))->toBeFalse()
        ->and(DatabaseFailureClassifier::isTransient($queryWithoutPrevious))->toBeFalse()
        ->and(DatabaseFailureClassifier::isTransient($nonPdo08006))->toBeFalse()
        ->and(DatabaseFailureClassifier::isContention($nonPdo40P01))->toBeFalse();
});

test('only serialization, deadlock and lock timeout count as contention', function (): void {
    $code7Deadlock = new PDOException('SQLSTATE[40P01]: deadlock detected', 7);
    $code7Deadlock->errorInfo = null;

    expect(DatabaseFailureClassifier::isContention(classifierSqlFailure('40P01', 'deadlock detected')))->toBeTrue()
        ->and(DatabaseFailureClassifier::isContention(classifierSqlFailure('40001', 'could not serialize access')))->toBeTrue()
        ->and(DatabaseFailureClassifier::isContention(classifierSqlFailure('55P03', 'lock timeout')))->toBeTrue()
        ->and(DatabaseFailureClassifier::isContention($code7Deadlock))->toBeTrue()
        ->and(DatabaseFailureClassifier::isContention(classifierSqlFailure('08006', 'connection failure')))->toBeFalse()
        ->and(DatabaseFailureClassifier::isContention(new RuntimeException('deadlock detected')))->toBeFalse();
});

test('текст запроса с упоминанием обрыва связи или SQLSTATE не маскирует ошибку драйвера', function (): void {
    $driver = new PDOException('General error', 7);
    $driver->errorInfo = null;
    $failure = new QueryException('pgsql', 'select ?, ?', ['Lost connection', 'SQLSTATE[08006]: could not connect to server'], $driver);

    $errorInfoOneTransient = new PDOException('duplicate key', 0);
    $errorInfoOneTransient->errorInfo = ['23505', '08006', 'duplicate key'];

    expect($failure->getMessage())->toContain('Lost connection')
        ->and(DatabaseFailureClassifier::isTransient($failure))->toBeFalse()
        ->and(DatabaseFailureClassifier::isTransient($errorInfoOneTransient))->toBeFalse();
});
