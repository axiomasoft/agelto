<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

use App\Services\Procurement\Intelligence\Contract\NormalizedQuantity;

/**
 * Принятое, нормализованное через `CanonicalUnit` и очищенное `PiiRedactor` утверждение (02.2b, 02.3).
 */
final readonly class ValidatedClaim
{
    /**
     * @param  list<array{fragment_id: string, quote: string, locator: array<string, int|string>}>  $evidence
     */
    public function __construct(
        public string $id,
        public string $compositeKey,
        public string $valueKind,
        public string $item,
        public ?string $parentItem,
        public ?string $name,
        public ?string $role,
        public ?string $actor,
        public ?string $parameter,
        public ?string $operator,
        public string $valueRaw,
        public ?string $valueMaxRaw,
        public string $unitRaw,
        public NormalizedQuantity $normalizedValue,
        public ?NormalizedQuantity $normalizedValueMax,
        public string $provenanceTier,
        public ?string $nullReason,
        public array $evidence,
    ) {}

    public function canonicalUnitCode(): ?string
    {
        return $this->normalizedValue->canonicalUnitCode;
    }

    public function unitId(): int
    {
        return $this->normalizedValue->unitId;
    }

    public function dimension(): ?string
    {
        return $this->normalizedValue->dimension;
    }

    public function valueSi(): ?string
    {
        return $this->normalizedValue->valueSi;
    }

    public function valueMaxSi(): ?string
    {
        return $this->normalizedValueMax?->valueSi;
    }

    public function isContractorSupply(): bool
    {
        return $this->valueKind === 'quantity'
            && $this->role === 'required'
            && $this->actor === 'contractor';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $base = [
            'id' => $this->id,
            'composite_key' => $this->compositeKey,
            'value_kind' => $this->valueKind,
            'item' => $this->item,
            'parent_item' => $this->parentItem,
            'provenance_tier' => $this->provenanceTier,
            'null_reason' => $this->nullReason,
            'unit_raw' => $this->unitRaw,
            'canonical_unit_code' => $this->canonicalUnitCode(),
            'unit_id' => $this->unitId(),
            'dimension' => $this->dimension(),
            'base_si_unit' => $this->normalizedValue->baseSiUnit,
            'value_si' => $this->valueSi(),
            'evidence' => $this->evidence,
        ];

        if ($this->valueKind === 'quantity') {
            $base['name'] = $this->name;
            $base['role'] = $this->role;
            $base['actor'] = $this->actor;
            $base['quantity'] = $this->valueRaw;
        } else {
            $base['parameter'] = $this->parameter;
            $base['operator'] = $this->operator;
            $base['value'] = $this->valueRaw;
            $base['value_max'] = $this->valueMaxRaw;
            $base['value_max_si'] = $this->valueMaxSi();
        }

        return $base;
    }
}
