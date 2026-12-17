<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

/**
 * Вид предложения критика: `PromptPatch` — полный текст нового тела файла промта,
 * `CorrectionHint` — переиспользуемая подсказка (существующий носитель `prc_ai_corrections`).
 */
enum PromptSuggestionKind: string
{
    case PromptPatch = 'prompt_patch';
    case CorrectionHint = 'correction_hint';

    public function label(): string
    {
        return match ($this) {
            self::PromptPatch => 'Изменение инструкции',
            self::CorrectionHint => 'Уточнение по исправлению',
        };
    }
}
