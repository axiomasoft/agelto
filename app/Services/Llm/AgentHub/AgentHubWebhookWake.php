<?php

declare(strict_types=1);

namespace App\Services\Llm\AgentHub;

/**
 * Hexagonal port for waking waiting Process Core work from an inbound AgentHub webhook
 * inside an active database transaction without introducing Llm -> Procurement coupling.
 */
interface AgentHubWebhookWake
{
    public function wakeForPhysicalCall(string $physicalCallId): bool;
}
