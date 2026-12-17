<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Totals;

use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Support\Numbers\EstimateBcMath;

final readonly class CostCoverageVerifier
{
    private const string MIN_COST_COVERAGE = '0.85';

    /**
     * @param  numeric-string  $itemSum
     */
    private function __construct(
        public string $itemSum,
        public bool $hasItemsWithPrice,
        private bool $hasItemsWithBasePriceOnly,
        private bool $hasItemsWithoutAmount,
    ) {}

    /** @param  list<VerifiableRow>  $rows */
    public static function fromRows(array $rows): self
    {
        $itemSum = '0.00';
        $hasItemsWithPrice = false;
        $hasItemsWithBasePriceOnly = false;
        $hasItemsWithoutAmount = false;

        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item || TotalClassifier::isReturnableLabel($row->name)) {
                continue;
            }
            $val = EstimateBcMath::parse($row->totalPriceCurr);
            if ($val !== null) {
                $itemSum = EstimateBcMath::add($itemSum, EstimateBcMath::roundMoney($val), EstimateBcMath::MONEY_PRECISION);
                $hasItemsWithPrice = true;
            } elseif (EstimateBcMath::parse($row->totalPriceBase) !== null) {
                $hasItemsWithBasePriceOnly = true;
            } else {
                $hasItemsWithoutAmount = true;
            }
        }

        return new self($itemSum, $hasItemsWithPrice, $hasItemsWithBasePriceOnly, $hasItemsWithoutAmount);
    }

    /**
     * @param  numeric-string|null  $resolvedGrandTotal
     * @param  numeric-string|null  $declaredCompRaw
     */
    public function verify(
        VerifiableEstimate $estimate,
        ?CalcMethod $calcMethod,
        ClassifiedTotals $footer,
        ?string $preTaxValueRaw,
        ?string $resolvedGrandTotal,
        ?string $declaredCompRaw,
        bool $scaleThousandDetected,
        VerificationAccumulator $out,
    ): void {
        $itemSum = $this->itemSum;
        if (! $this->hasItemsWithPrice && $this->hasItemsWithBasePriceOnly && ! $this->hasItemsWithoutAmount && $calcMethod === CalcMethod::BaseIndex
            && $estimate->passport->estimateType !== EstimateType::SummaryCertificate) {
            // БИМ с индексацией в концовке: позиции законно содержат только базисные суммы,
            // а итог заявлен в текущих ценах. Без индекса уровни цен несравнимы, и нулевая «текущая» сумма
            // позиций ложно блокировала бы публикацию. Полноту тогда подтверждает только манифест позиций;
            // без точного манифеста смета уходит на проверку (CanonicalEstimateDocument::withCheckedCoverage).
            $out->record(new VerificationDiagnostic(
                code: 'cost_coverage_unverified',
                level: 3,
                severity: 'info',
                message: 'Позиции содержат только базисные суммы: покрытие стоимости не проверяется деньгами.',
                nonReaskable: true,
            ));
        } elseif (! $scaleThousandDetected && $estimate->passport->estimateType !== EstimateType::SummaryCertificate
            && ($this->hasItemsWithPrice || $estimate->passport->estimateType?->hasCostTotals() === true)) {
            $target = self::costCoverageTarget(
                EstimateBcMath::parse($preTaxValueRaw),
                EstimateBcMath::parse($estimate->totalAmount) ?? $resolvedGrandTotal,
                $footer->vatLines,
                $declaredCompRaw,
            );
            if (bccomp($target, '0', 2) > 0 && bccomp($itemSum, EstimateBcMath::mul($target, self::MIN_COST_COVERAGE), 4) < 0) {
                $out->record(new VerificationDiagnostic(
                    code: 'cost_coverage_shortfall',
                    nonReaskable: true,
                    level: 3,
                    severity: 'error',
                    message: "Потеря стоимости более 15%: сумма позиций {$itemSum}, заявлено до налогов {$target}.",
                    expected: $target,
                    actual: $itemSum,
                    delta: EstimateBcMath::sub($target, $itemSum, 2),
                ));
            }
        }
    }

    /**
     * Промежуточный итог может относиться только к извлечённому разделу.
     * Сравниваем его с общим итогом за вычетом НДС и компенсации, без повторного учёта дочерних строк НДС.
     *
     * @param  ?numeric-string  $subtotal
     * @param  ?numeric-string  $gross
     * @param  list<array{node: VerifiableTotal, category: string}>  $vatLines
     * @param  ?numeric-string  $compensation
     * @return numeric-string
     */
    private static function costCoverageTarget(?string $subtotal, ?string $gross, array $vatLines, ?string $compensation): string
    {
        if ($gross === null) {
            return $subtotal ?? '0';
        }

        $net = EstimateBcMath::sub($gross, $compensation ?? '0', 2);
        $vatIds = [];
        foreach ($vatLines as ['node' => $node]) {
            $vatIds[$node->nodeId] = true;
        }
        foreach ($vatLines as ['node' => $node]) {
            if ($node->parentId === null || ! isset($vatIds[$node->parentId])) {
                $net = EstimateBcMath::sub($net, EstimateBcMath::parse($node->value) ?? '0', 2);
            }
        }

        return EstimateBcMath::max($subtotal ?? '0', $net);
    }
}
