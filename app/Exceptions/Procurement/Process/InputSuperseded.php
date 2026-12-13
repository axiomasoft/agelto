<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Process;

/**
 * Входные данные или subject head изменились во время выполнения: checkpoint отклонён как InputSuperseded.
 * Наследует {@see LeaseLost}, чтобы обработчики не публиковали результат, но {@see WorkRunner}
 * мог немедленно финализировать работу через finishInputSuperseded() без ожидания истечения lease.
 */
final class InputSuperseded extends LeaseLost
{
    public static function forWork(string $workId): self
    {
        return new self('Execution input superseded for work '.$workId.'.');
    }
}
