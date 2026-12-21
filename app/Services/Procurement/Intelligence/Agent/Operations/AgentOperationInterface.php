<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent\Operations;

use App\Models\User;
use App\Services\Procurement\Intelligence\Agent\AgentOperationResponse;

/**
 * Контракт read-only операции агента, регистрируемой в `AgentReadFacade` (06.1a, S06).
 */
interface AgentOperationInterface
{
    public function operationName(): string;

    /**
     * @param  array<string, mixed>  $input
     */
    public function execute(User $actor, array $input): AgentOperationResponse;
}
