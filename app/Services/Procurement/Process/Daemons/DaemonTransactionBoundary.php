<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Daemons;

use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Services\Procurement\Process\Infrastructure\DatabaseFailureClassifier;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/** Между независимыми операциями демона транзакций самой операции оставаться не должно. */
final readonly class DaemonTransactionBoundary
{
    private int $level;

    public function __construct()
    {
        $this->level = DB::connection()->transactionLevel();
    }

    public function assertClean(): void
    {
        if ($this->restore()) {
            throw new LogicException('Daemon operation changed the transaction level.');
        }
    }

    /** Конфликт блокировок изолируется. После потери соединения продолжать текущую пачку нельзя. */
    public function mustAbort(Throwable $failure): bool
    {
        return $this->restore() || $failure instanceof DaemonStopRequested
            || (DatabaseFailureClassifier::isTransient($failure) && ! DatabaseFailureClassifier::isContention($failure));
    }

    /** Откат только своей незавершённой работы, до записи heartbeat или освобождения outbox. */
    public function restore(): bool
    {
        $connection = DB::connection();
        $current = $connection->transactionLevel();
        if ($current === $this->level) {
            return false;
        }
        if ($current < $this->level) {
            throw new LogicException('Daemon operation closed a caller transaction.');
        }

        try {
            $connection->rollBack($this->level);
        } catch (Throwable $failure) {
            if ($this->level > 0) {
                throw $failure;
            }
            DB::purge();
            app()->forgetScopedInstances();
        }

        return true;
    }
}
