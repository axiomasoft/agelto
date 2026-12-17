<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

/**
 * Статус предложения критика в очереди `prc_ai_prompt_suggestions`: решение о применении
 * принимает ТОЛЬКО человек (`pending` → `approved`/`rejected` → `applied`/`reverted`).
 */
enum PromptSuggestionStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Applied = 'applied';
    case Reverted = 'reverted';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Ожидает решения',
            self::Approved => 'Одобрено',
            self::Rejected => 'Отклонено',
            self::Applied => 'Применено',
            self::Reverted => 'Отменено',
        };
    }
}
