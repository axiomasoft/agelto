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

    /**
     * Ставит стадии LLM-анализа на паузу в prc_control_scopes (когда не осталось активных ключей).
     *
     * @return list<string> Список scope_key, переведённых в режим paused
     */
    public function pauseAnalysisScopes(string $reason): array;

    /**
     * Снимает паузу со стадий LLM-анализа в prc_control_scopes (после активации ключа).
     *
     * @return list<string> Список scope_key, возвращённых в режим active
     */
    public function resumeAnalysisScopes(string $reason, ?int $changedBy = null): array;
}
