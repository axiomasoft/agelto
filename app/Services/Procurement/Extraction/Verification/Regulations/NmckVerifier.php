<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Regulations;

use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Support\Numbers\EstimateBcMath;

final readonly class NmckVerifier
{
    public static function verify(VerificationContext $ctx, VerificationAccumulator $out): void
    {
        if ($ctx->procurementInitialPrice !== null && $ctx->procurementEstimates !== []) {
            $nmckVariancePct = self::computeNmckVariance($ctx->procurementInitialPrice, $ctx->procurementEstimates);
            if ($nmckVariancePct !== null) {
                $out->nmckVariancePct = $nmckVariancePct;
                $out->metadata['nmck_variance_pct'] = $nmckVariancePct;
                // Отклонение НМЦК сохраняется только в диагностике и метаданных, без записи в notes.
                $out->diagnostics[] = new VerificationDiagnostic(
                    code: 'nmck_variance_recorded',
                    level: 4,
                    severity: 'info',
                    message: "Отклонение суммы основных смет от НМЦК: {$nmckVariancePct}%.",
                    delta: $nmckVariancePct,
                    nonReaskable: true,
                    context: ['nmck_variance_pct' => $nmckVariancePct],
                );
            }
        }
    }

    /**
     * Кросс-проверка НМЦК (`04 §5.4` п. 4):
     * суммирует `total_amount` только основных и недедуплицированных смет, исключая ВОР и справочные КС-3 при наличии ЛСР.
     *
     * @param  list<array{estimate_type: ?EstimateType, total_amount: ?string, is_duplicate: bool, is_primary?: bool}>  $estimates
     * @return numeric-string|null
     */
    public static function computeNmckVariance(string $initialPrice, array $estimates): ?string
    {
        $nmck = EstimateBcMath::parse($initialPrice);
        if ($nmck === null || bccomp($nmck, '0', EstimateBcMath::MONEY_PRECISION) <= 0) {
            return null;
        }

        $primaryNonDup = array_values(array_filter(
            $estimates,
            static fn (array $e): bool => ! $e['is_duplicate'] && ($e['is_primary'] ?? true),
        ));

        $hasEstimateBaseline = false;
        foreach ($primaryNonDup as $entry) {
            $type = $entry['estimate_type'];
            if ($type !== EstimateType::BillOfQuantities && $type !== EstimateType::SummaryCertificate && $type !== EstimateType::DefectList) {
                $hasEstimateBaseline = true;
                break;
            }
        }

        $sum = '0.00';
        $counted = 0;

        foreach ($primaryNonDup as $entry) {
            $type = $entry['estimate_type'];
            if ($type === EstimateType::BillOfQuantities || $type === EstimateType::DefectList) {
                continue;
            }
            if ($type === EstimateType::SummaryCertificate && $hasEstimateBaseline) {
                continue;
            }
            $amount = EstimateBcMath::parse($entry['total_amount']);
            if ($amount === null) {
                continue;
            }
            $sum = EstimateBcMath::add($sum, EstimateBcMath::roundMoney($amount), EstimateBcMath::MONEY_PRECISION);
            $counted++;
        }

        if ($counted === 0) {
            return null;
        }

        $diff = EstimateBcMath::sub($sum, $nmck, EstimateBcMath::INTERMEDIATE_SCALE);
        $pct = EstimateBcMath::div(
            EstimateBcMath::mul($diff, '100', EstimateBcMath::INTERMEDIATE_SCALE),
            $nmck,
            EstimateBcMath::INTERMEDIATE_SCALE,
        );

        return EstimateBcMath::roundMoney($pct);
    }
}
