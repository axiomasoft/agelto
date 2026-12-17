<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

/**
 * Стадия подготовки документа в конвейере (обнаружен → скачан → распакован / подготовлен).
 */
enum DocumentStatus: string
{
    case Discovered = 'discovered';
    case Downloaded = 'downloaded';
    case Expanded = 'expanded';
    case Prepared = 'prepared';
    case DeduplicatedSibling = 'deduplicated_sibling';

    /**
     * Терминальный исход «не можем обработать»:
     * констатация лимита/формата, не сбой, не ретраится; причина — `last_error`
     * (`App\Enums\Procurement\Document\UnprocessableReason`).
     */
    case Unprocessable = 'unprocessable';

    public function label(): string
    {
        return match ($this) {
            self::Discovered => 'Не скачан',
            self::Downloaded => 'Скачан',
            self::Expanded => 'Распакован',
            self::Prepared => 'Готов к анализу',
            self::DeduplicatedSibling => 'Дубликат формата',
            self::Unprocessable => 'Не поддерживается',
        };
    }
}
