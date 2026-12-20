<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

/**
 * Описательный тег предложения `tech-spec-proposal/2`.
 *
 * Инвариант (02.2b): теги никогда не превращаются в числовые фильтры или количества.
 */
final readonly class ProposalTag
{
    /**
     * @param  list<string>  $claimIds
     */
    public function __construct(
        public string $axis,
        public string $label,
        public array $claimIds,
    ) {}

    /**
     * @return array{axis: string, label: string, claim_ids: list<string>}
     */
    public function toArray(): array
    {
        return [
            'axis' => $this->axis,
            'label' => $this->label,
            'claim_ids' => $this->claimIds,
        ];
    }
}
