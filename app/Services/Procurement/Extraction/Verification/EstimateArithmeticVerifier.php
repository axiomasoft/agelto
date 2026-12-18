<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Enums\Procurement\Estimate\EstimateType;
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
