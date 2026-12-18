<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Verification\Arithmetic\NrSpVerifier;
use App\Services\Procurement\Extraction\Verification\Arithmetic\RoundingPolicy;
use App\Services\Procurement\Extraction\Verification\Arithmetic\RowEquationVerifier;
use App\Services\Procurement\Extraction\Verification\Completeness\RequiredFieldsVerifier;
use App\Services\Procurement\Extraction\Verification\Completeness\SectionVerifier;
use App\Services\Procurement\Extraction\Verification\Regulations\Ks2Verifier;
use App\Services\Procurement\Extraction\Verification\Regulations\Ks3Verifier;
use App\Services\Procurement\Extraction\Verification\Regulations\NmckVerifier;
use App\Services\Procurement\Extraction\Verification\Regulations\RegulatoryAudit2026;
use App\Services\Procurement\Extraction\Verification\Results\RepairTargets;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\Results\VerificationResultFactory;
use App\Services\Procurement\Extraction\Verification\Tax\UsnCalculator;
use App\Services\Procurement\Extraction\Verification\Tax\VatVerifier;
use App\Services\Procurement\Extraction\Verification\Totals\GrandTotalResolver;
use App\Services\Procurement\Extraction\Verification\Totals\TotalsVerifier;
use App\Settings\EstimateParsingSettings;
use App\Support\Numbers\UnitNormalizer;

/**
 * Единый 4-уровневый детерминированный верификатор смет (нормативы РФ 2026:
 * Методика № 421/пр с Изм. 1–4 вкл. 42/пр, НР 812/пр и СП 774/пр в ред. 209/210/пр, ФЗ № 425-ФЗ).
 *
 * Все расчёты ведутся строго в PHP 8.6 BCMath (`scale = 16`, `RoundingMode::HalfAwayFromZero`) —
 * нулевой дрейф float.
 *
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 */
final readonly class EstimateArithmeticVerifier
{
    public const string VERSION = '2026.3';

    public const string ORDER_209_210_EFFECTIVE_DATE = RegulatoryAudit2026::ORDER_209_210_EFFECTIVE_DATE;

    public const string USN_DEFLATOR_2026 = '1.090';

    public const string USN_EXEMPT_THRESHOLD_2026 = '20000000.00';

    public const string USN_VAT_5_THRESHOLD_2026 = '272500000.00';

    public const string USN_VAT_7_THRESHOLD_2026 = '490500000.00';

    /** @var list<int> Пп. таблицы НР 812/пр (п. 27.1 в ред. 209/пр), для которых запрещены K=1.03/1.15. */
    public const array BANNED_NR_TABLE_ITEMS_209_PR = RegulatoryAudit2026::BANNED_NR_TABLE_ITEMS_209_PR;

    /** @var list<numeric-string> */
    public const array BANNED_NR_COEFFS_209_PR = RegulatoryAudit2026::BANNED_NR_COEFFS_209_PR;

    public function __construct(
        private QuantityFormulaEvaluator $formulaEvaluator = new QuantityFormulaEvaluator,
        private ?EstimateParsingSettings $settings = null,
        private ?ParsingDictionaryRepository $dictionaries = null,
    ) {}

    /**
     * Удобная обёртка для канонического массива `AttachedEstimate` (Трек 1 / 2a / 3).
     *
     * @param  AttachedEstimate  $estimate
     */
    public function verifyAttached(
        array $estimate,
        ?VerificationContext $context = null,
        ?string $analysisTrack = null,
    ): VerificationResult {
        return $this->verify(VerifiableEstimate::fromAttached($estimate, $analysisTrack), $context);
    }

    /**
     * Единый авторитетный выбор итоговой суммы сметы (04 §5.3 п. 1):
     * grand_total -> subtotal_with_compensation -> subtotal_no_vat -> legacy_total -> explicit total_amount.
     * Никогда не принимает за итог НДС, прямые затраты или произвольную последнюю строку подвала.
     *
     * @param  array<array-key, mixed>  $totalsInput  `totals.footer` (дерево) или плоский список узлов `AttachedTotal`
     * @return numeric-string|null
     */
    public function resolveAuthoritativeGrandTotalFromRaw(array $totalsInput, ?string $explicitTotalAmount = null): ?string
    {
        return GrandTotalResolver::fromRawTotals($totalsInput, $this->configuration()->resolveTotalLabelAliases(), $explicitTotalAmount);
    }

    /**
     * Полная 4-уровневая детерминированная верификация сметы.
     */
    public function verify(VerifiableEstimate $estimate, ?VerificationContext $context = null): VerificationResult
    {
        $ctx = $context ?? new VerificationContext;
        $rows = $estimate->rows;
        usort($rows, static fn (VerifiableRow $a, VerifiableRow $b): int => $a->rowIndex <=> $b->rowIndex);
        $out = new VerificationAccumulator;
        $passport = $estimate->passport;
        $isKs3 = $passport->estimateType === EstimateType::SummaryCertificate;
        if ($isKs3) {
            $out->metadata['non_additive_with_estimates'] = true;
        }

        RequiredFieldsVerifier::verify($passport, $rows, $ctx, $out);

        if ($passport->estimateType === EstimateType::BillOfQuantities) {
            $vor = new VorVerifier($this->formulaEvaluator, RoundingPolicy::QUANTITY_TOLERANCE);
            foreach ($vor->diagnostics($estimate, $rows, $ctx->pairedLsr) as $diagnostic) {
                $out->record($diagnostic);
            }

            return VerificationResultFactory::create($out);
        }

        $configuration = $this->configuration();
        $cfg = $configuration->resolveConfig($ctx);
        $aliases = $configuration->resolveTotalLabelAliases();
        $calcMethod = $passport->calcMethod ?? RowEquationVerifier::inferCalcMethod($rows);
        $out->wholeRubleMode = $cfg['legacy_whole_ruble_mode'] || RoundingPolicy::detectWholeRubleMode($rows);

        RequiredFieldsVerifier::checkMissingPricesInItems($rows, $passport->estimateType, $isKs3, $ctx->checkRequiredFields, $out);
        if (! $isKs3) {
            RowEquationVerifier::verify($rows, $passport, $calcMethod, $out->wholeRubleMode, $cfg, $out);
        }

        SectionVerifier::verify($rows, $estimate->ordinal, $cfg, $out);
        TotalsVerifier::verify($estimate, $rows, $calcMethod, $aliases, $cfg, $out);
        $out->detectedNrSpRoundingMode = NrSpVerifier::dominantMode($out->nrSpHits, $cfg['nr_sp_rate_rounding_mode']);

        if ($passport->estimateType === EstimateType::Act) {
            Ks2Verifier::verify($estimate, $rows, $ctx, $out);
        }
        if ($isKs3) {
            Ks3Verifier::verify($estimate, $rows, $ctx, $aliases, $out);
        }

        RegulatoryAudit2026::verify($rows, $passport, $out);
        RepairTargets::addRootFallback($estimate, $rows, $out);
        NmckVerifier::verify($ctx, $out);

        return VerificationResultFactory::create($out);
    }

    /**
     * Автодетекция целорублевого режима (`04 §5.0`):
     * `>= 90%` итоговых строк оканчиваются на `.00` и их количество `>= 5`.
     *
     * @param  list<VerifiableRow>  $rows
     */
    public function detectWholeRubleMode(array $rows): bool
    {
        return RoundingPolicy::detectWholeRubleMode($rows);
    }

    /**
     * Вычисляет все 3 гипотезы округления итогового процента НР/СП (`04 §5.2`):
     * - (a) `integer`: `bcround(FOT * bcround(R_base * K, 0) / 100, 2)`
     * - (b) `two_decimals`: `bcround(FOT * bcround(R_base * K, 2) / 100, 2)`
     * - (c) `unrounded`: `bcround(FOT * (R_base * bcround(K, 7)) / 100, 2)`
     *
     * @param  numeric-string  $base
     * @param  numeric-string  $rateBase
     * @param  numeric-string  $coeff
     * @return array{integer: numeric-string, two_decimals: numeric-string, unrounded: numeric-string}
     */
    public function evaluateNrSpHypotheses(string $base, string $rateBase, string $coeff = '1'): array
    {
        return NrSpVerifier::evaluateNrSpHypotheses($base, $rateBase, $coeff);
    }

    /**
     * База компенсации входного НДС при УСН (`04 §5.3`, ФОТ строго ИСКЛЮЧЁН!):
     * - БИМ: `МАТ + (ЭМ - ЗПМ) + ОБ + НР * k_НР + СП * k_СП`
     * - РИМ/РМ: `МАТ + ЭМ_без_ЗПМ + ОБ + НР * k_НР + СП * k_СП`
     *
     * @param  numeric-string  $materials
     * @param  numeric-string  $machines
     * @param  numeric-string  $machinistSalary
     * @param  numeric-string  $equipment
     * @param  numeric-string  $overhead
     * @param  numeric-string  $profit
     * @return numeric-string
     */
    public function computeUsnCompensationBase(
        string $materials,
        string $machines,
        string $machinistSalary,
        string $equipment,
        string $overhead,
        string $profit,
        CalcMethod $calcMethod = CalcMethod::BaseIndex,
        ?string $nrShareOverride = null,
        ?string $spShareOverride = null,
    ): string {
        $cfg = $this->configuration()->resolveConfig(new VerificationContext);

        return UsnCalculator::computeUsnCompensationBase(
            $materials, $machines, $machinistSalary, $equipment, $overhead, $profit, $calcMethod,
            $nrShareOverride ?? $cfg['usn_compensation_nr_share'],
            $spShareOverride ?? $cfg['usn_compensation_sp_share'],
        );
    }

    /**
     * Каскадный расчёт УСН 5% / 7% (425-ФЗ 2026, `04 §5.3`):
     * `B = S + K_НДС`, `V_УСН = bcround(B * r, 2)`, `T = B + V_УСН`.
     *
     * @param  numeric-string  $subtotalNoVat
     * @param  numeric-string  $compensationAmount
     * @return array{base_with_compensation: numeric-string, output_vat: numeric-string, grand_total: numeric-string}
     */
    public function computeUsnTaxCascade(string $subtotalNoVat, string $compensationAmount, TaxRegime $regime): array
    {
        return UsnCalculator::computeUsnTaxCascade($subtotalNoVat, $compensationAmount, $regime);
    }

    /**
     * Прямой пересчёт переходного контракта 20% → 22% (`04 §5.3`):
     * СТРОГО `T_2026 = bcround(S * 1.22, 2)`, НЕ `T_2025 * 1.01667`!
     *
     * @param  numeric-string  $subtotalNoVat
     * @return array{vat: numeric-string, total: numeric-string}
     */
    public function recalculateTransitionalVat20To22(string $subtotalNoVat): array
    {
        return VatVerifier::recalculateTransitionalVat20To22($subtotalNoVat);
    }

    /**
     * Выделение НДС из цены с НДС по расчётной ставке (`22/122`, `20/120`, `10/110`, `5/105`, `7/107`).
     *
     * @param  numeric-string  $grossAmount
     * @return numeric-string
     */
    public function extractVatFromGross(string $grossAmount, TaxRegime $regime): string
    {
        return VatVerifier::extractVatFromGross($grossAmount, $regime);
    }

    /**
     * Кросс-проверка НМЦК (`04 §5.4` п. 4):
     * суммирует `total_amount` только основных и недедуплицированных смет, исключая ВОР и справочные КС-3 при наличии ЛСР.
     *
     * @param  list<array{estimate_type: ?EstimateType, total_amount: ?string, is_duplicate: bool, is_primary?: bool}>  $estimates
     * @return numeric-string|null
     */
    public function computeNmckVariance(string $initialPrice, array $estimates): ?string
    {
        return NmckVerifier::computeNmckVariance($initialPrice, $estimates);
    }

    /**
     * Двойная проверка уравнения строки (Вариант A `bcround(Q*P*K, 2)` vs Вариант B `bcround(Q*bcround(P*K, 2), 2)`),
     * с поддержкой кратности `UnitNormalizer` (`unit_multiplier_mismatch`), оборудования (`+transport+zsr`) и индекса БИМ.
     *
     * @param  numeric-string  $quantity
     * @param  numeric-string  $price
     * @param  numeric-string  $actualTotal
     * @param  list<numeric-string>  $factors
     * @param  numeric-string  $lineToleranceRub
     * @param  numeric-string  $lineTolerancePct
     * @param  numeric-string|null  $extraAddon  e.g. `transport_cost + zsr_cost` for equipment
     * @param  numeric-string|null  $indexedExpected  optional `total_base * index_value`
     * @param  numeric-string|null  $coeffToleranceOverride
     * @return array{matched: bool, unit_multiplier_mismatch: bool, expected: numeric-string, delta: numeric-string}
     */
    public function checkDualRoundingEquation(
        string $quantity,
        string $price,
        string $actualTotal,
        array $factors,
        ?string $unit,
        string $lineToleranceRub,
        string $lineTolerancePct,
        ?string $extraAddon = null,
        ?string $indexedExpected = null,
        ?string $coeffToleranceOverride = null,
        bool $allowDirectWithoutAddon = false,
    ): array {
        return RoundingPolicy::checkDualRoundingEquation(
            $quantity, $price, $actualTotal, $factors, $unit, $lineToleranceRub, $lineTolerancePct,
            $extraAddon, $indexedExpected, $coeffToleranceOverride, $allowDirectWithoutAddon,
        );
    }

    private function configuration(): VerificationSettings
    {
        return new VerificationSettings($this->settings, $this->dictionaries);
    }
}
