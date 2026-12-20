<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

/**
 * Фраза обзора предложения `tech-spec-proposal/2` со ссылками на утверждения.
 */
final readonly class ProposalReviewItem
{
    /**
     * @param  list<string>  $claimIds
     */
    public function __construct(
        public string $text,
        public array $claimIds,
    ) {}

    /**
     * @return array{text: string, claim_ids: list<string>}
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'claim_ids' => $this->claimIds,
        ];
    }
}
