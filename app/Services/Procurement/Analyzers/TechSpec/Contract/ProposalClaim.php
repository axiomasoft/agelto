<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

/**
 * Полиморфное утверждение предложения `tech-spec-proposal/2` (Assertion v2).
 */
final readonly class ProposalClaim
{
    /**
     * @param  list<ProposalEvidence>  $evidence
     */
    public function __construct(
        public string $id,
        public string $valueKind,
        public string $item,
        public string $provenanceTier,
        public ?string $nullReason,
        public array $evidence,
        public ?string $parentItem = null,
        public ?string $name = null,
        public ?string $role = null,
        public ?string $actor = null,
        public ?string $quantity = null,
        public ?string $parameter = null,
        public ?string $operator = null,
        public ?string $value = null,
        public ?string $valueMax = null,
        public ?string $unitRaw = null,
        public ?string $raw = null,
    ) {}

    public function isQuantity(): bool
    {
        return $this->valueKind === 'quantity';
    }

    public function isNumericRange(): bool
    {
        return $this->valueKind === 'numeric_range';
    }

    public function isDeferredKind(): bool
    {
        return in_array($this->valueKind, TechSpecProposal::DEFERRED_VALUE_KINDS, true);
    }

    /**
     * Канонический массив полей утверждения для проверки коллизий и идемпотентности.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $base = [
            'id' => $this->id,
            'value_kind' => $this->valueKind,
            'item' => $this->item,
            'provenance_tier' => $this->provenanceTier,
            'null_reason' => $this->nullReason,
        ];

        if ($this->isQuantity()) {
            $base['parent_item'] = $this->parentItem;
            $base['name'] = $this->name;
            $base['role'] = $this->role;
            $base['actor'] = $this->actor;
            $base['quantity'] = $this->quantity;
            $base['unit_raw'] = $this->unitRaw;
        } elseif ($this->isNumericRange()) {
            $base['parameter'] = $this->parameter;
            $base['operator'] = $this->operator;
            $base['value'] = $this->value;
            $base['value_max'] = $this->valueMax;
            $base['unit_raw'] = $this->unitRaw;
        } else {
            $base['raw'] = $this->raw;
        }

        $base['evidence'] = array_map(
            static fn (ProposalEvidence $ev): array => $ev->toArray(),
            $this->evidence,
        );

        return $base;
    }
}
