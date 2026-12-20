<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

/**
 * Зафиксированный вопрос/ограничение фрагмента в предложении `tech-spec-proposal/2`.
 */
final readonly class ProposalIssue
{
    public function __construct(
        public string $reason,
        public string $fragmentId,
    ) {}

    /**
     * @return array{reason: string, fragment_id: string}
     */
    public function toArray(): array
    {
        return [
            'reason' => $this->reason,
            'fragment_id' => $this->fragmentId,
        ];
    }
}
