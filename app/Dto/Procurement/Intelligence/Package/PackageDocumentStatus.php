<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

/**
 * Взаимоисключающие статусы Zero Silent Loss (S02, 01.1):
 * analyzed + classified_skip + pending + tool_failure + source_unavailable = total_docs.
 */
enum PackageDocumentStatus: string
{
    case Analyzed = 'analyzed';
    case ClassifiedSkip = 'classified_skip';
    case Pending = 'pending';
    case ToolFailure = 'tool_failure';
    case SourceUnavailable = 'source_unavailable';

    public function label(): string
    {
        return match ($this) {
            self::Analyzed => 'Разобрано',
            self::ClassifiedSkip => 'Осознанный отсев',
            self::Pending => 'В очереди',
            self::ToolFailure => 'Сбой инструмента',
            self::SourceUnavailable => 'Источник недоступен',
        };
    }
}
