<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Prepare;

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;

/** Почему `agelto-doc-kit` не дал результата; значение пишется в журнал как `reason`. */
enum DocKitFailure: string implements ClassifiedFailure
{
    /** Бинарь не собран или не исполняемый. */
    case Unavailable = 'unavailable';

    /** Входной файл исчез до запуска. */
    case MissingInput = 'missing_input';

    /** Превышен таймаут: зависший `pdftotext` или огромная книга. */
    case Timeout = 'timeout';

    /** Ненулевой код выхода: битый, зашифрованный или неподдерживаемый документ. */
    case ExitFailure = 'exit_failure';

    /** Вывод не JSON-объект или пустой. */
    case MalformedOutput = 'malformed_output';

    public function node(): FailureNode
    {
        return FailureNode::Prepare;
    }

    public function recovery(): FailureRecovery
    {
        return match ($this) {
            self::MissingInput, self::Timeout => FailureRecovery::Retry,
            self::ExitFailure => FailureRecovery::Permanent,
            self::Unavailable, self::MalformedOutput => FailureRecovery::Escalate,
        };
    }
}
