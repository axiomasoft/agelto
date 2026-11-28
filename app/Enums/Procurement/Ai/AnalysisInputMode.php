<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

enum AnalysisInputMode: string
{
    case WindowedStructured = 'windowed_structured';
    case AttachedDocumentDialogue = 'attached_document_dialogue';
}
