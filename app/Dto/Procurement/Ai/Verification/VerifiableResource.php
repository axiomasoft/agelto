<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Enums\Procurement\Estimate\ResourceType;

/**
 * Ресурс позиции сметы (ОЗП / ЗПМ / ЭМ / МАТ / ОБ / перевозка) для Уровня 1 верификации.
 */
final readonly class VerifiableResource
{
    /**
     * @param  list<VerifiableModifier>  $modifiers
     */
    public function __construct(
        public ResourceType $resourceType,
        public string $name,
        public ?string $code = null,
        public ?string $unit = null,
        public ?string $quantity = null,
        public ?string $normConsumption = null,
        public ?string $priceBase = null,
        public ?string $priceCurr = null,
        public ?string $totalBase = null,
        public ?string $totalCurr = null,
        public ?string $indexCode = null,
        public ?string $indexValue = null,
        public bool $isDeductible = false,
        public bool $isUnaccounted = false,
        public bool $isMachinistSalary = false,
        public ?string $transportCost = null,
        public ?string $zsrCost = null,
        public ?string $haulDistanceKm = null,
        public array $modifiers = [],
    ) {}
}
