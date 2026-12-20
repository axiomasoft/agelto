<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Demand;

/**
 * Пакетно прочитанная запись `prc_estimate_items` вместе с её ресурсами, разделом и видом работ.
 */
final readonly class DemandEstimateItemRecord
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $quality
     * @param  array<string, mixed>  $analysisProvenance
     * @param  list<DemandEstimateResourceRecord>  $resources
     */
    public function __construct(
        public int $id,
        public int $estimateId,
        public ?int $sectionId,
        public ?string $sectionTitle,
        public ?int $workTypeId,
        public ?string $workTypeTitle,
        public int $rowIndex,
        public ?string $sourcePositionNumber,
        public ?string $code,
        public string $name,
        public ?string $unit,
        public ?string $unitBase,
        public ?string $unitMultiplier,
        public ?string $quantity,
        public ?string $unitPriceBase,
        public ?string $unitPriceCurr,
        public ?string $totalPriceBase,
        public ?string $totalPriceCurr,
        public array $attributes = [],
        public array $quality = [],
        public array $analysisProvenance = [],
        public array $resources = [],
    ) {}

    public function isDeductible(): bool
    {
        return ($this->attributes['is_deductible'] ?? false) === true;
    }

    public function hasUnitMultiplierMismatch(): bool
    {
        $validator = $this->quality['validator'] ?? null;
        if (! is_array($validator)) {
            return false;
        }

        $reasons = $validator['reasons'] ?? null;
        if (! is_array($reasons)) {
            return false;
        }

        return in_array('unit_multiplier_mismatch', $reasons, true);
    }

    public function isCumulativeSummaryRow(): bool
    {
        return array_key_exists('amount_since_start', $this->attributes)
            || array_key_exists('amount_since_year_start', $this->attributes)
            || array_key_exists('amount_reporting_period', $this->attributes);
    }

    public function hasEquipmentCosts(): bool
    {
        return ($this->attributes['equipment_transport_cost'] ?? null) !== null
            || ($this->attributes['equipment_zsr_cost'] ?? null) !== null;
    }
}
