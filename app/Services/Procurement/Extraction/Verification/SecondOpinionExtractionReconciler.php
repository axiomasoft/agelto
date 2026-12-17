<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\RowType;
use App\Repositories\Procurement\Ai\VerificationContextBuilder;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Support\Numbers\EstimateBcMath;

/**
 * Детерминированная сверка первичного результата извлечения сметы и независимого второго мнения.
 * Никогда молча не отбрасывает несогласованные данные — выбирает более полный/валидный вариант и
 * выставляет `needs_review = true`, если расхождение сохранилось.
 *
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 * @phpstan-import-type AttachedResult from AttachedEstimateContract
 *
 * @phpstan-type ReconcilerItemSignature array{
 *     name: string,
 *     code: string,
 *     quantity: ?numeric-string,
 * }
 * @phpstan-type ReconcilerEstimateSummary array{
 *     ordinal: int,
 *     is_vor: bool,
 *     has_prices: bool,
 *     calc_method: ?string,
 *     total_rows: int,
 *     item_count: int,
 *     resolved_grand_total: ?numeric-string,
 *     resolved_base_total: ?numeric-string,
 *     section_titles: list<string>,
 *     items: list<ReconcilerItemSignature>,
 * }
 */
final readonly class SecondOpinionExtractionReconciler
{
    private const string TOTAL_AGREEMENT_TOLERANCE = '0.05';

    private const string QUANTITY_AGREEMENT_TOLERANCE = '0.0001';

    /**
     * Единая точка верификации канонической сметы с кешированием кросс-документного контекста.
     *
     * @param  AttachedEstimate  $estimate
     * @param  array<string, VerificationContext>  $contextCache
     */
    public function verifyCanonicalEstimate(
        array $estimate,
        AttachedEstimateContract $contract,
        VerificationContextBuilder $contextBuilder,
        int $documentVersionId,
        ?ExtractionArithmeticPolicy $arithmetic,
        ?string $analysisTrack,
        array &$contextCache,
    ): VerificationResult {
        $passport = $estimate['passport'] ?? null;
        $rawType = is_array($passport) ? ($passport['estimate_type'] ?? null) : null;
        $estType = is_string($rawType)
            ? (VerifiableEstimate::estimateTypeFromSubtype($rawType) ?? EstimateType::tryFrom($rawType))
            : null;
        $periodStart = is_array($passport) && is_string($passport['period_start'] ?? null) ? $passport['period_start'] : null;
        $ctxKey = ($estType !== null ? $estType->value : '').'|'.($periodStart ?? '');
        $ctx = $contextCache[$ctxKey] ??= $contextBuilder->buildForDocumentVersion(
            documentVersionId: $documentVersionId,
            arithmetic: $arithmetic,
            currentEstimateType: $estType,
            currentPeriodStart: $periodStart,
        );

        return $contract->verifyEstimate($estimate, $arithmetic, context: $ctx, analysisTrack: $analysisTrack);
    }

    /**
     * @param  AttachedResult  $primary
     * @param  AttachedResult  $secondOpinion
     * @return array{
     *     adopted: 'primary'|'second',
     *     canonical: AttachedResult,
     *     needs_review: bool,
     *     branch_reason: ?string,
     *     reask_reason: string,
     *     second_opinion: array{
     *         status: string, primary_model: string, second_model: string, adopted: 'primary'|'second',
     *         agreed: bool, agreement_reason: string, primary_status: string, second_status: string,
     *         primary_total: ?string, second_total: ?string, primary_rows: int, second_rows: int,
     *         primary_estimates: int, second_estimates: int
     *     },
     * }
     */
    public function reconcile(
        array $primary,
        array $secondOpinion,
        AttachedEstimateContract $contract,
        VerificationContextBuilder $contextBuilder,
        int $documentVersionId,
        ?ExtractionArithmeticPolicy $arithmetic,
        ?string $analysisTrack,
        string $primaryModel,
        string $secondModel,
    ): array {
        $primaryEval = $this->evaluate($primary, $contract, $contextBuilder, $documentVersionId, $arithmetic, $analysisTrack);
        $secondEval = $this->evaluate($secondOpinion, $contract, $contextBuilder, $documentVersionId, $arithmetic, $analysisTrack);

        $adoptSecond = $this->isSecondBetter($primaryEval, $secondEval);
        $chosen = $adoptSecond ? $secondEval : $primaryEval;
        $chosenCanonical = $adoptSecond ? $secondOpinion : $primary;

        $agreement = $this->documentsAgree($primaryEval, $secondEval);
        $totalsAgree = $agreement['agreed'];
        $cleanChosen = $chosen['non_valid_count'] === 0 && ! $chosen['has_discrepancy'] && $chosen['unreadable_rows'] === 0;

        $needsReview = ! $cleanChosen || ! $totalsAgree;
        $branchReason = match (true) {
            ! $cleanChosen && ! $totalsAgree => 'second_opinion_conflict',
            ! $cleanChosen => $chosen['has_discrepancy'] ? 'arithmetic_discrepancy_flagged' : 'second_opinion_still_uncertain',
            ! $totalsAgree => 'second_opinion_conflict',
            default => null,
        };

        return [
            'adopted' => $adoptSecond ? 'second' : 'primary',
            'canonical' => $chosenCanonical,
            'needs_review' => $needsReview,
            'branch_reason' => $branchReason,
            'reask_reason' => $cleanChosen && $totalsAgree ? 'second_opinion_resolved' : ($branchReason ?? 'second_opinion_conflict'),
            'second_opinion' => [
                'status' => $needsReview ? 'review_required' : 'confirmed',
                'primary_model' => $primaryModel,
                'second_model' => $secondModel,
                'adopted' => $adoptSecond ? 'second' : 'primary',
                'agreed' => $totalsAgree && ($chosen['non_valid_count'] === 0),
                'agreement_reason' => $agreement['reason'],
                'primary_status' => $primaryEval['summary_status'],
                'second_status' => $secondEval['summary_status'],
                'primary_total' => $primaryEval['resolved_grand_total'],
                'second_total' => $secondEval['resolved_grand_total'],
                'primary_rows' => $primaryEval['row_count'],
                'second_rows' => $secondEval['row_count'],
                'primary_estimates' => count($primaryEval['estimates']),
                'second_estimates' => count($secondEval['estimates']),
            ],
        ];
    }

    /**
     * @param  AttachedResult  $canonical
     * @return array{
     *     valid_count: int,
     *     non_valid_count: int,
     *     incomplete_count: int,
     *     item_count: int,
     *     has_discrepancy: bool,
     *     unreadable_rows: int,
     *     error_count: int,
     *     total_delta_abs: numeric-string,
     *     row_count: int,
     *     resolved_grand_total: ?string,
     *     summary_status: string,
     *     estimates: list<ReconcilerEstimateSummary>,
     * }
     */
    private function evaluate(
        array $canonical,
        AttachedEstimateContract $contract,
        VerificationContextBuilder $contextBuilder,
        int $documentVersionId,
        ?ExtractionArithmeticPolicy $arithmetic,
        ?string $analysisTrack,
    ): array {
        $validCount = 0;
        $nonValidCount = 0;
        $incompleteCount = 0;
        $itemCount = 0;
        $hasDiscrepancy = false;
        $unreadableRows = 0;
        $errorCount = 0;
        $deltaAbs = '0.00';
        $rowCount = 0;
        $grandTotalAcc = null;
        $estimateSummaries = [];
        $cache = [];

        foreach ($canonical['estimates'] as $estimate) {
            $rows = $estimate['rows'];
            $rowCount += count($rows);
            $sectionTitles = [];
            $itemSignatures = [];
            $baseSum = null;
            $baseRowsCount = 0;
            $hasPrices = false;

            foreach ($rows as $row) {
                if (isset($row['quality'])) {
                    $unreadableRows++;
                }
                $rowType = $row['row_type'];
                if ($rowType === RowType::SectionHeader->value || $rowType === RowType::SubsectionHeader->value) {
                    $sectionTitles[] = $this->normalizeText((string) $row['name']);

                    continue;
                }
                if ($rowType === RowType::Item->value || $rowType === RowType::SummaryRow->value) {
                    $hasPrices = $hasPrices || isset($row['total_price_curr']) || isset($row['unit_price_curr'])
                        || isset($row['total_price_base']) || isset($row['unit_price_base']);
                    $qtyParsed = EstimateBcMath::parse($row['quantity'] ?? null);
                    if ($qtyParsed !== null && ($row['is_deductible'] ?? false) === true && bccomp($qtyParsed, '0', EstimateBcMath::QUANTITY_PRECISION) > 0) {
                        $qtyParsed = EstimateBcMath::mul($qtyParsed, '-1', EstimateBcMath::QUANTITY_PRECISION);
                    }
                    $itemSignatures[] = [
                        'name' => $this->normalizeText((string) $row['name']),
                        'code' => $this->normalizeText((string) ($row['code'] ?? '')),
                        'quantity' => $qtyParsed,
                    ];
                    if ($rowType === RowType::Item->value && ($baseVal = EstimateBcMath::parse($row['total_price_base'] ?? null)) !== null) {
                        $signedBase = ($row['is_deductible'] ?? false) === true && bccomp($baseVal, '0', 2) > 0
                            ? EstimateBcMath::mul($baseVal, '-1', 2)
                            : $baseVal;
                        $baseSum = EstimateBcMath::add($baseSum ?? '0.00', EstimateBcMath::roundMoney($signedBase), 2);
                        $baseRowsCount++;
                    }
                }
            }

            $passport = $estimate['passport'] ?? null;
            $rawType = is_array($passport) ? ($passport['estimate_type'] ?? null) : null;
            $estType = is_string($rawType)
                ? (VerifiableEstimate::estimateTypeFromSubtype($rawType) ?? EstimateType::tryFrom($rawType))
                : null;
            $rawCalcMethod = is_array($passport) && is_string($passport['calc_method'] ?? null)
                ? (CalcMethod::tryFrom($passport['calc_method'])->value ?? trim($passport['calc_method']))
                : null;

            $verification = $this->verifyCanonicalEstimate(
                estimate: $estimate,
                contract: $contract,
                contextBuilder: $contextBuilder,
                documentVersionId: $documentVersionId,
                arithmetic: $arithmetic,
                analysisTrack: $analysisTrack,
                contextCache: $cache,
            );
            if ($verification->status === EstimateValidationStatus::Valid && ! $verification->hasMonetaryDiscrepancy()) {
                $validCount++;
            } else {
                $nonValidCount++;
            }
            if ($verification->hasMonetaryDiscrepancy()) {
                $hasDiscrepancy = true;
            }
            if (self::isIncomplete($verification)) {
                $incompleteCount++;
            }
            $itemCount += count($itemSignatures);
            if ($verification->hasCode('model_unreadable_fields') && $unreadableRows === 0) {
                $unreadableRows++;
            }
            foreach ($verification->diagnostics as $diag) {
                if ($diag->severity === 'error') {
                    $errorCount++;
                }
            }
            if ($verification->grandTotalDelta !== null && ($parsedDelta = EstimateBcMath::parse($verification->grandTotalDelta)) !== null) {
                $deltaAbs = EstimateBcMath::add($deltaAbs, EstimateBcMath::abs($parsedDelta, 2), 2);
            }
            $estResolvedTotal = $verification->resolvedGrandTotal !== null
                ? EstimateBcMath::parse($verification->resolvedGrandTotal)
                : null;
            // ВОР проходит только проверки объёмов, и верификатор не выбирает для неё итог.
            // Без этого ВОР с ценами ошибочно считалась бы «без цен», и разные суммы не сверялись.
            if ($estType === EstimateType::BillOfQuantities && ($estimate['totals'] !== [] || isset($estimate['total_amount']))) {
                $estResolvedTotal ??= (new EstimateArithmeticVerifier)->resolveAuthoritativeGrandTotalFromRaw(
                    $estimate['totals'],
                    $estimate['total_amount'] ?? null,
                );
            }
            if ($estResolvedTotal !== null) {
                $estResolvedTotal = EstimateBcMath::roundMoney($estResolvedTotal);
                $grandTotalAcc = $grandTotalAcc === null
                    ? $estResolvedTotal
                    : EstimateBcMath::add($grandTotalAcc, $estResolvedTotal, 2);
            }

            $estimateSummaries[] = [
                'ordinal' => (int) $estimate['ordinal'],
                'is_vor' => $estType === EstimateType::BillOfQuantities,
                'has_prices' => $hasPrices,
                'calc_method' => $rawCalcMethod !== '' ? $rawCalcMethod : null,
                'total_rows' => count($rows),
                'item_count' => count($itemSignatures),
                'resolved_grand_total' => $estResolvedTotal,
                'resolved_base_total' => $baseRowsCount > 0 ? $baseSum : null,
                'section_titles' => $sectionTitles,
                'items' => $itemSignatures,
            ];
        }

        $summaryStatus = match (true) {
            $hasDiscrepancy => EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
            $nonValidCount > 0 => EstimateValidationStatus::Suspicious->value,
            default => EstimateValidationStatus::Valid->value,
        };

        return [
            'valid_count' => $validCount,
            'non_valid_count' => $nonValidCount,
            'incomplete_count' => $incompleteCount,
            'item_count' => $itemCount,
            'has_discrepancy' => $hasDiscrepancy,
            'unreadable_rows' => $unreadableRows,
            'error_count' => $errorCount,
            'total_delta_abs' => $deltaAbs,
            'row_count' => $rowCount,
            'resolved_grand_total' => $grandTotalAcc,
            'summary_status' => $summaryStatus,
            'estimates' => $estimateSummaries,
        ];
    }

    /**
     * @param  array{
     *     valid_count: int,
     *     non_valid_count: int,
     *     incomplete_count: int,
     *     item_count: int,
     *     has_discrepancy: bool,
     *     unreadable_rows: int,
     *     error_count: int,
     *     total_delta_abs: numeric-string,
     *     row_count: int,
     *     resolved_grand_total: ?string,
     *     summary_status: string,
     *     estimates: list<ReconcilerEstimateSummary>,
     * }  $primary
     * @param  array{
     *     valid_count: int,
     *     non_valid_count: int,
     *     incomplete_count: int,
     *     item_count: int,
     *     has_discrepancy: bool,
     *     unreadable_rows: int,
     *     error_count: int,
     *     total_delta_abs: numeric-string,
     *     row_count: int,
     *     resolved_grand_total: ?string,
     *     summary_status: string,
     *     estimates: list<ReconcilerEstimateSummary>,
     * }  $second
     */
    private function isSecondBetter(array $primary, array $second): bool
    {
        // Потеря позиций хуже любой арифметики: арифметика уходит на проверку, а неполная
        // смета блокирует публикацию всего документа (EstimatePublisher::assertComplete).
        if ($second['incomplete_count'] !== $primary['incomplete_count']) {
            return $second['incomplete_count'] < $primary['incomplete_count'];
        }
        // Счётчики ниже агрегированы по сметам. При разном числе смет вариант, потерявший
        // целую смету, выиграл бы их без заслуг. Поэтому сначала сравниваем покрытие.
        if (count($second['estimates']) !== count($primary['estimates'])) {
            if ($second['item_count'] !== $primary['item_count']) {
                return $second['item_count'] > $primary['item_count'];
            }

            return count($second['estimates']) > count($primary['estimates']);
        }
        if ($second['non_valid_count'] !== $primary['non_valid_count']) {
            return $second['non_valid_count'] < $primary['non_valid_count'];
        }
        if ($second['has_discrepancy'] !== $primary['has_discrepancy']) {
            return ! $second['has_discrepancy'];
        }
        if ($second['error_count'] !== $primary['error_count']) {
            return $second['error_count'] < $primary['error_count'];
        }
        if ($second['unreadable_rows'] !== $primary['unreadable_rows']) {
            return $second['unreadable_rows'] < $primary['unreadable_rows'];
        }
        $deltaCmp = bccomp($second['total_delta_abs'], $primary['total_delta_abs'], 2);
        if ($deltaCmp !== 0) {
            return $deltaCmp < 0;
        }
        if ($second['row_count'] !== $primary['row_count']) {
            return $second['row_count'] > $primary['row_count'];
        }

        return false;
    }

    /**
     * Признаки неполного извлечения, совпадающие с гейтом публикации: нет позиций,
     * потеря стоимости более 15% или позиций меньше, чем в независимом манифесте (rows_expected).
     */
    private static function isIncomplete(VerificationResult $verification): bool
    {
        if ($verification->hasCode('no_item_rows') || $verification->hasCode('cost_coverage_shortfall')) {
            return true;
        }
        foreach ($verification->diagnosticsByCode('completeness_mismatch') as $diag) {
            if (is_numeric($diag->delta) && (int) $diag->delta < 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{estimates: list<ReconcilerEstimateSummary>}  $primary
     * @param  array{estimates: list<ReconcilerEstimateSummary>}  $second
     * @return array{agreed: bool, reason: string}
     */
    private function documentsAgree(array $primary, array $second): array
    {
        $pEstimates = $primary['estimates'];
        $sEstimates = $second['estimates'];
        if ($pEstimates === [] || count($pEstimates) !== count($sEstimates)) {
            return ['agreed' => false, 'reason' => 'estimate_count_mismatch'];
        }

        foreach ($pEstimates as $idx => $pEst) {
            $sEst = $sEstimates[$idx] ?? null;
            if ($sEst === null || $sEst['ordinal'] !== $pEst['ordinal']) {
                return ['agreed' => false, 'reason' => 'estimate_ordinal_mismatch'];
            }
            if ($pEst['total_rows'] !== $sEst['total_rows'] || $pEst['item_count'] !== $sEst['item_count']) {
                return ['agreed' => false, 'reason' => 'row_count_mismatch'];
            }
            if ($pEst['section_titles'] !== $sEst['section_titles']) {
                return ['agreed' => false, 'reason' => 'section_mismatch'];
            }
            foreach ($pEst['items'] as $itemIdx => $pItem) {
                $sItem = $sEst['items'][$itemIdx] ?? null;
                if ($sItem === null || ! $this->itemsAgree($pItem, $sItem)) {
                    return ['agreed' => false, 'reason' => 'row_content_mismatch'];
                }
            }

            if ($pEst['calc_method'] !== null
                && $sEst['calc_method'] !== null
                && $pEst['calc_method'] !== $sEst['calc_method']) {
                return ['agreed' => false, 'reason' => 'calc_method_mismatch'];
            }

            $isPricelessVor = $pEst['is_vor']
                && $sEst['is_vor']
                && ! $pEst['has_prices'] && ! $sEst['has_prices']
                && $pEst['resolved_grand_total'] === null
                && $sEst['resolved_grand_total'] === null
                && $pEst['resolved_base_total'] === null
                && $sEst['resolved_base_total'] === null;
            if ($isPricelessVor) {
                continue;
            }

            if (! $this->totalsAgree($pEst['resolved_grand_total'], $sEst['resolved_grand_total'])) {
                return [
                    'agreed' => false,
                    'reason' => ($pEst['resolved_grand_total'] === null && $sEst['resolved_grand_total'] === null)
                        ? 'missing_totals'
                        : 'grand_total_mismatch',
                ];
            }

            if ($pEst['resolved_base_total'] !== null || $sEst['resolved_base_total'] !== null) {
                if (! $this->totalsAgree($pEst['resolved_base_total'], $sEst['resolved_base_total'])) {
                    return ['agreed' => false, 'reason' => 'base_total_mismatch'];
                }
            }
        }

        return ['agreed' => true, 'reason' => 'matched'];
    }

    /**
     * @param  ReconcilerItemSignature  $a
     * @param  ReconcilerItemSignature  $b
     */
    private function itemsAgree(array $a, array $b): bool
    {
        if ($a['name'] !== $b['name'] && ($a['code'] === '' || $a['code'] !== $b['code'])) {
            return false;
        }
        $qa = $a['quantity'];
        $qb = $b['quantity'];
        if ($qa === null && $qb === null) {
            return true;
        }
        if ($qa === null || $qb === null) {
            return false;
        }
        $diff = EstimateBcMath::abs(
            EstimateBcMath::sub($qa, $qb, EstimateBcMath::QUANTITY_PRECISION),
            EstimateBcMath::QUANTITY_PRECISION,
        );

        return bccomp($diff, self::QUANTITY_AGREEMENT_TOLERANCE, EstimateBcMath::QUANTITY_PRECISION) <= 0;
    }

    private function normalizeText(string $value): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($value)));
    }

    private function totalsAgree(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }
        $parsedA = EstimateBcMath::parse($a);
        $parsedB = EstimateBcMath::parse($b);
        if ($parsedA === null || $parsedB === null) {
            return false;
        }
        $diff = EstimateBcMath::abs(EstimateBcMath::sub($parsedA, $parsedB, 2), 2);

        return bccomp($diff, self::TOTAL_AGREEMENT_TOLERANCE, 2) <= 0;
    }
}
