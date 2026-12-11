<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Errors;

/** Что делать с работой после отказа; общий для всех типизированных ошибок конвейера. */
enum FailureRecovery: string
{
    /** Временный сбой: повторить на следующей попытке. */
    case Retry = 'retry';

    /** Антибот или ограничение частоты: повторить только после паузы. */
    case RetryAfterPause = 'retry_after_pause';

    /** Повтор даст тот же результат: зафиксировать отказ. */
    case Permanent = 'permanent';

    /** Нужен человек: изменилась схема источника или сломан инструмент. */
    case Escalate = 'escalate';

    public function retryable(): bool
    {
        return $this === self::Retry || $this === self::RetryAfterPause;
    }
}
