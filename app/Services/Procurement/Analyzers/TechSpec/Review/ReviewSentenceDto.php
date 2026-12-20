<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Review;

/**
 * Одна поддержанная фраза обзора ТЗ со ссылками на активные утверждения и проверенные локаторы.
 */
final readonly class ReviewSentenceDto
{
    /**
     * @param  list<string>  $claimIds
     * @param  list<NavigationTarget>  $targets
     */
    public function __construct(
        public string $text,
        public array $claimIds,
        public array $targets,
        public bool $supplyByContractor = false,
        public bool $synthesized = false,
    ) {}

    /**
     * @return array{
     *     text: string,
     *     claim_ids: list<string>,
     *     targets: list<array<string, int|string|array<string, int|string|null>|null>>,
     *     supply_by_contractor: bool,
     *     synthesized: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'claim_ids' => $this->claimIds,
            'targets' => array_map(
                static fn (NavigationTarget $target): array => $target->toArray(),
                $this->targets,
            ),
            'supply_by_contractor' => $this->supplyByContractor,
            'synthesized' => $this->synthesized,
        ];
    }
}
