<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Network\Control;

use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\IndexesSourceTargets;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;

/**
 * Typed provider-owned target collection; no procurement platform identity. Catalog validator (pure, без DB/network I/O):
 * уникальные keys и согласованные defaults одного physical origin — конфликтующие объявления
 * budget у aliases одного origin отвергаются, а не выбираются молча.
 */
final readonly class ProviderTargetDefinitions
{
    use IndexesSourceTargets;

    /** @var array<string, SourceTargetDefinition> */
    public readonly array $targets;

    /** @param list<SourceTargetDefinition> $targets */
    public function __construct(public ProviderKey $providerKey, array $targets)
    {
        [$this->targets, $this->declaredBudgets, $this->declaredRouteBudgets, $this->declaredEgressBudgets] = $this->indexTargets($targets);
    }

    public function hasDeclaredOriginBudget(CanonicalOrigin $origin): bool
    {
        return isset($this->declaredBudgets[$origin->value()]);
    }

    private function assertOwner(SourceTargetDefinition $target): void
    {
        if ($target->adapterContract !== null) {
            throw new \InvalidArgumentException('Provider targets cannot carry a platform parser contract.');
        }
        if (! str_starts_with($target->key, 'provider:'.$this->providerKey->value.':')) {
            throw new \InvalidArgumentException('Provider target key must carry its declared owner.');
        }
    }
}
