<?php

declare(strict_types=1);

namespace App\Services\Llm\Contracts;

/**
 * Incident & pipeline backlog bridge implemented outside the Llm domain.
 */
interface LlmIncidentGateway
{
    /**
     * @param  array<string, int|string>  $evidence
     */
    public function openAllRoutesExhausted(array $evidence): void;

    public function resolveAllRoutesExhausted(): bool;

    public function countPendingDocuments(): int;
}
