<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent;

use InvalidArgumentException;

/**
 * Исключение при отклонении невалидного/мутирующего запроса или попытки передать raw SQL (06.1a, S06).
 */
final class AgentInvalidRequestException extends InvalidArgumentException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'invalid_request',
    ) {
        parent::__construct($message);
    }
}
