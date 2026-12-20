<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Contract;

/**
 * Результат нормализации величины и единицы измерения через CanonicalUnitRegistry (S02, S03).
 *
 * Исходная строка `unitRaw` всегда сохраняется неизменной; при нераспознанной единице
 * `canonicalUnit` и `canonicalUnitCode` равны `null`, а `unitId === 0` (без догадок).
 */
final readonly class NormalizedQuantity
{
    /**
     * @param  numeric-string|null  $normalizedValue
     * @param  numeric-string  $scaleMultiplier
     * @param  numeric-string|null  $valueInCanonicalUnit
     * @param  numeric-string|null  $valueSi
     */
    public function __construct(
        public ?string $rawValue,
        public ?string $normalizedValue,
        public string $unitRaw,
        public ?string $unitBase,
        public string $scaleMultiplier,
        public ?CanonicalUnit $canonicalUnit,
        public ?string $canonicalUnitCode,
        public int $unitId,
        public ?string $dimension,
        public ?string $baseSiUnit,
        public ?string $valueInCanonicalUnit,
        public ?string $valueSi,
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
}
