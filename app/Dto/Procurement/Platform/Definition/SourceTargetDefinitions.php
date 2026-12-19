<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Platform\Definition;

/**
 * Typed collection source targets одной площадки. Catalog validator (pure, без DB/network I/O):
 * уникальные keys и согласованные defaults одного physical origin — конфликтующие объявления
 * budget у aliases одного origin отвергаются, а не выбираются молча.
 */
final readonly class SourceTargetDefinitions
{
    use IndexesSourceTargets;

    /** @var array<string, SourceTargetDefinition> */
    public readonly array $targets;

    /** @param list<SourceTargetDefinition> $targets */
    public function __construct(public string $platformCode, array $targets)
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $platformCode) !== 1) {
            throw new \InvalidArgumentException('Invalid platform code for source catalog.');
        }

        [$this->targets, $this->declaredBudgets, $this->declaredRouteBudgets, $this->declaredEgressBudgets] = $this->indexTargets($targets);
    }

    private function assertOwner(SourceTargetDefinition $target): void
    {
        if ($target->adapterContract !== null && $target->adapterContract->platformCode !== $this->platformCode) {
            throw new \InvalidArgumentException('Adapter contract belongs to another platform.');
        }
    }
}
