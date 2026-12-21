<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent;

use RuntimeException;

/**
 * Исключение при обращении к истёкшей выборке агента `intel_agent_selections` (S06: статус `expired`).
 */
final class AgentSelectionExpiredException extends RuntimeException
{
    public function __construct(
        public readonly string $selectionId,
        string $message = 'Selection has expired.',
    ) {
        parent::__construct($message);
    }
}
