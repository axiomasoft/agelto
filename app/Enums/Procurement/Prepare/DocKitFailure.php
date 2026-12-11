<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Prepare;

/** Почему `agelto-doc-kit` не дал результата; значение пишется в журнал как `reason`. */
enum DocKitFailure: string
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
}
