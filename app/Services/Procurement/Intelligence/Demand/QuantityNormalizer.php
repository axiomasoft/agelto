<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Demand;

use App\Dto\Procurement\Intelligence\Demand\DemandEstimateItemRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandEstimateResourceRecord;
use App\Dto\Procurement\Intelligence\Demand\NormalizedQuantity;
use App\Enums\Procurement\Intelligence\Demand\QuantityBasis;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnit;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;
use App\Support\Numbers\DecimalNormalizer;
use InvalidArgumentException;

/**
 * Детерминированный нормализатор величин поверх `CanonicalUnitRegistry` (02.2a, 05.1, S05).
 *
 * Гарантирует:
 * - строгое применение `unit_multiplier` не более одного раза (защита от двойного умножения
 *   и защита уже приведённых к `unit_base` значений);
 * - запрет слепого умножения нормы расхода ресурса (`PerWorkUnitRate`) без доказательства базы;
 * - исключение `is_deductible=true` (на ресурсе или `item.attributes->>'is_deductible'`)
 *   из положительного объёма поставки;
 * - строгий запрет сложения несовместимых размерностей (`м²` vs `м³`, `шт` vs `компл`);
 * - 100% BCMath без float.
 */
final readonly class QuantityNormalizer
{
    public const int DEFAULT_SCALE = 6;

    public function __construct(
        private CanonicalUnitRegistry $registry = new CanonicalUnitRegistry,
    ) {}

    public function normalize(
        ?string $quantity,
        ?string $unitRaw,
        ?string $unitBase = null,
        ?string $unitMultiplier = null,
        ?QuantityBasis $basis = null,
        bool $isDeductible = false,
        bool $alreadyNormalizedToBase = false,
        bool $hasUnitMultiplierMismatch = false,
        ?string $parentWorkQuantity = null,
        bool $rateBasisProven = false,
        int $scale = self::DEFAULT_SCALE,
    ): NormalizedQuantity {
        $rawUnitText = $unitRaw ?? '';
        $normalizedInput = DecimalNormalizer::normalize($quantity);

        $fromRaw = $this->registry->resolveWithScale($unitRaw);
        $fromBase = ($unitBase !== null && trim($unitBase) !== '')
            ? $this->registry->resolveWithScale($unitBase)
            : null;

        $canonicalUnit = $fromRaw['unit'] ?? ($fromBase !== null ? $fromBase['unit'] : null);
        $resolvedBase = ($unitBase !== null && trim($unitBase) !== '')
            ? trim($unitBase)
            : $fromRaw['unit_base'];

        $declaredMultiplier = $this->resolveSingleMultiplier($unitMultiplier, $fromRaw['scale_multiplier']);
        $hasScaleMultiplier = bccomp($declaredMultiplier, '1', 8) !== 0;

        $effectiveAlreadyNormalized = $alreadyNormalizedToBase || $hasUnitMultiplierMismatch;
        if ($basis === QuantityBasis::Physical && $hasScaleMultiplier) {
            $effectiveAlreadyNormalized = true;
        }

        $resolvedBasis = $this->resolveBasis(
            explicitBasis: $basis,
            hasScaleMultiplier: $hasScaleMultiplier,
            alreadyNormalizedToBase: $effectiveAlreadyNormalized,
            hasQuantity: $normalizedInput !== null,
            hasCanonicalUnit: $canonicalUnit !== null,
        );

        if ($resolvedBasis === QuantityBasis::Cumulative) {
            return $this->nonSummableResult(
                rawQuantity: $quantity,
                normalizedInput: $normalizedInput,
                unitRaw: $rawUnitText,
                unitBase: $resolvedBase,
                declaredMultiplier: $declaredMultiplier,
                canonicalUnit: $canonicalUnit,
                basis: QuantityBasis::Cumulative,
                isDeductible: $isDeductible,
                alreadyNormalizedToBase: $effectiveAlreadyNormalized,
                exclusionReason: 'cumulative',
            );
        }

        if ($normalizedInput === null) {
            return $this->nonSummableResult(
                rawQuantity: $quantity,
                normalizedInput: null,
                unitRaw: $rawUnitText,
                unitBase: $resolvedBase,
                declaredMultiplier: $declaredMultiplier,
                canonicalUnit: $canonicalUnit,
                basis: $resolvedBasis === QuantityBasis::PerWorkUnitRate ? QuantityBasis::PerWorkUnitRate : QuantityBasis::Unknown,
                isDeductible: $isDeductible,
                alreadyNormalizedToBase: $effectiveAlreadyNormalized,
                exclusionReason: 'missing_quantity',
            );
        }

        if ($canonicalUnit === null) {
            return $this->nonSummableResult(
                rawQuantity: $quantity,
                normalizedInput: $normalizedInput,
                unitRaw: $rawUnitText,
                unitBase: $resolvedBase,
                declaredMultiplier: $declaredMultiplier,
                canonicalUnit: null,
                basis: $resolvedBasis === QuantityBasis::PerWorkUnitRate ? QuantityBasis::PerWorkUnitRate : QuantityBasis::Unknown,
                isDeductible: $isDeductible,
                alreadyNormalizedToBase: $effectiveAlreadyNormalized,
                exclusionReason: 'unrecognized_unit',
            );
        }

        if ($resolvedBasis === QuantityBasis::PerWorkUnitRate) {
            $normalizedParentQty = DecimalNormalizer::normalize($parentWorkQuantity);
            if (! $rateBasisProven || $normalizedParentQty === null) {
                return $this->nonSummableResult(
                    rawQuantity: $quantity,
                    normalizedInput: $normalizedInput,
                    unitRaw: $rawUnitText,
                    unitBase: $resolvedBase,
                    declaredMultiplier: $declaredMultiplier,
                    canonicalUnit: $canonicalUnit,
                    basis: QuantityBasis::PerWorkUnitRate,
                    isDeductible: $isDeductible,
                    alreadyNormalizedToBase: $effectiveAlreadyNormalized,
                    exclusionReason: 'unproven_consumption_rate',
                );
            }

            $appliedMultiplier = $effectiveAlreadyNormalized ? '1' : $declaredMultiplier;
            $rateInCanonical = $this->multiplyExact($normalizedInput, $appliedMultiplier, $scale);
            $valueInCanonical = $this->multiplyExact($rateInCanonical, $normalizedParentQty, $scale);
            $valueSi = $canonicalUnit->convertToSi($valueInCanonical, $scale);

            return $this->finalizeNormalized(
                rawQuantity: $quantity,
                normalizedInput: $normalizedInput,
                unitRaw: $rawUnitText,
                unitBase: $resolvedBase,
                declaredMultiplier: $declaredMultiplier,
                appliedMultiplier: $appliedMultiplier,
                canonicalUnit: $canonicalUnit,
                valueInCanonical: $valueInCanonical,
                valueSi: $valueSi,
                basis: QuantityBasis::PerWorkUnitRate,
                isDeductible: $isDeductible,
                alreadyNormalizedToBase: $effectiveAlreadyNormalized,
                scale: $scale,
            );
        }

        $appliedMultiplier = ($effectiveAlreadyNormalized || $resolvedBasis === QuantityBasis::Physical)
            ? '1'
            : $declaredMultiplier;

        $valueInCanonical = $this->multiplyExact($normalizedInput, $appliedMultiplier, $scale);
        $valueSi = $canonicalUnit->convertToSi($valueInCanonical, $scale);

        return $this->finalizeNormalized(
            rawQuantity: $quantity,
            normalizedInput: $normalizedInput,
            unitRaw: $rawUnitText,
            unitBase: $resolvedBase,
            declaredMultiplier: $declaredMultiplier,
            appliedMultiplier: $appliedMultiplier,
            canonicalUnit: $canonicalUnit,
            valueInCanonical: $valueInCanonical,
            valueSi: $valueSi,
            basis: $resolvedBasis,
            isDeductible: $isDeductible,
            alreadyNormalizedToBase: $effectiveAlreadyNormalized,
            scale: $scale,
        );
    }

    /**
     * Идемпотентная повторная нормализация уже нормализованной величины:
     * никогда повторно не применяет `declaredMultiplier`.
     */
    public function reNormalize(NormalizedQuantity $normalized, int $scale = self::DEFAULT_SCALE): NormalizedQuantity
    {
        if ($normalized->valueInCanonicalUnit === null || $normalized->canonicalUnit === null) {
            return $normalized;
        }

        return $this->normalize(
            quantity: $normalized->valueInCanonicalUnit,
            unitRaw: $normalized->unitRaw,
            unitBase: $normalized->unitBase ?? $normalized->canonicalUnit->aliases[0] ?? $normalized->unitRaw,
            unitMultiplier: $normalized->declaredMultiplier,
            basis: QuantityBasis::Physical,
            isDeductible: $normalized->isDeductible,
            alreadyNormalizedToBase: true,
            scale: $scale,
        );
    }

    public function normalizeItem(
        DemandEstimateItemRecord $item,
        ?QuantityBasis $explicitBasis = null,
        bool $alreadyNormalizedToBase = false,
        int $scale = self::DEFAULT_SCALE,
    ): NormalizedQuantity {
        $basis = $explicitBasis;
        if ($basis === null && $item->isCumulativeSummaryRow()) {
            $basis = QuantityBasis::Cumulative;
        }
        if ($basis === null) {
            $basis = $this->basisFromProvenance($item->analysisProvenance);
        }

        $alreadyNormalized = $alreadyNormalizedToBase
            || ($item->analysisProvenance['already_normalized_to_base'] ?? false) === true
            || ($item->attributes['already_normalized_to_base'] ?? false) === true;

        return $this->normalize(
            quantity: $item->quantity,
            unitRaw: $item->unit,
            unitBase: $item->unitBase,
            unitMultiplier: $item->unitMultiplier,
            basis: $basis,
            isDeductible: $item->isDeductible(),
            alreadyNormalizedToBase: $alreadyNormalized,
            hasUnitMultiplierMismatch: $item->hasUnitMultiplierMismatch(),
            scale: $scale,
        );
    }

    public function normalizeResource(
        DemandEstimateResourceRecord $resource,
        ?DemandEstimateItemRecord $parentItem = null,
        int $scale = self::DEFAULT_SCALE,
    ): NormalizedQuantity {
        $provenance = $resource->analysisProvenance;
        $basis = $this->basisFromProvenance($provenance);

        if ($basis === null && ($provenance['is_consumption_rate'] ?? false) === true) {
            $basis = QuantityBasis::PerWorkUnitRate;
        }

        $alreadyNormalized = ($provenance['already_normalized_to_base'] ?? false) === true;
        $rateBasisProven = ($provenance['rate_basis_proven'] ?? false) === true;
        $isDeductible = $resource->isDeductible || ($parentItem !== null && $parentItem->isDeductible());

        return $this->normalize(
            quantity: $resource->quantity,
            unitRaw: $resource->unit,
            unitBase: $resource->unitBase,
            unitMultiplier: $resource->unitMultiplier,
            basis: $basis,
            isDeductible: $isDeductible,
            alreadyNormalizedToBase: $alreadyNormalized,
            parentWorkQuantity: $parentItem?->quantity,
            rateBasisProven: $rateBasisProven,
            scale: $scale,
        );
    }

    public function canAdd(NormalizedQuantity $left, NormalizedQuantity $right): bool
    {
        if (! $left->isSummable || ! $right->isSummable) {
            return false;
        }

        if ($left->isDeductible || $right->isDeductible) {
            return false;
        }

        if ($left->valueSi === null || $right->valueSi === null) {
            return false;
        }

        return $left->isCompatibleWith($right);
    }

    public function tryAdd(
        NormalizedQuantity $left,
        NormalizedQuantity $right,
        int $scale = self::DEFAULT_SCALE,
    ): ?NormalizedQuantity {
        if (! $this->canAdd($left, $right)) {
            return null;
        }

        return $this->add($left, $right, $scale);
    }

    /**
     * Складывает две совместимые по `CanonicalUnit` величины строго в BCMath.
     *
     * @throws InvalidArgumentException При попытке сложить несовместимые единицы или несуммируемые величины.
     */
    public function add(
        NormalizedQuantity $left,
        NormalizedQuantity $right,
        int $scale = self::DEFAULT_SCALE,
    ): NormalizedQuantity {
        if (! $this->canAdd($left, $right) || $left->canonicalUnit === null || $left->valueSi === null || $right->valueSi === null) {
            throw new InvalidArgumentException(sprintf(
                'Невозможно сложить величины с несовместимыми единицами или статусами: "%s" (%s, summable=%s, deductible=%s) и "%s" (%s, summable=%s, deductible=%s).',
                $left->unitRaw,
                $left->dimensionKey() ?? 'unrecognized',
                $left->isSummable ? 'true' : 'false',
                $left->isDeductible ? 'true' : 'false',
                $right->unitRaw,
                $right->dimensionKey() ?? 'unrecognized',
                $right->isSummable ? 'true' : 'false',
                $right->isDeductible ? 'true' : 'false',
            ));
        }

        $workScale = max($scale, self::decimalPlaces($left->valueSi), self::decimalPlaces($right->valueSi));
        $sumSi = CanonicalUnit::trimTrailingZeros(bcadd($left->valueSi, $right->valueSi, $workScale));
        $sumCanonical = $left->canonicalUnit->convertFromSi($sumSi, $scale);

        return new NormalizedQuantity(
            rawQuantity: $sumCanonical,
            normalizedInputQuantity: $sumCanonical,
            unitRaw: $left->unitBase ?? $left->unitRaw,
            unitBase: $left->unitBase ?? $left->unitRaw,
            declaredMultiplier: '1',
            appliedMultiplier: '1',
            canonicalUnit: $left->canonicalUnit,
            canonicalUnitCode: $left->canonicalUnit->canonicalUnitCode,
            unitId: $left->canonicalUnit->unitId,
            dimension: $left->canonicalUnit->dimension,
            baseSiUnit: $left->canonicalUnit->baseSiUnit,
            valueInCanonicalUnit: $sumCanonical,
            valueSi: $sumSi,
            basis: QuantityBasis::Physical,
            isDeductible: false,
            isSummable: true,
            alreadyNormalizedToBase: true,
            exclusionReason: null,
        );
    }

    /**
     * @param  numeric-string  $rawScaleMultiplier
     * @return numeric-string
     */
    private function resolveSingleMultiplier(?string $declaredDbMultiplier, string $rawScaleMultiplier): string
    {
        $parsedDb = DecimalNormalizer::normalize($declaredDbMultiplier);
        if ($parsedDb !== null && bccomp($parsedDb, '0', 8) === 1 && bccomp($parsedDb, '1', 8) !== 0) {
            return CanonicalUnit::trimTrailingZeros($parsedDb);
        }

        if (bccomp($rawScaleMultiplier, '0', 8) === 1 && bccomp($rawScaleMultiplier, '1', 8) !== 0) {
            return CanonicalUnit::trimTrailingZeros($rawScaleMultiplier);
        }

        return '1';
    }

    private function resolveBasis(
        ?QuantityBasis $explicitBasis,
        bool $hasScaleMultiplier,
        bool $alreadyNormalizedToBase,
        bool $hasQuantity,
        bool $hasCanonicalUnit,
    ): QuantityBasis {
        if ($explicitBasis !== null) {
            return $explicitBasis;
        }

        if (! $hasQuantity || ! $hasCanonicalUnit) {
            return QuantityBasis::Unknown;
        }

        if ($alreadyNormalizedToBase) {
            return QuantityBasis::Physical;
        }

        return $hasScaleMultiplier ? QuantityBasis::ScaledUnit : QuantityBasis::Physical;
    }

    /**
     * @param  array<string, mixed>  $provenance
     */
    private function basisFromProvenance(array $provenance): ?QuantityBasis
    {
        $raw = $provenance['quantity_basis'] ?? null;
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        return QuantityBasis::tryFrom(strtolower(trim($raw)));
    }

    /**
     * @param  numeric-string|null  $normalizedInput
     * @param  numeric-string  $declaredMultiplier
     * @param  numeric-string  $appliedMultiplier
     * @param  numeric-string  $valueInCanonical
     * @param  numeric-string  $valueSi
     */
    private function finalizeNormalized(
        ?string $rawQuantity,
        ?string $normalizedInput,
        string $unitRaw,
        ?string $unitBase,
        string $declaredMultiplier,
        string $appliedMultiplier,
        CanonicalUnit $canonicalUnit,
        string $valueInCanonical,
        string $valueSi,
        QuantityBasis $basis,
        bool $isDeductible,
        bool $alreadyNormalizedToBase,
        int $scale,
    ): NormalizedQuantity {
        $isNegative = bccomp($valueInCanonical, '0', $scale) < 0;
        $isSummable = ! $isDeductible && ! $isNegative;
        $exclusionReason = match (true) {
            $isDeductible => 'deductible',
            $isNegative => 'negative_quantity',
            default => null,
        };

        return new NormalizedQuantity(
            rawQuantity: $rawQuantity,
            normalizedInputQuantity: $normalizedInput,
            unitRaw: $unitRaw,
            unitBase: $unitBase,
            declaredMultiplier: $declaredMultiplier,
            appliedMultiplier: $appliedMultiplier,
            canonicalUnit: $canonicalUnit,
            canonicalUnitCode: $canonicalUnit->canonicalUnitCode,
            unitId: $canonicalUnit->unitId,
            dimension: $canonicalUnit->dimension,
            baseSiUnit: $canonicalUnit->baseSiUnit,
            valueInCanonicalUnit: $valueInCanonical,
            valueSi: $valueSi,
            basis: $basis,
            isDeductible: $isDeductible,
            isSummable: $isSummable,
            alreadyNormalizedToBase: $alreadyNormalizedToBase,
            exclusionReason: $exclusionReason,
        );
    }

    /**
     * @param  numeric-string|null  $normalizedInput
     * @param  numeric-string  $declaredMultiplier
     */
    private function nonSummableResult(
        ?string $rawQuantity,
        ?string $normalizedInput,
        string $unitRaw,
        ?string $unitBase,
        string $declaredMultiplier,
        ?CanonicalUnit $canonicalUnit,
        QuantityBasis $basis,
        bool $isDeductible,
        bool $alreadyNormalizedToBase,
        string $exclusionReason,
    ): NormalizedQuantity {
        return new NormalizedQuantity(
            rawQuantity: $rawQuantity,
            normalizedInputQuantity: $normalizedInput,
            unitRaw: $unitRaw,
            unitBase: $unitBase,
            declaredMultiplier: $declaredMultiplier,
            appliedMultiplier: '1',
            canonicalUnit: $canonicalUnit,
            canonicalUnitCode: $canonicalUnit?->canonicalUnitCode,
            unitId: $canonicalUnit !== null ? $canonicalUnit->unitId : 0,
            dimension: $canonicalUnit?->dimension,
            baseSiUnit: $canonicalUnit?->baseSiUnit,
            valueInCanonicalUnit: null,
            valueSi: null,
            basis: $basis,
            isDeductible: $isDeductible,
            isSummable: false,
            alreadyNormalizedToBase: $alreadyNormalizedToBase,
            exclusionReason: $exclusionReason,
        );
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    private function multiplyExact(string $left, string $right, int $minScale): string
    {
        $scale = max($minScale, self::decimalPlaces($left) + self::decimalPlaces($right));

        return CanonicalUnit::trimTrailingZeros(bcmul($left, $right, $scale));
    }

    private static function decimalPlaces(string $numeric): int
    {
        $dotPos = strpos($numeric, '.');

        return $dotPos === false ? 0 : strlen($numeric) - $dotPos - 1;
    }
}
