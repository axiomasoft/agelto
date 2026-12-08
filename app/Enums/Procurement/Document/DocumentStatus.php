<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

/**
 * Стадия обработки документа в конвейере (обнаружен → скачан → подготовлен → проверен → извлечён).
 */
enum DocumentStatus: string
{
    case Discovered = 'discovered';
    case Downloaded = 'downloaded';
    case Expanded = 'expanded';
    case Prepared = 'prepared';
    case Screened = 'screened';
    case Extracted = 'extracted';
    case Ignored = 'ignored';
    case DeduplicatedSibling = 'deduplicated_sibling';
    case Failed = 'failed';

    /**
     * Терминальный исход «не можем обработать»: отдельный от `failed` статус —
     * констатация лимита/формата, не сбой, не ретраится; причина — `last_error`
     * (`App\Enums\Procurement\Document\UnprocessableReason`).
     */
    case Unprocessable = 'unprocessable';
}
