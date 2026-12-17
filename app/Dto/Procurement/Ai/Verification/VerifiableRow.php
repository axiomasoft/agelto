<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Enums\Procurement\Estimate\RowType;

/**
 * Строка сметы / акта КС-2 / справки КС-3 / ВОР для 4-уровневой верификации.
 */
final readonly class VerifiableRow
{
    /**
     * @param  list<VerifiableModifier>  $modifiers
     * @param  list<VerifiableResource>  $resources
     * @param  array{reason: string, fields: list<string>}|null  $modelQuality
     */
    public function __construct(
        public int $rowIndex,
        public RowType $rowType,
        public string $name,
        public ?string $sourcePositionNumber = null,
        public ?string $code = null,
        public ?string $unit = null,
        public ?string $quantity = null,
        public ?string $unitPriceBase = null,
        public ?string $unitPriceCurr = null,
        public ?string $totalPriceBase = null,
        public ?string $totalPriceCurr = null,
        public ?string $indexCode = null,
        public ?string $indexValue = null,
        public ?string $sectionTitle = null,
        public ?string $workTypeName = null,
        public ?string $sourceLocation = null,
        public ?int $pageNumber = null,
        public bool $isDeductible = false,
        public ?string $vorFormula = null,
        public ?string $vorProjectLink = null,
        public ?string $equipmentTransportCost = null,
        public ?string $equipmentZsrCost = null,
        public array $modifiers = [],
        public array $resources = [],
        public ?string $ozpBase = null,
        public ?string $ozpCurr = null,
        public ?string $emBase = null,
        public ?string $emCurr = null,
        public ?string $zpmBase = null,
        public ?string $zpmCurr = null,
        public ?string $matBase = null,
        public ?string $matCurr = null,
        public ?string $directCostsCurr = null,
        public ?string $fotCurr = null,
        public ?string $nrRateBase = null,
        public ?string $nrCoeff = null,
        public ?string $nrRateApplied = null,
        public ?string $nrAmount = null,
        public ?int $nrTableItem = null,
        public ?string $spRateBase = null,
        public ?string $spCoeff = null,
        public ?string $spRateApplied = null,
        public ?string $spAmount = null,
        public ?string $nrSpBaseOverride = null,
        public ?string $loadPercent = null,
        public ?string $idlePercent = null,
        public ?string $haulDistanceKm = null,
        public ?bool $isUnaccountedMaterial = null,
        public ?bool $isEquipment = null,
        public ?bool $isTransportOrPrr = null,
        public ?bool $isRestoration = null,
        public ?bool $isPnr = null,
        public ?bool $isSubtotalSubsection = null,
        public ?string $ks3SinceStart = null,
        public ?string $ks3SinceYearStart = null,
        public ?string $ks3ReportingPeriod = null,
        public ?string $estimatePositionNo = null,
        public ?array $modelQuality = null,
    ) {}
}
