<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

enum AnalysisInputMode: string
{
    case WindowedStructured = 'windowed_structured';
    case AttachedDocumentDialogue = 'attached_document_dialogue';

    public function label(): string
    {
        return match ($this) {
            self::WindowedStructured => 'Разбор по частям',
            self::AttachedDocumentDialogue => 'Разбор файла целиком',
        };
    }
}
