<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\SavedSearch;

use App\Services\Procurement\Intelligence\Agent\AgentInvalidRequestException;

/**
 * Политика уведомлений при изменениях сохранённого поиска (06.2, phases/06-agents.md).
 */
enum SavedSearchChangePolicy: string
{
    case NotifyOnChange = 'notify_on_change';
    case Digest = 'digest';
    case Silent = 'silent';

    public static function fromInput(self|string $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        $resolved = self::tryFrom(strtolower(trim($value)));
        if ($resolved === null) {
            throw new AgentInvalidRequestException(
                "Unsupported saved search change policy '{$value}'.",
                'invalid_change_policy',
            );
        }

        return $resolved;
    }
}
