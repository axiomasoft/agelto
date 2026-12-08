<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Enums\Procurement\Estimate\EstimateType;

/**
 * Контекст кросс-документной верификации (Уровень 4: КС-2↔ЛСР, КС-3↔КС-2, КС-3 t↔t-1, ВОР↔ЛСР, НМЦК)
 * и переопределения допусков для отдельных режимов.
 */
final readonly class VerificationContext
{
    /**
     * @param  list<VerifiableEstimate>  $pairedKs2Acts
     * @param  list<array{estimate_type: ?EstimateType, total_amount: ?string, is_duplicate: bool, is_primary?: bool}>  $procurementEstimates
     */
    public function __construct(
        public ?VerifiableEstimate $pairedLsr = null,
        public array $pairedKs2Acts = [],
        public ?VerifiableEstimate $previousKs3 = null,
        public ?string $ks3DirectCostsWithoutKs2 = null,
        public ?string $procurementInitialPrice = null,
        public array $procurementEstimates = [],
        public bool $checkRequiredFields = false,
        public bool $checkRowIndexMonotonicity = false,
        public ?string $overrideLineToleranceRub = null,
        public ?string $overrideCoefficientToleranceRub = null,
        public ?string $overrideSectionToleranceRub = null,
    ) {}
}
