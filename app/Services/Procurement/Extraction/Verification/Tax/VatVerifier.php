<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Tax;

use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\Totals\ClassifiedTotals;
use App\Services\Procurement\Extraction\Verification\Totals\ReturnableVerifier;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 * @phpstan-import-type FooterComponents from ClassifiedTotals
 */
final readonly class VatVerifier
{
    /**
     * @param  numeric-string  $subtotal
     * @param  numeric-string|null  $declaredGrand
     * @param  numeric-string|null  $returnableVal
     * @param  numeric-string  $tol
     * @param  list<array{node: VerifiableTotal, category: string}>  $vatLines
     */
    private function __construct(
        private string $subtotal,
        private ?string $declaredGrand,
        private ?string $returnableVal,
        private string $tol,
        private array $vatLines,
        private VerificationAccumulator $out,
    ) {}

    /**
     * Полная проверка концовки по всем 5 налоговым режимам 425-ФЗ (2026) (`04 §5.3`).
     *
     * @param  FooterComponents  $components
     * @param  numeric-string|null  $fallbackSubtotal
     * @param  VerifierConfig  $cfg
     * @return array{computed_grand_total: ?numeric-string, delta: ?numeric-string}
     */
    public static function verify(
        TaxRegime $regime,
        VerifiablePassport $passport,
        ?CalcMethod $calcMethod,
        ClassifiedTotals $footer,
        array $components,
        ?string $fallbackSubtotal,
        array $cfg,
        VerificationAccumulator $out,
    ): array {
        $subtotal = $footer->subtotalNoVatLine !== null ? EstimateBcMath::parse($footer->subtotalNoVatLine->value) : $fallbackSubtotal;
        if ($subtotal === null) {
            return ['computed_grand_total' => null, 'delta' => null];
        }
        $subtotal = EstimateBcMath::roundMoney($subtotal);
        $declaredGrand = $footer->grandTotalLine !== null ? EstimateBcMath::parse($footer->grandTotalLine->value) : null;
        if ($declaredGrand !== null) {
            $declaredGrand = EstimateBcMath::roundMoney($declaredGrand);
        }
        $returnableVal = $footer->returnableLine !== null ? EstimateBcMath::parse($footer->returnableLine->value) : null;

        $tol = EstimateBcMath::max($cfg['line_rounding_tolerance_rub'], '0.02');
        $vatLines = $footer->vatLines;
        $vat = new self($subtotal, $declaredGrand, $returnableVal, $tol, $vatLines, $out);

        // Dispatch by tax regime BEFORE mixed-rate handling: mixed rates only apply when regime permits AND distinct rates exist.
        $allowMixedRates = count($vatLines) > 1
            && ! in_array($regime, [
                TaxRegime::UsnVat5,
                TaxRegime::UsnVat7,
                TaxRegime::UsnNoVatCompensation,
                TaxRegime::VatExemptNoCompensation,
            ], true)
            && count(array_unique(array_filter(array_map(
                static fn (array $entry): ?string => TaxRegimeResolver::extractVatRateFraction($entry['node'], $entry['category']),
                $vatLines,
            )))) > 1;

        if ($allowMixedRates) {
            return $vat->mixedRates();
        }

        return match ($regime) {
            TaxRegime::OsnoVat22 => $vat->standardRate($components['st149_exempt_deduction'] ?? '0.00'),
            TaxRegime::TransitionalVat20 => $vat->transitionalRate($passport),
            TaxRegime::ReducedVat10 => $vat->reducedRate(),
            TaxRegime::VatExemptNoCompensation => $vat->exempt(),
            TaxRegime::UsnNoVatCompensation, TaxRegime::UsnVat5, TaxRegime::UsnVat7 => UsnVerifier::verify(
                $regime, $passport, $calcMethod, $footer, $components, $cfg,
                $subtotal, $declaredGrand, $returnableVal, $tol, $out,
            ),
        };
    }

    /**
     * @return array{computed_grand_total: numeric-string, delta: ?numeric-string}
     */
    private function mixedRates(): array
    {
        $delta = null;

        $vatSum = '0.00';
        foreach ($this->vatLines as $entry) {
            $vNode = $entry['node'];
            $vVal = EstimateBcMath::parse($vNode->value);
            $vRate = TaxRegimeResolver::extractVatRateFraction($vNode, $entry['category']);
            if ($vVal === null) {
                continue;
            }
            $vatSum = EstimateBcMath::add($vatSum, EstimateBcMath::roundMoney($vVal), 2);
            if ($vNode->taxableBase !== null && $vRate !== null) {
                $base = EstimateBcMath::parse($vNode->taxableBase);
                if ($base !== null) {
                    $expectedVat = EstimateBcMath::roundMoney(EstimateBcMath::mul($base, $vRate));
                    if (! EstimateBcMath::withinTolerance($expectedVat, $vVal, $this->tol, 2)) {
                        $this->out->record(new VerificationDiagnostic(
                            code: 'vat_arithmetic_mismatch',
                            level: 3,
                            severity: 'error',
                            message: "Смешанный НДС «{$vNode->label}»: ожидалось {$expectedVat} ≠ {$vVal}.",
                            expected: $expectedVat,
                            actual: $vVal,
                            delta: EstimateBcMath::sub($vVal, $expectedVat, 2),
                        ));
                    }
                }
            }
        }
        $expectedTotal = EstimateBcMath::roundMoney(EstimateBcMath::add($this->subtotal, $vatSum));
        if ($this->declaredGrand !== null && ! EstimateBcMath::withinTolerance($expectedTotal, $this->declaredGrand, $this->tol, 2)) {
            $delta = EstimateBcMath::sub($this->declaredGrand, $expectedTotal, 2);
            $this->out->record(new VerificationDiagnostic(
                code: 'vat_arithmetic_mismatch',
                level: 3,
                severity: 'error',
                message: "Всего с НДС (смешанные ставки): {$this->subtotal} + {$vatSum} = {$expectedTotal} ≠ {$this->declaredGrand}.",
                expected: $expectedTotal,
                actual: $this->declaredGrand,
                delta: $delta,
            ));
        }

        return ['computed_grand_total' => $expectedTotal, 'delta' => $delta];
    }

    /**
     * @param  numeric-string  $exemptDeduction
     * @return array{computed_grand_total: numeric-string, delta: ?numeric-string}
     */
    private function standardRate(string $exemptDeduction): array
    {
        $delta = null;

        $taxableSubtotal = EstimateBcMath::max('0.00', EstimateBcMath::sub($this->subtotal, $exemptDeduction, 2), 2);
        $expectedVat22 = EstimateBcMath::roundMoney(EstimateBcMath::mul($taxableSubtotal, '0.22'));
        $expectedVat20 = EstimateBcMath::roundMoney(EstimateBcMath::mul($taxableSubtotal, '0.20'));
        $expectedTotal = EstimateBcMath::roundMoney(EstimateBcMath::add($this->subtotal, $expectedVat22));

        $vatAnalysis = self::reconcileOsnoVatLines($this->vatLines, '0.22', $this->tol, $this->out);
        $declaredVat = $vatAnalysis['declared_vat'];

        $isInertia20 = $declaredVat !== null
            && EstimateBcMath::withinTolerance($expectedVat20, $declaredVat, $this->tol, 2);

        if ($declaredVat !== null && ! EstimateBcMath::withinTolerance($expectedVat22, $declaredVat, $this->tol, 2)) {
            if ($isInertia20) {
                $this->out->record(new VerificationDiagnostic(
                    code: 'vat_rate_inertia_20_vs_22',
                    level: 3,
                    severity: 'warning',
                    message: "Инерция ставки НДС 20% вместо 22%: при базе {$this->subtotal} получено {$declaredVat} (20%), ожидалось {$expectedVat22} (22%).",
                    expected: $expectedVat22,
                    actual: $declaredVat,
                    delta: EstimateBcMath::sub($declaredVat, $expectedVat22, 2),
                    nonReaskable: true,
                ));
            } else {
                $this->out->record(new VerificationDiagnostic(
                    code: 'vat_arithmetic_mismatch',
                    level: 3,
                    severity: 'error',
                    message: "НДС 22%: от базы {$this->subtotal} ожидалось {$expectedVat22} ≠ {$declaredVat}.",
                    expected: $expectedVat22,
                    actual: $declaredVat,
                    delta: EstimateBcMath::sub($declaredVat, $expectedVat22, 2),
                ));
            }
        }

        if ($this->declaredGrand !== null && ! EstimateBcMath::withinTolerance($expectedTotal, $this->declaredGrand, $this->tol, 2)) {
            ReturnableVerifier::checkReturnableDeductedFromTotal($expectedTotal, $this->declaredGrand, $this->returnableVal, $this->tol, $this->out);
            $totalWith20 = EstimateBcMath::roundMoney(EstimateBcMath::add($this->subtotal, $expectedVat20));
            $matchesInertia20Grand = $isInertia20 && EstimateBcMath::withinTolerance($totalWith20, $this->declaredGrand, $this->tol, 2);
            if (! $matchesInertia20Grand) {
                $delta = EstimateBcMath::sub($this->declaredGrand, $expectedTotal, 2);
                $this->out->record(new VerificationDiagnostic(
                    code: 'vat_arithmetic_mismatch',
                    level: 3,
                    severity: 'error',
                    message: "Всего с НДС 22%: ожидалось {$expectedTotal} ≠ {$this->declaredGrand}.",
                    expected: $expectedTotal,
                    actual: $this->declaredGrand,
                    delta: $delta,
                ));
            }
        }

        return ['computed_grand_total' => $expectedTotal, 'delta' => $delta];
    }

    /**
     * @return array{computed_grand_total: numeric-string, delta: ?numeric-string}
     */
    private function transitionalRate(VerifiablePassport $passport): array
    {
        $delta = null;

        $unsupportedRates = [];
        $supportedRate = null;
        foreach ($this->vatLines as $entry) {
            $printedRate = TaxRegimeResolver::extractVatRateFraction($entry['node'], $entry['category']);
            if ($printedRate !== null) {
                if (bccomp($printedRate, '0.20', 4) !== 0 && bccomp($printedRate, '0.22', 4) !== 0) {
                    $unsupportedRates[] = $printedRate;
                    $pctLabel = rtrim(rtrim(EstimateBcMath::mul($printedRate, '100', 2), '0'), '.');
                    $this->out->record(new VerificationDiagnostic(
                        code: 'vat_arithmetic_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "Переходный режим 20%→22%: недопустимая ставка НДС {$pctLabel}% в строке «{$entry['node']->label}» (допустимы 20% или 22%).",
                        expected: '20%',
                        actual: "{$pctLabel}%",
                    ));
                } else {
                    $supportedRate ??= $printedRate;
                }
            }
        }
        if ($this->vatLines === [] && $passport->vatRate !== null) {
            $passportFrac = TaxRegimeResolver::normalizeRateToFraction($passport->vatRate);
            if ($passportFrac !== null && bccomp($passportFrac, '0.20', 4) !== 0 && bccomp($passportFrac, '0.22', 4) !== 0) {
                $pctLabel = rtrim(rtrim(EstimateBcMath::mul($passportFrac, '100', 2), '0'), '.');
                $this->out->record(new VerificationDiagnostic(
                    code: 'vat_arithmetic_mismatch',
                    level: 3,
                    severity: 'error',
                    message: "Переходный режим 20%→22%: недопустимая ставка НДС {$pctLabel}% в паспорте (допустимы 20% или 22%).",
                    expected: '20%',
                    actual: "{$pctLabel}%",
                ));
            } elseif ($passportFrac !== null) {
                $supportedRate = $passportFrac;
            }
        }

        $rateFrac = $supportedRate ?? '0.20';

        $expectedVat = EstimateBcMath::roundMoney(EstimateBcMath::mul($this->subtotal, $rateFrac));
        $expectedTotal = EstimateBcMath::roundMoney(EstimateBcMath::add($this->subtotal, $expectedVat));

        $vatAnalysis = self::reconcileOsnoVatLines($this->vatLines, $rateFrac, $this->tol, $this->out);
        $declaredVat = $vatAnalysis['declared_vat'];
        if ($declaredVat !== null && $unsupportedRates === [] && ! EstimateBcMath::withinTolerance($expectedVat, $declaredVat, $this->tol, 2)) {
            $this->out->record(new VerificationDiagnostic(
                code: 'vat_arithmetic_mismatch',
                level: 3,
                severity: 'error',
                message: "Переходный НДС: от базы {$this->subtotal} ожидалось {$expectedVat} ≠ {$declaredVat}.",
                expected: $expectedVat,
                actual: $declaredVat,
                delta: EstimateBcMath::sub($declaredVat, $expectedVat, 2),
            ));
        }

        if ($this->declaredGrand !== null && ! EstimateBcMath::withinTolerance($expectedTotal, $this->declaredGrand, $this->tol, 2)) {
            // Detect wrong 2025->2026 indirect multiplier T_2025 * 1.01667 when rate is 22%!
            $wrongIndirect = EstimateBcMath::roundMoney(
                EstimateBcMath::mul(EstimateBcMath::roundMoney(EstimateBcMath::mul($this->subtotal, '1.20')), '1.01667'),
            );
            $code = (bccomp($rateFrac, '0.22', 4) === 0 && EstimateBcMath::withinTolerance($wrongIndirect, $this->declaredGrand, $this->tol, 2))
                ? 'vat_transitional_recalc_error'
                : 'vat_arithmetic_mismatch';
            $delta = EstimateBcMath::sub($this->declaredGrand, $expectedTotal, 2);
            $this->out->record(new VerificationDiagnostic(
                code: $code,
                level: 3,
                severity: 'error',
                message: $code === 'vat_transitional_recalc_error'
                    ? "Пересчёт 20%→22% выполнен через T_2025×1.01667 ({$this->declaredGrand}) вместо прямого S×1.22 ({$expectedTotal})."
                    : "Итого с переходным НДС: ожидалось {$expectedTotal} ≠ {$this->declaredGrand}.",
                expected: $expectedTotal,
                actual: $this->declaredGrand,
                delta: $delta,
            ));
        }

        return ['computed_grand_total' => $expectedTotal, 'delta' => $delta];
    }

    /**
     * @return array{computed_grand_total: numeric-string, delta: ?numeric-string}
     */
    private function reducedRate(): array
    {
        $delta = null;

        $vatNode = $this->vatLines[0]['node'] ?? null;
        $base10 = ($vatNode !== null && $vatNode->taxableBase !== null)
            ? (EstimateBcMath::parse($vatNode->taxableBase) ?? $this->subtotal)
            : $this->subtotal;
        $expectedVat = EstimateBcMath::roundMoney(EstimateBcMath::mul($base10, '0.10'));
        $expectedTotal = EstimateBcMath::roundMoney(EstimateBcMath::add($this->subtotal, $expectedVat));

        $declaredVat = $vatNode !== null ? EstimateBcMath::parse($vatNode->value) : null;
        if ($declaredVat !== null && ! EstimateBcMath::withinTolerance($expectedVat, $declaredVat, $this->tol, 2)) {
            $this->out->record(new VerificationDiagnostic(
                code: 'vat_arithmetic_mismatch',
                level: 3,
                severity: 'error',
                message: "Льготный НДС 10%: от базы {$base10} ожидалось {$expectedVat} ≠ {$declaredVat}.",
                expected: $expectedVat,
                actual: $declaredVat,
                delta: EstimateBcMath::sub($declaredVat, $expectedVat, 2),
            ));
        }

        if ($this->declaredGrand !== null && ! EstimateBcMath::withinTolerance($expectedTotal, $this->declaredGrand, $this->tol, 2)) {
            $delta = EstimateBcMath::sub($this->declaredGrand, $expectedTotal, 2);
            $this->out->record(new VerificationDiagnostic(
                code: 'vat_arithmetic_mismatch',
                level: 3,
                severity: 'error',
                message: "Всего со льготным НДС 10%: ожидалось {$expectedTotal} ≠ {$this->declaredGrand}.",
                expected: $expectedTotal,
                actual: $this->declaredGrand,
                delta: $delta,
            ));
        }

        return ['computed_grand_total' => $expectedTotal, 'delta' => $delta];
    }

    /**
     * @return array{computed_grand_total: numeric-string, delta: ?numeric-string}
     */
    private function exempt(): array
    {
        $delta = null;

        foreach ($this->vatLines as $entry) {
            $vVal = EstimateBcMath::parse($entry['node']->value);
            if ($vVal !== null && ! EstimateBcMath::withinTolerance('0.00', $vVal, $this->tol, 2)) {
                $this->out->record(new VerificationDiagnostic(
                    code: 'vat_arithmetic_mismatch',
                    level: 3,
                    severity: 'error',
                    message: "Смета без НДС: строка «{$entry['node']->label}» должна быть 0.00 ≠ {$vVal}.",
                    expected: '0.00',
                    actual: $vVal,
                    delta: $vVal,
                ));
            }
        }
        if ($this->declaredGrand !== null && ! EstimateBcMath::withinTolerance($this->subtotal, $this->declaredGrand, $this->tol, 2)) {
            ReturnableVerifier::checkReturnableDeductedFromTotal($this->subtotal, $this->declaredGrand, $this->returnableVal, $this->tol, $this->out);
            $delta = EstimateBcMath::sub($this->declaredGrand, $this->subtotal, 2);
            $this->out->record(new VerificationDiagnostic(
                code: 'vat_arithmetic_mismatch',
                level: 3,
                severity: 'error',
                message: "Смета без НДС: итог {$this->declaredGrand} ≠ базе {$this->subtotal}.",
                expected: $this->subtotal,
                actual: $this->declaredGrand,
                delta: $delta,
            ));
        }

        return ['computed_grand_total' => $this->subtotal, 'delta' => $delta];
    }

    /**
     * Reconciles all applicable VAT lines under uniform VAT regimes (respecting parent-child VAT hierarchy and taxable bases).
     *
     * @param  list<array{node: VerifiableTotal, category: string}>  $vatLines
     * @param  numeric-string  $expectedRateFrac
     * @param  numeric-string  $tol
     * @return array{declared_vat: ?numeric-string}
     */
    private static function reconcileOsnoVatLines(
        array $vatLines,
        string $expectedRateFrac,
        string $tol,
        VerificationAccumulator $out,
    ): array {
        if ($vatLines === []) {
            return ['declared_vat' => null];
        }

        $vatNodeIds = [];
        foreach ($vatLines as $entry) {
            $vatNodeIds[$entry['node']->nodeId] = true;
        }

        $topVatLines = [];
        /** @var array<string, list<VerifiableTotal>> $childrenByParent */
        $childrenByParent = [];
        /** @var array<string, VerifiableTotal> $nodeById */
        $nodeById = [];

        foreach ($vatLines as $entry) {
            $node = $entry['node'];
            $nodeById[$node->nodeId] = $node;
            if ($node->parentId !== null && isset($vatNodeIds[$node->parentId])) {
                $childrenByParent[$node->parentId][] = $node;
            } else {
                $topVatLines[] = $entry;
            }
        }

        // 1. Validate parent-child VAT aggregation when VAT summary node has child VAT lines.
        foreach ($childrenByParent as $parentId => $children) {
            $parentNode = $nodeById[$parentId] ?? null;
            $parentVal = $parentNode !== null ? EstimateBcMath::parse($parentNode->value) : null;
            if ($parentNode === null || $parentVal === null) {
                continue;
            }
            $childSum = '0.00';
            $hasChildVal = false;
            foreach ($children as $child) {
                $cVal = EstimateBcMath::parse($child->value);
                if ($cVal !== null) {
                    $childSum = EstimateBcMath::add($childSum, EstimateBcMath::roundMoney($cVal), 2);
                    $hasChildVal = true;
                }
            }
            if ($hasChildVal && ! EstimateBcMath::withinTolerance($childSum, $parentVal, $tol, 2)) {
                $out->record(new VerificationDiagnostic(
                    code: 'vat_arithmetic_mismatch',
                    level: 3,
                    severity: 'error',
                    message: "Сумма дочерних строк НДС ({$childSum}) ≠ итоговому узлу НДС «{$parentNode->label}» ({$parentVal}).",
                    expected: $childSum,
                    actual: $parentVal,
                    delta: EstimateBcMath::sub($parentVal, $childSum, 2),
                ));
            }
        }

        // 2. Validate every VAT line carrying an explicit printed taxableBase.
        foreach ($vatLines as $entry) {
            $vNode = $entry['node'];
            $vVal = EstimateBcMath::parse($vNode->value);
            if ($vVal === null || $vNode->taxableBase === null) {
                continue;
            }
            $base = EstimateBcMath::parse($vNode->taxableBase);
            if ($base === null) {
                continue;
            }
            $lineRate = TaxRegimeResolver::extractVatRateFraction($vNode, $entry['category']) ?? $expectedRateFrac;
            $expectedLineVat = EstimateBcMath::roundMoney(EstimateBcMath::mul($base, $lineRate));
            if (! EstimateBcMath::withinTolerance($expectedLineVat, $vVal, $tol, 2)) {
                $out->record(new VerificationDiagnostic(
                    code: 'vat_arithmetic_mismatch',
                    level: 3,
                    severity: 'error',
                    message: "НДС по строке «{$vNode->label}»: от базы {$base} ожидалось {$expectedLineVat} ≠ {$vVal}.",
                    expected: $expectedLineVat,
                    actual: $vVal,
                    delta: EstimateBcMath::sub($vVal, $expectedLineVat, 2),
                ));
            }
        }

        // 3. Sum top-level VAT lines (split sibling lines sum cleanly; duplicate lines sum to 2x and fail aggregate check).
        $accum = '0.00';
        $hasAny = false;
        foreach ($topVatLines as $entry) {
            $val = EstimateBcMath::parse($entry['node']->value);
            if ($val !== null) {
                $accum = EstimateBcMath::add($accum, EstimateBcMath::roundMoney($val), 2);
                $hasAny = true;
            }
        }

        return ['declared_vat' => $hasAny ? $accum : null];
    }

    /**
     * Прямой пересчёт переходного контракта 20% → 22% (`04 §5.3`):
     * СТРОГО `T_2026 = bcround(S * 1.22, 2)`, НЕ `T_2025 * 1.01667`!
     *
     * @param  numeric-string  $subtotalNoVat
     * @return array{vat: numeric-string, total: numeric-string}
     */
    public static function recalculateTransitionalVat20To22(string $subtotalNoVat): array
    {
        $vat = EstimateBcMath::roundMoney(EstimateBcMath::mul($subtotalNoVat, '0.22', EstimateBcMath::INTERMEDIATE_SCALE));
        $total = EstimateBcMath::roundMoney(EstimateBcMath::mul($subtotalNoVat, '1.22', EstimateBcMath::INTERMEDIATE_SCALE));

        return ['vat' => $vat, 'total' => $total];
    }

    /**
     * Выделение НДС из цены с НДС по расчётной ставке (`22/122`, `20/120`, `10/110`, `5/105`, `7/107`).
     *
     * @param  numeric-string  $grossAmount
     * @return numeric-string
     */
    public static function extractVatFromGross(string $grossAmount, TaxRegime $regime): string
    {
        [$num, $den] = match ($regime) {
            TaxRegime::OsnoVat22 => ['22', '122'],
            TaxRegime::TransitionalVat20 => ['20', '120'],
            TaxRegime::ReducedVat10 => ['10', '110'],
            TaxRegime::UsnVat5 => ['5', '105'],
            TaxRegime::UsnVat7 => ['7', '107'],
            TaxRegime::UsnNoVatCompensation, TaxRegime::VatExemptNoCompensation => ['0', '100'],
        };

        if ($num === '0') {
            return '0.00';
        }

        $numerator = EstimateBcMath::mul($grossAmount, $num, EstimateBcMath::INTERMEDIATE_SCALE);

        return EstimateBcMath::roundMoney(EstimateBcMath::div($numerator, $den, EstimateBcMath::INTERMEDIATE_SCALE));
    }
}
