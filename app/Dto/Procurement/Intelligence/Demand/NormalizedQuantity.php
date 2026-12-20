<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Demand;

use App\Enums\Procurement\Intelligence\Demand\QuantityBasis;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnit;

/**
 * Результат нормализации количества строки потребности поверх `CanonicalUnit` (02.2a, 05.1).
 *
 * Гарантирует отсутствие двойного умножения `unit_multiplier`, строгую BCMath-арифметику
 * и явное исключение `is_deductible`, недоказанных норм расхода и несовместимых единиц.
 */
final readonly class NormalizedQuantity
{
    /**
     * @param  numeric-string|null  $normalizedInputQuantity
     * @param  numeric-string  $declaredMultiplier
     * @param  numeric-string  $appliedMultiplier
     * @param  numeric-string|null  $valueInCanonicalUnit
     * @param  numeric-string|null  $valueSi
     */
    public function __construct(
        public ?string $rawQuantity,
        public ?string $normalizedInputQuantity,
        public string $unitRaw,
        public ?string $unitBase,
        public string $declaredMultiplier,
        public string $appliedMultiplier,
        public ?CanonicalUnit $canonicalUnit,
        public ?string $canonicalUnitCode,
        public int $unitId,
        public ?string $dimension,
        public ?string $baseSiUnit,
        public ?string $valueInCanonicalUnit,
        public ?string $valueSi,
        public QuantityBasis $basis,
        public bool $isDeductible = false,
        public bool $isSummable = false,
        public bool $alreadyNormalizedToBase = false,
        public ?string $exclusionReason = null,
    ) {}

    public function isRecognized(): bool
    {
        return $this->canonicalUnit !== null;
    }

    public function isCompatibleWith(self $other): bool
    {
        if ($this->canonicalUnit === null || $other->canonicalUnit === null) {
            return false;
        }

        return $this->canonicalUnit->isCompatibleWith($other->canonicalUnit);
    }

    public function dimensionKey(): ?string
    {
        if ($this->dimension === null || $this->baseSiUnit === null) {
            return null;
        }

        return $this->dimension.':'.$this->baseSiUnit;
    }

    /**
     * @return array{
     *     raw_quantity: ?string,
     *     normalized_input_quantity: ?string,
     *     unit_raw: string,
     *     unit_base: ?string,
     *     declared_multiplier: string,
     *     applied_multiplier: string,
     *     canonical_unit_code: ?string,
     *     unit_id: int,
     *     dimension: ?string,
     *     base_si_unit: ?string,
     *     value_in_canonical_unit: ?string,
     *     value_si: ?string,
     *     basis: string,
     *     is_deductible: bool,
     *     is_summable: bool,
     *     already_normalized_to_base: bool,
     *     exclusion_reason: ?string,
     * }
     */
    public function toArray(): array
    {
        return [
            'raw_quantity' => $this->rawQuantity,
            'normalized_input_quantity' => $this->normalizedInputQuantity,
            'unit_raw' => $this->unitRaw,
            'unit_base' => $this->unitBase,
            'declared_multiplier' => $this->declaredMultiplier,
            'applied_multiplier' => $this->appliedMultiplier,
            'canonical_unit_code' => $this->canonicalUnitCode,
            'unit_id' => $this->unitId,
            'dimension' => $this->dimension,
            'base_si_unit' => $this->baseSiUnit,
            'value_in_canonical_unit' => $this->valueInCanonicalUnit,
            'value_si' => $this->valueSi,
            'basis' => $this->basis->value,
            'is_deductible' => $this->isDeductible,
            'is_summable' => $this->isSummable,
            'already_normalized_to_base' => $this->alreadyNormalizedToBase,
            'exclusion_reason' => $this->exclusionReason,
        ];
    }
}
