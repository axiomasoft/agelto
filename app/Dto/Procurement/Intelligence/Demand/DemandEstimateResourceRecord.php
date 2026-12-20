<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Demand;

use App\Enums\Procurement\Estimate\ResourceType;

/**
 * Пакетно прочитанная запись `prc_estimate_resources` из `DemandEstimateReadRepository`.
 */
final readonly class DemandEstimateResourceRecord
{
    /**
     * @param  array<string, mixed>  $analysisProvenance
     */
    public function __construct(
        public int $id,
        public int $itemId,
        public ResourceType $resourceType,
        public bool $isDeductible,
        public ?string $code,
        public string $name,
        public ?string $unit,
        public ?string $unitBase,
        public ?string $unitMultiplier,
        public ?string $quantity,
        public ?string $priceBase,
        public ?string $priceCurr,
        public ?string $transportCost,
        public ?string $zsrCost,
        public array $analysisProvenance = [],
    ) {}
}
