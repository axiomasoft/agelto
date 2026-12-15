<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Infrastructure;

use App\Repositories\Procurement\Process\Infrastructure\ProcessTransactionTimeoutRepository;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Единственная обёртка Process tx: READ COMMITTED, lock_timeout 2s,
 * statement_timeout 5s; до 3 попыток только на 40P01/40001/55P03 с jitter 20–200 ms. Повторяется
 * лишь SQL closure: event/message IDs создаёт caller до run, сети и handler внутри нет.
 * Вложенный вызов (уже открытая tx caller) не повторяется: решение о retry принадлежит владельцу
 * внешней транзакции, а исходные таймауты внешней транзакции восстанавливаются после savepoint.
 * Constraint/schema/programming SQL errors не маскируются.
 */
final readonly class ProcessTransaction
{
    public function __construct(
        private ProcessTransactionTimeoutRepository $timeouts = new ProcessTransactionTimeoutRepository,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function run(Closure $operation, int $maxAttempts = 3): mixed
    {
        return $this->execute($operation, $maxAttempts, readOnlyRepeatableRead: false);
    }

    /**
     * Read-only REPEATABLE READ snapshot transaction без row locks: в outermost tx выставляет
     * `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY` до первого запроса.
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function runReadOnlyRepeatableRead(Closure $operation, int $maxAttempts = 3): mixed
    {
        return $this->execute($operation, $maxAttempts, readOnlyRepeatableRead: true);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    private function execute(Closure $operation, int $maxAttempts, bool $readOnlyRepeatableRead): mixed
    {
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('Process transaction needs at least one attempt.');
        }
        $nested = DB::connection()->transactionLevel() > 0;
        $timeouts = $this->timeouts;
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(static function () use ($operation, $nested, $readOnlyRepeatableRead, $timeouts): mixed {
                    $saved = $nested ? $timeouts->readLocalTimeouts() : null;
                    if ($readOnlyRepeatableRead && ! $nested) {
                        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                    }
                    DB::statement("SET LOCAL lock_timeout = '2s'");
                    DB::statement("SET LOCAL statement_timeout = '5s'");

                    $result = $operation();
                    if ($saved !== null) {
                        $timeouts->restoreLocalTimeouts($saved);
                    }

                    return $result;
                }, attempts: 1);
            } catch (\PDOException $exception) {
                if (! $nested) {
                    try {
                        $inTx = self::hasOpenTransaction();
                        if ($inTx) {
                            DB::purge();
                            app()->forgetScopedInstances();
                        }
                    } catch (\Throwable) {
                    }
                }
                if ($nested || $attempt >= $maxAttempts || ! DatabaseFailureClassifier::isContention($exception)) {
                    throw $exception;
                }
                usleep(random_int(20_000, 200_000));
            }
        }
    }

    private static function hasOpenTransaction(): bool
    {
        if (DB::connection()->transactionLevel() > 0) {
            return true;
        }
        try {
            return DB::connection()->getPdo()->inTransaction();
        } catch (\Throwable) {
            return true;
        }
    }
}
