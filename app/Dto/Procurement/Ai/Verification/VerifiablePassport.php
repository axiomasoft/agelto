<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\TaxRegime;

/**
 * Паспортные метаданные сметы, определяющие режим верификации (метод, налоги 2026, тип документа, дата ФРСН).
 */
final readonly class VerifiablePassport
{
    public function __construct(
        public ?EstimateType $estimateType = null,
        public ?EstimateFormVariant $formVariant = null,
        public ?CalcMethod $calcMethod = null,
        public ?TaxRegime $taxRegime = null,
        public ?string $vatRate = null,
        public ?string $inputVatCompensationAmount = null,
        public ?int $baseYear = null,
        public ?string $frsnDate = null,
        public ?string $documentDate = null,
        public ?string $periodStart = null,
        public ?string $periodEnd = null,
        public int $unitScaleRub = 1,
        public ?int $rowsExpected = null,
        public ?string $regulatoryBase = null,
        public ?string $analysisTrack = null,
        public bool $incompleteArpsResources = false,
        public bool $isCorrectionEstimate = false,
    ) {}
}
