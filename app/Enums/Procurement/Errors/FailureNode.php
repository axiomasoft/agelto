<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Errors;

use App\Contracts\Procurement\Errors\ClassifiedFailure;

/**
 * Узел конвейера, в котором возник отказ. Первая часть кода `{node}.{reason}`
 * в журналах и `last_error`, чтобы по коду сразу было видно источник.
 */
enum FailureNode: string
{
    /** Ответы площадки: листинг, карточка, XML/RSS. */
    case Crawl = 'crawl';

    /** Очередь и браузерные задачи desktop-worker. */
    case DesktopWorker = 'desktop_worker';

    /** Распаковка и проверка архивов документации. */
    case Archive = 'archive';

    /** Подготовка документа: конвертеры, `agelto-doc-kit`. */
    case Prepare = 'prepare';

    /** Провайдеры LLM, транспорт и валидация ответа модели. */
    case Llm = 'llm';

    /** Конвейер смет: нативные парсеры, планирование, извлечение, публикация. */
    case Estimate = 'estimate';

    public static function code(ClassifiedFailure $failure): string
    {
        return $failure->node()->value.'.'.$failure->value;
    }
}
