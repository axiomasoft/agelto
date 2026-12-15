<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Infrastructure;

use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Чтение и восстановление локальных таймаутов PostgreSQL для вложенного savepoint ProcessTransaction,
 * чтобы SET LOCAL внутри вложенного вызова не сужал таймауты внешней транзакции после RELEASE SAVEPOINT.
 */
final readonly class ProcessTransactionTimeoutRepository
{
    /** @return array{lock_timeout: string, statement_timeout: string} */
    public function readLocalTimeouts(): array
    {
        $row = DB::selectOne(
            "SELECT current_setting('lock_timeout') AS lock_timeout, current_setting('statement_timeout') AS statement_timeout",
            useReadPdo: false,
        );
        if (! $row instanceof stdClass
            || ! is_string($row->lock_timeout ?? null)
            || ! is_string($row->statement_timeout ?? null)) {
            throw new \RuntimeException('Could not read PostgreSQL transaction timeouts.');
        }

        return [
            'lock_timeout' => $row->lock_timeout,
            'statement_timeout' => $row->statement_timeout,
        ];
    }

    /** @param array{lock_timeout: string, statement_timeout: string} $timeouts */
    public function restoreLocalTimeouts(array $timeouts): void
    {
        DB::selectOne(
            "SELECT set_config('lock_timeout', ?, true), set_config('statement_timeout', ?, true)",
            [$timeouts['lock_timeout'], $timeouts['statement_timeout']],
            useReadPdo: false,
        );
    }
}
