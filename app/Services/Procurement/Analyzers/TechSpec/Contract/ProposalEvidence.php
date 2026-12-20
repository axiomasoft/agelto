<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

/**
 * Ссылка на фрагмент и цитата в исходном предложении LLM (`evidence[]`).
 */
final readonly class ProposalEvidence
{
    public function __construct(
        public string $fragmentId,
        public string $quote,
    ) {}

    /**
     * @return array{fragment_id: string, quote: string}
     */
    public function toArray(): array
    {
        return [
            'fragment_id' => $this->fragmentId,
            'quote' => $this->quote,
        ];
    }
}
