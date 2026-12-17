<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableModifier;
use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableResource;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\ModifierKind;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Settings\EstimateParsingSettings;
use App\Support\Numbers\EstimateBcMath;
use App\Support\Numbers\UnitNormalizer;
use Throwable;

/**
 * Единый 4-уровневый детерминированный верификатор смет (нормативы РФ 2026:
 * Методика № 421/пр с Изм. 1–4 вкл. 42/пр, НР 812/пр и СП 774/пр в ред. 209/210/пр, ФЗ № 425-ФЗ).
 *
 * Все расчёты ведутся строго в PHP 8.6 BCMath (`scale = 16`, `RoundingMode::HalfAwayFromZero`) —
 * нулевой дрейф float.
 *
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 *
 * @phpstan-type VerifierConfig array{
 *     line_rounding_tolerance_rub: numeric-string,
 *     line_rounding_tolerance_pct: numeric-string,
 *     section_tolerance_pct: numeric-string,
 *     legacy_whole_ruble_mode: bool,
 *     nr_sp_rate_rounding_mode: string,
 *     usn_compensation_nr_share: numeric-string,
 *     usn_compensation_sp_share: numeric-string,
 *     usn_input_vat_rate: numeric-string,
 *     override_coeff_tol_rub: ?numeric-string,
 *     override_section_tol_rub: ?numeric-string,
 * }
 * @phpstan-type FooterComponents array{
 *     materials: numeric-string|null,
 *     machines: numeric-string|null,
 *     machinist_salary: numeric-string|null,
 *     equipment: numeric-string|null,
 *     overhead: numeric-string|null,
 *     profit: numeric-string|null,
 *     labor: numeric-string|null,
 *     direct_costs: numeric-string|null,
 *     contingency_reserve: numeric-string|null,
 *     st149_exempt_deduction: numeric-string|null,
 * }
 */
final readonly class EstimateArithmeticVerifier
{
    public const string VERSION = '2026.3';

    public const string ORDER_209_210_EFFECTIVE_DATE = '2026-10-20';

    public const string USN_DEFLATOR_2026 = '1.090';

    public const string USN_EXEMPT_THRESHOLD_2026 = '20000000.00';

    public const string USN_VAT_5_THRESHOLD_2026 = '272500000.00';

    public const string USN_VAT_7_THRESHOLD_2026 = '490500000.00';

    /** @var list<int> Пп. таблицы НР 812/пр (п. 27.1 в ред. 209/пр), для которых запрещены K=1.03/1.15. */
    public const array BANNED_NR_TABLE_ITEMS_209_PR = [109, 110, 112, 113];

    /** @var list<numeric-string> */
    public const array BANNED_NR_COEFFS_209_PR = ['1.03', '1.15'];

    /** @var numeric-string */
    private const string QUANTITY_TOLERANCE = '0.0001';

    /** @var numeric-string */
    private const string REVERSE_BIM_MIN_TOLERANCE = '0.02';

    private const string SEVERE_COMPLETENESS_RATIO = '0.10';

    private const string MIN_COST_COVERAGE = '0.85';

    /** @var array<string, string> */
    private const array REQUIRED_FIELD_LABELS = [
        'source_position_number' => '№ позиции в документе',
        'code' => 'Шифр расценки',
        'name' => 'Наименование',
        'unit' => 'Ед. изм.',
        'quantity' => 'Количество',
    ];

    /** @var array<string, list<string>> Встроенный fallback канонического словаря `estimate_total_labels`. */
    private const array DEFAULT_TOTAL_LABEL_ALIASES = [
        'grand_total' => [
            'всего по смете',
            'итого по смете с ндс',
            'итого по смете (с ндс)',
            'итого с ндс',
            'всего с ндс',
            'всего по смете с учетом ндс',
            'всего по смете (ндс не облагается)',
            'всего по акту с ндс',
            'итого с учетом ндс',
        ],
        'subtotal_with_compensation' => [
            'итого с учетом компенсации ндс при усн',
            'итого с компенсацией ндс',
            'всего с учетом компенсации ндс',
        ],
        'subtotal_no_vat' => [
            'итого по смете',
            'итого без ндс',
            'итого по разделам',
            'всего без ндс',
            'итого по позициям',
            'сумма позиций',
            'итого по смете без ндс',
        ],
        'section_subtotal' => [
            'итого по разделу',
            'всего по разделу',
            'итого по подразделу',
            'всего по подразделу',
        ],
        'input_vat_compensation' => [
            'компенсация ндс при усн',
            'компенсация затрат на уплату ндс при применении усн',
            'компенсация затрат на уплату ндс',
            'компенсация входного ндс',
            'возмещение затрат по уплате ндс при усн',
        ],
        'vat_standard_22' => ['ндс 22%', 'ндс (22%)', 'в том числе ндс 22%', 'в т.ч. ндс 22%', 'налог на добавленную стоимость 22%'],
        'vat_transitional_20' => ['ндс 20%', 'ндс (20%)', 'в том числе ндс 20%', 'в т.ч. ндс 20%'],
        'vat_reduced_10' => ['ндс 10%', 'ндс (10%)', 'в том числе ндс 10%'],
        'vat_usn_5' => ['ндс 5%', 'ндс (5%)', 'ндс по ставке 5%', 'в том числе ндс 5%'],
        'vat_usn_7' => ['ндс 7%', 'ндс (7%)', 'ндс по ставке 7%', 'в том числе ндс 7%'],
        'vat' => ['ндс', 'в том числе ндс', 'в т.ч. ндс', 'налог на добавленную стоимость'],
        'returnable_informational' => [
            'возвратные суммы',
            'в том числе возвратные суммы',
            'возврат материалов',
            'за итогом: возвратные суммы',
            'справочно: возвратные суммы',
        ],
        'direct_costs' => ['итого прямые затраты', 'прямые затраты', 'всего прямые затраты'],
        'labor' => ['оплата труда рабочих', 'фонд оплаты труда', 'фот', 'в том числе оплата труда', 'озп'],
        'machinist_salary' => ['оплата труда машинистов', 'в том числе оплата труда машинистов', 'зпм', 'отм'],
        'machines' => ['эксплуатация машин', 'эксплуатация машин и механизмов', 'эм без зпм'],
        'materials' => ['материалы', 'материальные ресурсы', 'итого материалы'],
        'equipment' => ['оборудование', 'итого оборудование', 'стоимость оборудования'],
        'overhead' => ['итого накладные расходы', 'накладные расходы', 'всего нр', 'итого нр'],
        'profit' => ['итого сметная прибыль', 'сметная прибыль', 'всего сп', 'итого сп'],
        'contingency_reserve' => ['резерв средств на непредвиденные работы и затраты', 'непредвиденные затраты', 'непредвиденные расходы'],
        'limited' => ['временные здания и сооружения', 'зимнее удорожание', 'лимитированные затраты', 'прочие работы и затраты'],
    ];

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
        $nodes = $this->flattenRawTotalNodes($totalsInput);
        $aliases = $this->resolveTotalLabelAliases();

        $grandTotalLine = null;
        $subtotalWithCompLine = null;
        $subtotalNoVatLine = null;
        $legacyTotalLine = null;

        foreach ($nodes as $node) {
            $val = EstimateBcMath::parse($node->value);
            if ($val === null) {
                continue;
            }

            $category = $this->classifyTotalNode($node, $aliases);

            if ($category === 'grand_total') {
                $grandTotalLine ??= $node;
            } elseif ($category === 'subtotal_with_compensation') {
                $subtotalWithCompLine ??= $node;
            } elseif ($category === 'subtotal_no_vat') {
                $subtotalNoVatLine ??= $node;
            } elseif ($category === 'legacy_total') {
                $legacyTotalLine ??= $node;
            }
        }

        $resolvedTotalNode = $grandTotalLine ?? $subtotalWithCompLine ?? $subtotalNoVatLine ?? $legacyTotalLine;
        $parsed = $resolvedTotalNode !== null
            ? EstimateBcMath::parse($resolvedTotalNode->value)
            : EstimateBcMath::parse($explicitTotalAmount);

        return $parsed !== null ? EstimateBcMath::roundMoney($parsed) : null;
    }

    /**
     * @param  array<array-key, mixed>  $totalsInput
     * @return list<VerifiableTotal>
     */
    private function flattenRawTotalNodes(array $totalsInput): array
    {
        $lines = is_array($totalsInput['footer'] ?? null) ? $totalsInput['footer'] : $totalsInput;
        $nodes = [];
        $seq = 0;

        $walk = static function (array $items, ?string $parentId) use (&$walk, &$nodes, &$seq): void {
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $seq++;
                $nodeId = is_string($item['node_id'] ?? null) && $item['node_id'] !== '' ? $item['node_id'] : "raw-{$seq}";
                $resolvedParentId = array_key_exists('parent_id', $item) && (is_string($item['parent_id']) || $item['parent_id'] === null)
                    ? $item['parent_id']
                    : $parentId;
                $label = is_string($item['label'] ?? null) ? $item['label'] : '';
                $rawValue = $item['value'] ?? null;
                $value = is_float($rawValue)
                    ? EstimateBcMath::fromScalar($rawValue)
                    : (is_string($rawValue) || is_int($rawValue) ? (string) $rawValue : null);
                $rawKind = $item['kind'] ?? null;
                $kind = $rawKind instanceof TotalKind ? $rawKind : (is_string($rawKind) ? TotalKind::tryFrom($rawKind) : null);
                $rawRate = $item['rate'] ?? null;
                $rate = is_float($rawRate)
                    ? EstimateBcMath::fromScalar($rawRate)
                    : (is_string($rawRate) || is_int($rawRate) ? (string) $rawRate : null);
                $chapter = is_int($item['chapter_number'] ?? null) ? $item['chapter_number'] : null;

                $nodes[] = new VerifiableTotal(
                    nodeId: $nodeId,
                    parentId: $resolvedParentId,
                    label: $label,
                    value: $value,
                    kind: $kind,
                    rate: $rate,
                    chapterNumber: $chapter,
                );

                if (is_array($item['children'] ?? null) && $item['children'] !== []) {
                    $walk($item['children'], $nodeId);
                }
            }
        };

        $walk($lines, null);

        return $nodes;
    }

    /**
     * Полная 4-уровневая детерминированная верификация сметы.
     */
    public function verify(VerifiableEstimate $estimate, ?VerificationContext $context = null): VerificationResult
    {
        $ctx = $context ?? new VerificationContext;
        $rows = $estimate->rows;
        usort($rows, static fn (VerifiableRow $a, VerifiableRow $b): int => $a->rowIndex <=> $b->rowIndex);

        $diagnostics = [];
        $repairTargets = [];
        $anomalousRowIndexes = [];
        $rowReasons = [];
        $rowNotes = [];
        $notes = [];
        $metadata = [];

        $passport = $estimate->passport;
        $estimateType = $passport->estimateType;
        $isVor = $estimateType === EstimateType::BillOfQuantities;
        $isKs3 = $estimateType === EstimateType::SummaryCertificate;
        $isKs2 = $estimateType === EstimateType::Act;

        if ($isKs3) {
            $metadata['non_additive_with_estimates'] = true;
        }

        if ($passport->incompleteArpsResources) {
            $this->recordDiagnostic(
                diagnostics: $diagnostics,
                notes: $notes,
                diagnostic: new VerificationDiagnostic(
                    code: 'incomplete_arps_resources',
                    level: 1,
                    severity: 'info',
                    message: 'АРПС 1.10 содержит неполные ресурсные цены (допустимо без переспроса).',
                    nonReaskable: true,
                ),
            );
        }

        // Monotonicity of synthetic row_index (for EstimateValidator bridge).
        if ($ctx->checkRowIndexMonotonicity) {
            $this->checkRowIndexMonotonicity($rows, $diagnostics, $anomalousRowIndexes, $rowReasons, $rowNotes, $notes);
        }

        // Completeness against rows_expected.
        $severeCompleteness = $this->checkCompleteness($passport->rowsExpected, $rows, $diagnostics, $notes, $isKs3);

        // Required item fields (validator-origin row quality markings).
        if ($ctx->checkRequiredFields) {
            $this->checkRequiredItemFields($rows, $rowReasons, $rowNotes);
        }

        // Model-origin unreadable field markings MUST prevent a silent Valid verdict.
        $this->checkModelQualityMarkings($rows, $diagnostics, $anomalousRowIndexes, $rowReasons, $rowNotes, $notes);

        // VOR (BillOfQuantities): strictly NO PRICES mode — skip Levels 1–3 money checks, run Level 4 VOR checks.
        if ($isVor) {
            $vor = new VorVerifier($this->formulaEvaluator, self::QUANTITY_TOLERANCE);
            foreach ($vor->diagnostics($estimate, $rows, $ctx->pairedLsr) as $diagnostic) {
                $this->recordDiagnostic($diagnostics, $notes, $diagnostic);
            }

            return $this->finalizeResult(
                severeCompleteness: $severeCompleteness,
                diagnostics: $diagnostics,
                repairTargets: $repairTargets,
                anomalousRowIndexes: $anomalousRowIndexes,
                rowReasons: $rowReasons,
                rowNotes: $rowNotes,
                notes: $notes,
                detectedNrSpRoundingMode: null,
                wholeRubleMode: false,
                scaleThousandDetected: false,
                detectedTaxRegime: null,
                resolvedGrandTotal: null,
                computedGrandTotal: null,
                grandTotalDelta: null,
                nmckVariancePct: null,
                metadata: $metadata,
            );
        }

        $cfg = $this->resolveConfig($ctx);
        $aliases = $this->resolveTotalLabelAliases();
        $calcMethod = $passport->calcMethod ?? $this->inferCalcMethod($rows);
        $wholeRubleMode = $cfg['legacy_whole_ruble_mode'] || $this->detectWholeRubleMode($rows);

        $this->checkMissingPricesInItems(
            rows: $rows,
            estimateType: $estimateType,
            isKs3: $isKs3,
            checkRequiredFields: $ctx->checkRequiredFields,
            diagnostics: $diagnostics,
            notes: $notes,
        );

        // Level 1: Row & resource arithmetic, unit multipliers, BIM vs RIM, 6 exception classes.
        $nrSpHits = ['integer' => 0, 'two_decimals' => 0, 'unrounded' => 0];
        if (! $isKs3) {
            $this->verifyLevel1Rows(
                rows: $rows,
                passport: $passport,
                calcMethod: $calcMethod,
                wholeRubleMode: $wholeRubleMode,
                cfg: $cfg,
                diagnostics: $diagnostics,
                anomalousRowIndexes: $anomalousRowIndexes,
                rowReasons: $rowReasons,
                rowNotes: $rowNotes,
                notes: $notes,
                nrSpHits: $nrSpHits,
            );
        }

        // Level 2: NR/SP 3-hypothesis autodetector + section/subsection stack + position numbering gap detector.
        $this->verifyLevel2SectionsAndGaps(
            rows: $rows,
            estimateOrdinal: $estimate->ordinal,
            cfg: $cfg,
            diagnostics: $diagnostics,
            repairTargets: $repairTargets,
            anomalousRowIndexes: $anomalousRowIndexes,
            rowReasons: $rowReasons,
            rowNotes: $rowNotes,
            notes: $notes,
        );

        // Level 3: Footer priority total lookup, ×1000 scale, ALL 5 tax regimes 2026 (425-FZ).
        $level3 = $this->verifyLevel3TotalsAndTaxes(
            estimate: $estimate,
            rows: $rows,
            calcMethod: $calcMethod,
            aliases: $aliases,
            cfg: $cfg,
            diagnostics: $diagnostics,
            anomalousRowIndexes: $anomalousRowIndexes,
            notes: $notes,
            nrSpHits: $nrSpHits,
        );

        $detectedNrSpMode = $this->resolveDominantNrSpMode($nrSpHits, $cfg['nr_sp_rate_rounding_mode']);

        // Level 4: KS-2 / KS-3 cross-document invariants, NMCK variance, non-blocking 209/210/пр audit.
        if ($isKs2) {
            $this->verifyKs2Level4($estimate, $rows, $ctx, $diagnostics, $anomalousRowIndexes, $notes);
        }

        if ($isKs3) {
            $this->verifyKs3Level4($estimate, $rows, $ctx, $aliases, $diagnostics, $repairTargets, $anomalousRowIndexes, $notes);
        }

        // Non-blocking 2026 regulatory audit (Orders 209/пр & 210/пр).
        $this->verifyRegulatoryAudit2026($rows, $passport, $diagnostics, $notes);

        // When no section headers produced a SectionRepairTarget, attach a root target for reaskable Level 1/3 monetary errors
        // so ReaskPolicy can repair single-section / headerless estimates instead of prematurely skipping with no_repair_target.
        if ($repairTargets === []) {
            $fallbackDiag = null;
            foreach ($diagnostics as $diag) {
                if (! $diag->nonReaskable && in_array($diag->code, [
                    'grand_total_mismatch',
                    'vat_arithmetic_mismatch',
                    'usn_vat_mismatch',
                    'usn_cascade_vat_mismatch',
                    'usn_compensation_mismatch',
                    'row_arithmetic_mismatch',
                    'equipment_total_mismatch',
                    'nr_arithmetic_mismatch',
                    'sp_arithmetic_mismatch',
                ], true)) {
                    $fallbackDiag = $diag;
                    break;
                }
            }
            if ($fallbackDiag !== null) {
                $pages = array_values(array_filter(array_map(static fn (VerifiableRow $r): ?int => $r->pageNumber, $rows), static fn (?int $p): bool => $p !== null));
                [$pageStart, $pageEnd] = self::resolvePageBounds($pages);
                $repairTargets[] = new SectionRepairTarget(
                    sectionId: 'Итого по смете',
                    pageRange: self::formatPageRange($pages),
                    missingPositionNumbers: [],
                    declaredSubtotal: $fallbackDiag->actual ?? ($level3['resolved_grand_total'] ?? '0.00'),
                    computedSubtotal: $fallbackDiag->expected ?? ($level3['computed_grand_total'] ?? '0.00'),
                    delta: $fallbackDiag->delta ?? ($level3['grand_total_delta'] ?? '0.00'),
                    anomalousRowIndexes: array_values(array_unique($anomalousRowIndexes)),
                    reason: $fallbackDiag->code,
                    estimateOrdinal: $estimate->ordinal,
                    sectionIdentity: "estimate:{$estimate->ordinal}:root",
                    pageStart: $pageStart,
                    pageEnd: $pageEnd,
                );
            }
        }

        // NMCK cross-check (soft metadata field, never blocks).
        $nmckVariancePct = null;
        if ($ctx->procurementInitialPrice !== null && $ctx->procurementEstimates !== []) {
            $nmckVariancePct = $this->computeNmckVariance($ctx->procurementInitialPrice, $ctx->procurementEstimates);
            if ($nmckVariancePct !== null) {
                $metadata['nmck_variance_pct'] = $nmckVariancePct;
                $diagnostics[] = new VerificationDiagnostic(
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

        return $this->finalizeResult(
            severeCompleteness: $severeCompleteness,
            diagnostics: $diagnostics,
            repairTargets: $repairTargets,
            anomalousRowIndexes: $anomalousRowIndexes,
            rowReasons: $rowReasons,
            rowNotes: $rowNotes,
            notes: $notes,
            detectedNrSpRoundingMode: $detectedNrSpMode,
            wholeRubleMode: $wholeRubleMode,
            scaleThousandDetected: $level3['scale_thousand_detected'],
            detectedTaxRegime: $level3['tax_regime'],
            resolvedGrandTotal: $level3['resolved_grand_total'],
            computedGrandTotal: $level3['computed_grand_total'],
            grandTotalDelta: $level3['grand_total_delta'],
            nmckVariancePct: $nmckVariancePct,
            metadata: $metadata,
        );
    }

    /**
     * Автодетекция целорублевого режима (`04 §5.0`):
     * `>= 90%` итоговых строк оканчиваются на `.00` и их количество `>= 5`.
     *
     * @param  list<VerifiableRow>  $rows
     */
    public function detectWholeRubleMode(array $rows): bool
    {
        $totalCount = 0;
        $wholeCount = 0;

        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item || $row->totalPriceCurr === null) {
                continue;
            }
            $parsed = EstimateBcMath::parse($row->totalPriceCurr);
            if ($parsed === null) {
                continue;
            }
            $totalCount++;
            if (EstimateBcMath::isWholeNumber($parsed, EstimateBcMath::MONEY_PRECISION)) {
                $wholeCount++;
            }
        }

        return $totalCount >= 5 && ($wholeCount * 100) >= ($totalCount * 90);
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
        $kRounded7 = EstimateBcMath::roundCoefficient($coeff);
        $rawRate = EstimateBcMath::mul($rateBase, $kRounded7, EstimateBcMath::INTERMEDIATE_SCALE);

        $rateInt = EstimateBcMath::round($rawRate, 0);
        $rateTwo = EstimateBcMath::round($rawRate, 2);

        $compute = static function (string $effectiveRate) use ($base): string {
            $rateNum = EstimateBcMath::requireNumeric($effectiveRate);
            $product = EstimateBcMath::mul($base, $rateNum, EstimateBcMath::INTERMEDIATE_SCALE);

            return EstimateBcMath::roundMoney(EstimateBcMath::div($product, '100', EstimateBcMath::INTERMEDIATE_SCALE));
        };

        return [
            'integer' => $compute($rateInt),
            'two_decimals' => $compute($rateTwo),
            'unrounded' => $compute($rawRate),
        ];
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
        $cfg = $this->resolveConfig(new VerificationContext);
        $kNr = $nrShareOverride !== null ? EstimateBcMath::requireNumeric($nrShareOverride) : $cfg['usn_compensation_nr_share'];
        $kSp = $spShareOverride !== null ? EstimateBcMath::requireNumeric($spShareOverride) : $cfg['usn_compensation_sp_share'];

        $emComponent = $calcMethod === CalcMethod::BaseIndex
            ? EstimateBcMath::max('0', EstimateBcMath::sub($machines, $machinistSalary, EstimateBcMath::INTERMEDIATE_SCALE))
            : EstimateBcMath::requireNumeric($machines);

        $nrPart = EstimateBcMath::mul($overhead, $kNr, EstimateBcMath::INTERMEDIATE_SCALE);
        $spPart = EstimateBcMath::mul($profit, $kSp, EstimateBcMath::INTERMEDIATE_SCALE);

        $sum = EstimateBcMath::add($materials, $emComponent, EstimateBcMath::INTERMEDIATE_SCALE);
        $sum = EstimateBcMath::add($sum, $equipment, EstimateBcMath::INTERMEDIATE_SCALE);
        $sum = EstimateBcMath::add($sum, $nrPart, EstimateBcMath::INTERMEDIATE_SCALE);
        $sum = EstimateBcMath::add($sum, $spPart, EstimateBcMath::INTERMEDIATE_SCALE);

        return EstimateBcMath::roundMoney($sum);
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
        $rate = match ($regime) {
            TaxRegime::UsnVat5 => '0.05',
            TaxRegime::UsnVat7 => '0.07',
            default => '0.00',
        };

        $baseWithComp = EstimateBcMath::roundMoney(
            EstimateBcMath::add($subtotalNoVat, $compensationAmount, EstimateBcMath::INTERMEDIATE_SCALE),
        );
        $outputVat = EstimateBcMath::roundMoney(
            EstimateBcMath::mul($baseWithComp, $rate, EstimateBcMath::INTERMEDIATE_SCALE),
        );
        $grandTotal = EstimateBcMath::roundMoney(
            EstimateBcMath::add($baseWithComp, $outputVat, EstimateBcMath::INTERMEDIATE_SCALE),
        );

        return [
            'base_with_compensation' => $baseWithComp,
            'output_vat' => $outputVat,
            'grand_total' => $grandTotal,
        ];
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
    public function extractVatFromGross(string $grossAmount, TaxRegime $regime): string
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

    /**
     * Кросс-проверка НМЦК (`04 §5.4` п. 4):
     * суммирует `total_amount` только основных и недедуплицированных смет, исключая ВОР и справочные КС-3 при наличии ЛСР.
     *
     * @param  list<array{estimate_type: ?EstimateType, total_amount: ?string, is_duplicate: bool, is_primary?: bool}>  $estimates
     * @return numeric-string|null
     */
    public function computeNmckVariance(string $initialPrice, array $estimates): ?string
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
        $actual = EstimateBcMath::roundMoney($actualTotal);
        $addon = $extraAddon ?? '0.00';
        $hasFactors = $factors !== [];
        $kRes = EstimateBcMath::multiplyCoefficients($factors);

        /**
         * @return array{0: numeric-string, 1: numeric-string}
         */
        $evalPair = static function (string $qty, string $unitPrice, string $k, string $add): array {
            $qNum = EstimateBcMath::requireNumeric($qty);
            $pNum = EstimateBcMath::requireNumeric($unitPrice);
            $kNum = EstimateBcMath::requireNumeric($k);
            $aNum = EstimateBcMath::requireNumeric($add);

            $rawA = EstimateBcMath::mul(EstimateBcMath::mul($qNum, $pNum), $kNum);
            $variantA = EstimateBcMath::add(EstimateBcMath::roundMoney($rawA), $aNum, EstimateBcMath::MONEY_PRECISION);

            $unitScaled = EstimateBcMath::roundMoney(EstimateBcMath::mul($pNum, $kNum));
            $variantB = EstimateBcMath::add(
                EstimateBcMath::roundMoney(EstimateBcMath::mul($qNum, $unitScaled)),
                $aNum,
                EstimateBcMath::MONEY_PRECISION,
            );

            return [$variantA, $variantB];
        };

        /**
         * @return numeric-string
         */
        $toleranceFor = static function (string $expected, bool $useCoeffTolerance) use ($lineToleranceRub, $lineTolerancePct, $coeffToleranceOverride): string {
            if ($useCoeffTolerance && $coeffToleranceOverride !== null) {
                return $coeffToleranceOverride;
            }
            $expNum = EstimateBcMath::requireNumeric($expected);
            $pctTol = EstimateBcMath::mul(EstimateBcMath::abs($expNum), $lineTolerancePct);

            return EstimateBcMath::max($lineToleranceRub, $pctTol);
        };

        // 1. Primary check with K_res (and addon if equipment).
        [$expectedA, $expectedB] = $evalPair($quantity, $price, $kRes, $addon);
        $tol = $toleranceFor($expectedA, $hasFactors);

        if (EstimateBcMath::withinTolerance($expectedA, $actual, $tol, EstimateBcMath::MONEY_PRECISION)
            || EstimateBcMath::withinTolerance($expectedB, $actual, $tol, EstimateBcMath::MONEY_PRECISION)) {
            return [
                'matched' => true,
                'unit_multiplier_mismatch' => false,
                'expected' => $expectedA,
                'delta' => EstimateBcMath::sub($actual, $expectedA, EstimateBcMath::MONEY_PRECISION),
            ];
        }

        // 2. Direct Q * P without coefficients (when modifiers are informational / already baked into unit_price_curr).
        if ($hasFactors || ($allowDirectWithoutAddon && bccomp($addon, '0', EstimateBcMath::MONEY_PRECISION) !== 0)) {
            $directRaw = EstimateBcMath::roundMoney(EstimateBcMath::mul($quantity, $price));
            $directWithAddon = EstimateBcMath::add($directRaw, $addon, EstimateBcMath::MONEY_PRECISION);
            $directTol = $toleranceFor($directRaw, false);
            if (EstimateBcMath::withinTolerance($directWithAddon, $actual, $directTol, EstimateBcMath::MONEY_PRECISION)
                || ($allowDirectWithoutAddon && EstimateBcMath::withinTolerance($directRaw, $actual, $directTol, EstimateBcMath::MONEY_PRECISION))) {
                return [
                    'matched' => true,
                    'unit_multiplier_mismatch' => false,
                    'expected' => $allowDirectWithoutAddon ? $directRaw : $directWithAddon,
                    'delta' => EstimateBcMath::sub($actual, $allowDirectWithoutAddon ? $directRaw : $directWithAddon, EstimateBcMath::MONEY_PRECISION),
                ];
            }
        }

        // 3. BIM indexed total: total_base * index_value.
        if ($indexedExpected !== null) {
            $indexedRounded = EstimateBcMath::roundMoney($indexedExpected);
            $idxTol = $toleranceFor($indexedRounded, true);
            if (EstimateBcMath::withinTolerance($indexedRounded, $actual, $idxTol, EstimateBcMath::MONEY_PRECISION)) {
                return [
                    'matched' => true,
                    'unit_multiplier_mismatch' => false,
                    'expected' => $indexedRounded,
                    'delta' => EstimateBcMath::sub($actual, $indexedRounded, EstimateBcMath::MONEY_PRECISION),
                ];
            }
        }

        // 4. Unit multiplier mismatch check: (Q / unit_multiplier) * P * K.
        $normalizedUnit = UnitNormalizer::normalize($unit);
        $multiplier = $normalizedUnit['unit_multiplier'];
        if (bccomp($multiplier, '1', 8) !== 0) {
            $scaledQty = EstimateBcMath::div($quantity, $multiplier);
            [$scaledA, $scaledB] = $evalPair($scaledQty, $price, $kRes, $addon);
            $scaledTol = $toleranceFor($scaledA, $hasFactors);
            if (EstimateBcMath::withinTolerance($scaledA, $actual, $scaledTol, EstimateBcMath::MONEY_PRECISION)
                || EstimateBcMath::withinTolerance($scaledB, $actual, $scaledTol, EstimateBcMath::MONEY_PRECISION)) {
                return [
                    'matched' => false,
                    'unit_multiplier_mismatch' => true,
                    'expected' => $scaledA,
                    'delta' => EstimateBcMath::sub($actual, $expectedA, EstimateBcMath::MONEY_PRECISION),
                ];
            }
            if ($hasFactors) {
                $scaledDirect = EstimateBcMath::add(
                    EstimateBcMath::roundMoney(EstimateBcMath::mul($scaledQty, $price)),
                    $addon,
                    EstimateBcMath::MONEY_PRECISION,
                );
                if (EstimateBcMath::withinTolerance($scaledDirect, $actual, $toleranceFor($scaledDirect, false), EstimateBcMath::MONEY_PRECISION)) {
                    return [
                        'matched' => false,
                        'unit_multiplier_mismatch' => true,
                        'expected' => $scaledDirect,
                        'delta' => EstimateBcMath::sub($actual, $expectedA, EstimateBcMath::MONEY_PRECISION),
                    ];
                }
            }
        }

        return [
            'matched' => false,
            'unit_multiplier_mismatch' => false,
            'expected' => $expectedA,
            'delta' => EstimateBcMath::sub($actual, $expectedA, EstimateBcMath::MONEY_PRECISION),
        ];
    }

    /**
     * @param  list<VerifiableRow>  $rows
     * @param  VerifierConfig  $cfg
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     * @param  list<string>  $notes
     * @param  array{integer: int, two_decimals: int, unrounded: int}  $nrSpHits
     */
    private function verifyLevel1Rows(
        array $rows,
        VerifiablePassport $passport,
        ?CalcMethod $calcMethod,
        bool $wholeRubleMode,
        array $cfg,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$rowReasons,
        array &$rowNotes,
        array &$notes,
        array &$nrSpHits,
    ): void {
        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item) {
                continue;
            }

            // Detect the 6 mandatory exception classes (§5.1).
            $exceptions = $this->classifyRowExceptions($row, $passport);

            // Validate numeric well-formedness without ever throwing UnexpectedValueException (EV-1).
            $qty = $this->parseRowDecimal($row->quantity, 'quantity', $row->rowIndex, $diagnostics, $anomalousRowIndexes, $notes);
            $unitBase = $this->parseRowDecimal($row->unitPriceBase, 'unit_price_base', $row->rowIndex, $diagnostics, $anomalousRowIndexes, $notes);
            $unitCurr = $this->parseRowDecimal($row->unitPriceCurr, 'unit_price_curr', $row->rowIndex, $diagnostics, $anomalousRowIndexes, $notes);
            $totalBase = $this->parseRowDecimal($row->totalPriceBase, 'total_price_base', $row->rowIndex, $diagnostics, $anomalousRowIndexes, $notes);
            $totalCurr = $this->parseRowDecimal($row->totalPriceCurr, 'total_price_curr', $row->rowIndex, $diagnostics, $anomalousRowIndexes, $notes);
            $indexVal = $this->parseRowDecimal($row->indexValue, 'index_value', $row->rowIndex, $diagnostics, $anomalousRowIndexes, $notes);

            $factors = $this->extractModifierValues($row->modifiers, includeQty: false);

            // Equipment addon: transport_cost + zsr_cost (Class 3; MarketAnalysis quotes transport/storage separately).
            $transport = EstimateBcMath::parse($row->equipmentTransportCost) ?? '0.00';
            $zsr = EstimateBcMath::parse($row->equipmentZsrCost) ?? '0.00';
            $equipmentAddon = $exceptions['equipment'] && $passport->estimateType !== EstimateType::MarketAnalysis
                ? EstimateBcMath::roundMoney(EstimateBcMath::add($transport, $zsr))
                : '0.00';

            // Class 4: Extra haul distance > 30 km rounded to 0 digits.
            if ($row->haulDistanceKm !== null) {
                $haulKm = EstimateBcMath::parse($row->haulDistanceKm);
                if ($haulKm !== null && bccomp($haulKm, '30', 4) > 0) {
                    $extraKm = EstimateBcMath::sub($haulKm, '30', 4);
                    $roundedExtra = EstimateBcMath::roundHaulDistance($extraKm);
                    if (bccomp($extraKm, $roundedExtra, 4) !== 0) {
                        $this->recordDiagnostic(
                            diagnostics: $diagnostics,
                            notes: $notes,
                            diagnostic: new VerificationDiagnostic(
                                code: 'haul_distance_not_integer',
                                level: 1,
                                severity: 'warning',
                                message: "Доп. расстояние перевозки сверх 30 км ({$extraKm} км) не округлено до целых километров ({$roundedExtra} км).",
                                rowIndex: $row->rowIndex,
                                expected: $roundedExtra,
                                actual: $extraKm,
                                nonReaskable: true,
                            ),
                        );
                    }
                }
            }

            // Class 6: PNR LoadPercent + IdlePercent == 100.
            if ($row->loadPercent !== null && $row->idlePercent !== null) {
                $load = EstimateBcMath::parse($row->loadPercent);
                $idle = EstimateBcMath::parse($row->idlePercent);
                if ($load !== null && $idle !== null) {
                    $sumPct = EstimateBcMath::add($load, $idle, 2);
                    if (! EstimateBcMath::withinTolerance('100.00', $sumPct, '0.01', 2)) {
                        $this->recordDiagnostic(
                            diagnostics: $diagnostics,
                            notes: $notes,
                            diagnostic: new VerificationDiagnostic(
                                code: 'pnr_percent_mismatch',
                                level: 1,
                                severity: 'warning',
                                message: "ПНР (row_index={$row->rowIndex}): сумма долей вхолостую ({$idle}%) и под нагрузкой ({$load}%) ≠ 100%.",
                                rowIndex: $row->rowIndex,
                                expected: '100.00',
                                actual: $sumPct,
                                nonReaskable: true,
                            ),
                        );
                    }
                }
            }

            // Class 2: Unaccounted materials reverse calculation in BIM (P_base = bcround(P_curr / I, 2) ± 0.02).
            if ($exceptions['unaccounted_material']
                && $calcMethod === CalcMethod::BaseIndex
                && $unitBase !== null
                && $unitCurr !== null
                && $indexVal !== null
                && bccomp($indexVal, '0', 8) > 0
            ) {
                $expectedBase = EstimateBcMath::roundMoney(EstimateBcMath::div($unitCurr, $indexVal));
                $reverseTol = EstimateBcMath::max(self::REVERSE_BIM_MIN_TOLERANCE, $cfg['line_rounding_tolerance_rub']);
                if (! EstimateBcMath::withinTolerance($expectedBase, $unitBase, $reverseTol, EstimateBcMath::MONEY_PRECISION)) {
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'unaccounted_material_reverse_price_mismatch',
                            level: 1,
                            severity: 'warning',
                            message: "Неучтённый материал (row_index={$row->rowIndex}): обратный счёт БИМ P_баз={$expectedBase} ≠ {$unitBase}.",
                            rowIndex: $row->rowIndex,
                            expected: $expectedBase,
                            actual: $unitBase,
                            delta: EstimateBcMath::sub($unitBase, $expectedBase, 2),
                            nonReaskable: true,
                        ),
                    );
                }
            }

            // Row base-level price equation: Q * P_base * K ≈ total_price_base.
            if ($qty !== null && $unitBase !== null && $totalBase !== null) {
                $checkBase = $this->checkDualRoundingEquation(
                    quantity: $qty,
                    price: $unitBase,
                    actualTotal: $totalBase,
                    factors: $factors,
                    unit: $row->unit,
                    lineToleranceRub: $cfg['line_rounding_tolerance_rub'],
                    lineTolerancePct: $cfg['line_rounding_tolerance_pct'],
                    extraAddon: $exceptions['equipment'] ? $equipmentAddon : null,
                    coeffToleranceOverride: $cfg['override_coeff_tol_rub'],
                );
                $this->applyRowEquationOutcome(
                    outcome: $checkBase,
                    row: $row,
                    levelLabel: 'базисный уровень',
                    isEquipment: $exceptions['equipment'],
                    diagnostics: $diagnostics,
                    anomalousRowIndexes: $anomalousRowIndexes,
                    rowReasons: $rowReasons,
                    rowNotes: $rowNotes,
                    notes: $notes,
                );
            }

            // Row current-level price equation (skip if BIM single-SMR index left total_price_curr === null,
            // or if unit_price_curr is unit direct cost matching directCostsCurr while total_price_curr includes NR+SP).
            $indexedExpected = ($totalBase !== null && $indexVal !== null)
                ? EstimateBcMath::mul($totalBase, $indexVal)
                : null;
            $directTarget = EstimateBcMath::parse($row->directCostsCurr);
            $hasRowNrSp = $row->nrAmount !== null || $row->spAmount !== null;

            // В РИМ цена единицы может относиться к ПЗ, а итог уже включает НР и СП.
            // Проверяем обе трактовки даже для attached v2, где нет отдельного поля ПЗ.
            if ($calcMethod === CalcMethod::ResourceIndex && $directTarget === null && $totalCurr !== null && $hasRowNrSp) {
                $directTarget = EstimateBcMath::sub(EstimateBcMath::sub($totalCurr, EstimateBcMath::parse($row->nrAmount) ?? '0', 2),
                    EstimateBcMath::parse($row->spAmount) ?? '0', 2);
            }
            if ($qty !== null && $unitCurr !== null && $totalCurr !== null) {
                $targetAmount = $totalCurr;
                if ($directTarget !== null && $hasRowNrSp) {
                    $directProbe = $this->checkDualRoundingEquation(
                        quantity: $qty,
                        price: $unitCurr,
                        actualTotal: $directTarget,
                        factors: $factors,
                        unit: $row->unit,
                        lineToleranceRub: $cfg['line_rounding_tolerance_rub'],
                        lineTolerancePct: $cfg['line_rounding_tolerance_pct'],
                        extraAddon: $exceptions['equipment'] ? $equipmentAddon : null,
                        indexedExpected: $indexedExpected,
                        coeffToleranceOverride: $cfg['override_coeff_tol_rub'],
                    );
                    if ($directProbe['matched']) {
                        $targetAmount = $directTarget;
                    }
                }
                $checkCurr = $this->checkDualRoundingEquation(
                    quantity: $qty,
                    price: $unitCurr,
                    actualTotal: $targetAmount,
                    factors: $factors,
                    unit: $row->unit,
                    lineToleranceRub: $cfg['line_rounding_tolerance_rub'],
                    lineTolerancePct: $cfg['line_rounding_tolerance_pct'],
                    extraAddon: $exceptions['equipment'] ? $equipmentAddon : null,
                    indexedExpected: $indexedExpected,
                    coeffToleranceOverride: $cfg['override_coeff_tol_rub'],
                );
                $this->applyRowEquationOutcome(
                    outcome: $checkCurr,
                    row: $row,
                    levelLabel: 'текущий уровень',
                    isEquipment: $exceptions['equipment'],
                    diagnostics: $diagnostics,
                    anomalousRowIndexes: $anomalousRowIndexes,
                    rowReasons: $rowReasons,
                    rowNotes: $rowNotes,
                    notes: $notes,
                );
            } elseif ($totalBase !== null && $indexVal !== null && $totalCurr !== null && $unitCurr === null) {
                // BIM indexation without unit_price_curr: C_curr = bcround(C_base * I, 2).
                $expectedIndexed = EstimateBcMath::roundMoney(EstimateBcMath::mul($totalBase, $indexVal));
                $tol = EstimateBcMath::max(
                    $cfg['line_rounding_tolerance_rub'],
                    EstimateBcMath::mul(EstimateBcMath::abs($expectedIndexed), $cfg['line_rounding_tolerance_pct']),
                );
                if (! EstimateBcMath::withinTolerance($expectedIndexed, $totalCurr, $tol, EstimateBcMath::MONEY_PRECISION)) {
                    $delta = EstimateBcMath::sub($totalCurr, $expectedIndexed, 2);
                    $msg = "Индексация позиции (row_index={$row->rowIndex}): C_баз × I = {$expectedIndexed} ≠ {$totalCurr}.";
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'row_arithmetic_mismatch',
                            level: 1,
                            severity: 'error',
                            message: $msg,
                            rowIndex: $row->rowIndex,
                            expected: $expectedIndexed,
                            actual: $totalCurr,
                            delta: $delta,
                        ),
                    );
                    $anomalousRowIndexes[] = $row->rowIndex;
                    $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
                }
            }

            // Resource-level verification & BIM vs RIM component reconciliation.
            $resAgg = $this->verifyResourcesAndAggregate(
                row: $row,
                rowQty: $qty,
                calcMethod: $calcMethod,
                estimateType: $passport->estimateType,
                cfg: $cfg,
                diagnostics: $diagnostics,
                anomalousRowIndexes: $anomalousRowIndexes,
                rowReasons: $rowReasons,
                rowNotes: $rowNotes,
                notes: $notes,
            );

            $this->verifyPositionComponentsAndNrSp(
                row: $row,
                passport: $passport,
                resAgg: $resAgg,
                calcMethod: $calcMethod,
                exceptions: $exceptions,
                wholeRubleMode: $wholeRubleMode,
                cfg: $cfg,
                diagnostics: $diagnostics,
                anomalousRowIndexes: $anomalousRowIndexes,
                rowReasons: $rowReasons,
                rowNotes: $rowNotes,
                notes: $notes,
                nrSpHits: $nrSpHits,
            );
        }
    }

    /**
     * @param  array{matched: bool, unit_multiplier_mismatch: bool, expected: numeric-string, delta: numeric-string}  $outcome
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     * @param  list<string>  $notes
     */
    private function applyRowEquationOutcome(
        array $outcome,
        VerifiableRow $row,
        string $levelLabel,
        bool $isEquipment,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$rowReasons,
        array &$rowNotes,
        array &$notes,
    ): void {
        if ($outcome['matched']) {
            return;
        }

        if ($outcome['unit_multiplier_mismatch']) {
            $this->recordDiagnostic(
                diagnostics: $diagnostics,
                notes: $notes,
                diagnostic: new VerificationDiagnostic(
                    code: 'unit_multiplier_mismatch',
                    level: 1,
                    severity: 'warning',
                    message: "Кратность ед. изм. «{$row->unit}» (row_index={$row->rowIndex}, {$levelLabel}): сумма сходится при делении количества на множитель.",
                    rowIndex: $row->rowIndex,
                    expected: $outcome['expected'],
                    actual: $levelLabel === 'базисный уровень' ? $row->totalPriceBase : $row->totalPriceCurr,
                    delta: $outcome['delta'],
                    nonReaskable: true,
                    context: ['unit' => $row->unit],
                ),
            );

            return;
        }

        $code = $isEquipment ? 'equipment_total_mismatch' : 'row_arithmetic_mismatch';
        $actual = $levelLabel === 'базисный уровень' ? $row->totalPriceBase : $row->totalPriceCurr;
        $msg = "Арифметика строки (row_index={$row->rowIndex}, {$levelLabel}): ожидалось {$outcome['expected']} ≠ {$actual}.";

        $this->recordDiagnostic(
            diagnostics: $diagnostics,
            notes: $notes,
            diagnostic: new VerificationDiagnostic(
                code: $code,
                level: 1,
                severity: 'error',
                message: $msg,
                rowIndex: $row->rowIndex,
                expected: $outcome['expected'],
                actual: $actual,
                delta: $outcome['delta'],
            ),
        );
        $anomalousRowIndexes[] = $row->rowIndex;
        $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
    }

    /**
     * Проверяет ресурсы позиции (вкл. `Q_r = bcround(Q_поз * N_r * K_q, 7)`, индекс ГОСР, вычитаемые ресурсы)
     * и агрегирует составляющие (ОЗП, ЗПМ, ЭМ без ЗПМ, МАТ, ОБ).
     *
     * @param  numeric-string|null  $rowQty
     * @param  VerifierConfig  $cfg
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     * @param  list<string>  $notes
     * @return array{has_resources: bool, count: int, ozp: numeric-string, zpm: numeric-string, em: numeric-string, mat: numeric-string, equipment: numeric-string, has_deductible_material: bool}
     */
    private function verifyResourcesAndAggregate(
        VerifiableRow $row,
        ?string $rowQty,
        ?CalcMethod $calcMethod,
        ?EstimateType $estimateType,
        array $cfg,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$rowReasons,
        array &$rowNotes,
        array &$notes,
    ): array {
        $ozp = '0.00';
        $zpm = '0.00';
        $em = '0.00';
        $mat = '0.00';
        $equipment = '0.00';
        $hasDeductibleMaterial = false;
        $count = count($row->resources);

        foreach ($row->resources as $res) {
            $resQty = EstimateBcMath::parse($res->quantity);
            $resNorm = EstimateBcMath::parse($res->normConsumption);
            $resPriceBase = EstimateBcMath::parse($res->priceBase);
            $resPriceCurr = EstimateBcMath::parse($res->priceCurr);
            $resTotalCurr = EstimateBcMath::parse($res->totalCurr);
            $resIndex = EstimateBcMath::parse($res->indexValue);
            $resQtyFactors = $this->extractModifierValues($res->modifiers, includeQty: true, includeCost: false);
            $resCostFactors = $this->extractModifierValues($res->modifiers, includeQty: false, includeCost: true);
            $resAddon = $res->resourceType === ResourceType::Equipment && $estimateType !== EstimateType::MarketAnalysis
                ? EstimateBcMath::roundMoney(EstimateBcMath::add(
                    EstimateBcMath::parse($res->transportCost) ?? '0.00',
                    EstimateBcMath::parse($res->zsrCost) ?? '0.00',
                ))
                : '0.00';

            // 421/пр 7-digit resource consumption Q_r = bcround(Q_pos * N_r * K_q, 7).
            if ($rowQty !== null && $resNorm !== null && $resQty !== null) {
                $kQ = EstimateBcMath::multiplyCoefficients($resQtyFactors);
                $expectedQr = EstimateBcMath::roundQuantity(EstimateBcMath::mul(EstimateBcMath::mul($rowQty, $resNorm), $kQ));
                if (! EstimateBcMath::withinTolerance($expectedQr, $resQty, self::QUANTITY_TOLERANCE, EstimateBcMath::QUANTITY_PRECISION)) {
                    $msg = "Расход ресурса «{$res->name}» (row_index={$row->rowIndex}): Q_r={$expectedQr} ≠ {$resQty}.";
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'resource_arithmetic_mismatch',
                            level: 1,
                            severity: 'error',
                            message: $msg,
                            rowIndex: $row->rowIndex,
                            expected: $expectedQr,
                            actual: $resQty,
                            delta: EstimateBcMath::sub($resQty, $expectedQr, EstimateBcMath::QUANTITY_PRECISION),
                        ),
                    );
                    $anomalousRowIndexes[] = $row->rowIndex;
                }
            }

            // RIM GOSR index check: P_curr = bcround(P_base * I_GOSR, 2).
            if ($calcMethod === CalcMethod::ResourceIndex && $resPriceBase !== null && $resIndex !== null && $resPriceCurr !== null) {
                $expectedPrice = EstimateBcMath::roundMoney(EstimateBcMath::mul($resPriceBase, $resIndex));
                $tolPrice = EstimateBcMath::max(
                    $cfg['line_rounding_tolerance_rub'],
                    EstimateBcMath::mul(EstimateBcMath::abs($expectedPrice), $cfg['line_rounding_tolerance_pct']),
                );
                if (! EstimateBcMath::withinTolerance($expectedPrice, $resPriceCurr, $tolPrice, EstimateBcMath::MONEY_PRECISION)) {
                    $msg = "Цена ресурса «{$res->name}» (row_index={$row->rowIndex}): P_баз × I_ГОСР = {$expectedPrice} ≠ {$resPriceCurr}.";
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'resource_arithmetic_mismatch',
                            level: 1,
                            severity: 'error',
                            message: $msg,
                            rowIndex: $row->rowIndex,
                            expected: $expectedPrice,
                            actual: $resPriceCurr,
                            delta: EstimateBcMath::sub($resPriceCurr, $expectedPrice, 2),
                        ),
                    );
                    $anomalousRowIndexes[] = $row->rowIndex;
                }
            }

            // Resource line total check: C_curr = bcround(Q_r * P_curr * K_c, 2) (+ addon).
            $lineAmount = $resTotalCurr;
            if ($resQty !== null && $resPriceCurr !== null) {
                if ($resTotalCurr !== null) {
                    $resCheck = $this->checkDualRoundingEquation(
                        quantity: $resQty,
                        price: $resPriceCurr,
                        actualTotal: $resTotalCurr,
                        factors: $resCostFactors,
                        unit: $res->unit,
                        lineToleranceRub: $cfg['line_rounding_tolerance_rub'],
                        lineTolerancePct: $cfg['line_rounding_tolerance_pct'],
                        extraAddon: $res->resourceType === ResourceType::Equipment ? $resAddon : null,
                        coeffToleranceOverride: $cfg['override_coeff_tol_rub'],
                    );
                    if (! $resCheck['matched']) {
                        if ($resCheck['unit_multiplier_mismatch']) {
                            $this->recordDiagnostic(
                                diagnostics: $diagnostics,
                                notes: $notes,
                                diagnostic: new VerificationDiagnostic(
                                    code: 'unit_multiplier_mismatch',
                                    level: 1,
                                    severity: 'warning',
                                    message: "Кратность ресурса «{$res->name}» ({$res->unit}, row_index={$row->rowIndex}): сходится при делении на множитель.",
                                    rowIndex: $row->rowIndex,
                                    expected: $resCheck['expected'],
                                    actual: $resTotalCurr,
                                    delta: $resCheck['delta'],
                                    nonReaskable: true,
                                ),
                            );
                        } else {
                            $msg = "Арифметика ресурса «{$res->name}» (row_index={$row->rowIndex}): ожидалось {$resCheck['expected']} ≠ {$resTotalCurr}.";
                            $this->recordDiagnostic(
                                diagnostics: $diagnostics,
                                notes: $notes,
                                diagnostic: new VerificationDiagnostic(
                                    code: 'resource_arithmetic_mismatch',
                                    level: 1,
                                    severity: 'error',
                                    message: $msg,
                                    rowIndex: $row->rowIndex,
                                    expected: $resCheck['expected'],
                                    actual: $resTotalCurr,
                                    delta: $resCheck['delta'],
                                ),
                            );
                            $anomalousRowIndexes[] = $row->rowIndex;
                            $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
                        }
                    }
                } else {
                    $kRes = EstimateBcMath::multiplyCoefficients($resCostFactors);
                    $lineAmount = EstimateBcMath::add(
                        EstimateBcMath::roundMoney(EstimateBcMath::mul(EstimateBcMath::mul($resQty, $resPriceCurr), $kRes)),
                        $resAddon,
                        EstimateBcMath::MONEY_PRECISION,
                    );
                }
            }

            if ($lineAmount === null) {
                continue;
            }

            // Deductible resource (Class 1): ensure negative sign without double-negating.
            $signedAmount = EstimateBcMath::roundMoney($lineAmount);
            if ($res->isDeductible && bccomp($signedAmount, '0', EstimateBcMath::MONEY_PRECISION) > 0) {
                $signedAmount = EstimateBcMath::mul($signedAmount, '-1', EstimateBcMath::MONEY_PRECISION);
            }

            $isZpm = $this->isMachinistSalaryResource($res);
            if ($isZpm) {
                $zpm = EstimateBcMath::add($zpm, $signedAmount, EstimateBcMath::MONEY_PRECISION);
            } elseif ($res->resourceType === ResourceType::Labor) {
                $ozp = EstimateBcMath::add($ozp, $signedAmount, EstimateBcMath::MONEY_PRECISION);
            } elseif ($res->resourceType === ResourceType::Machine) {
                $em = EstimateBcMath::add($em, $signedAmount, EstimateBcMath::MONEY_PRECISION);
            } elseif ($res->resourceType === ResourceType::Material) {
                if ($res->isDeductible || bccomp($signedAmount, '0', EstimateBcMath::MONEY_PRECISION) < 0) {
                    $hasDeductibleMaterial = true;
                }
                $mat = EstimateBcMath::add($mat, $signedAmount, EstimateBcMath::MONEY_PRECISION);
            } elseif ($res->resourceType === ResourceType::Equipment) {
                $equipment = EstimateBcMath::add($equipment, $signedAmount, EstimateBcMath::MONEY_PRECISION);
            }
        }

        return [
            'has_resources' => $count > 0,
            'count' => $count,
            'ozp' => $ozp,
            'zpm' => $zpm,
            'em' => $em,
            'mat' => $mat,
            'equipment' => $equipment,
            'has_deductible_material' => $hasDeductibleMaterial,
        ];
    }

    /**
     * Проверяет уравнения ПЗ/ФОТ (БИМ vs РИМ) и НР/СП (3 гипотезы + реставрация) на позиции.
     *
     * @param  array{has_resources: bool, count: int, ozp: numeric-string, zpm: numeric-string, em: numeric-string, mat: numeric-string, equipment: numeric-string, has_deductible_material: bool}  $resAgg
     * @param  array{deductible: bool, unaccounted_material: bool, equipment: bool, transport_prr: bool, restoration: bool, pnr: bool}  $exceptions
     * @param  VerifierConfig  $cfg
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     * @param  list<string>  $notes
     * @param  array{integer: int, two_decimals: int, unrounded: int}  $nrSpHits
     */
    private function verifyPositionComponentsAndNrSp(
        VerifiableRow $row,
        VerifiablePassport $passport,
        array $resAgg,
        ?CalcMethod $calcMethod,
        array $exceptions,
        bool $wholeRubleMode,
        array $cfg,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$rowReasons,
        array &$rowNotes,
        array &$notes,
        array &$nrSpHits,
    ): void {
        $hasLaborSplit = $row->ozpCurr !== null
            || $row->zpmCurr !== null
            || ($resAgg['has_resources'] && (bccomp($resAgg['ozp'], '0', 2) !== 0 || bccomp($resAgg['zpm'], '0', 2) !== 0));

        $hasResourceAmounts = $resAgg['has_resources'] && (
            bccomp($resAgg['ozp'], '0', 2) !== 0
            || bccomp($resAgg['zpm'], '0', 2) !== 0
            || bccomp($resAgg['em'], '0', 2) !== 0
            || bccomp($resAgg['mat'], '0', 2) !== 0
            || bccomp($resAgg['equipment'], '0', 2) !== 0
        );

        $hasComponentBreakdown = $row->ozpCurr !== null
            || $row->emCurr !== null
            || $row->zpmCurr !== null
            || $row->matCurr !== null
            || $hasResourceAmounts;

        $ozp = EstimateBcMath::parse($row->ozpCurr) ?? ($hasResourceAmounts ? $resAgg['ozp'] : '0.00');
        $zpm = EstimateBcMath::parse($row->zpmCurr) ?? ($hasResourceAmounts ? $resAgg['zpm'] : '0.00');
        $em = EstimateBcMath::parse($row->emCurr) ?? ($hasResourceAmounts ? $resAgg['em'] : '0.00');
        $mat = EstimateBcMath::parse($row->matCurr) ?? ($hasResourceAmounts ? $resAgg['mat'] : '0.00');
        $equip = $hasResourceAmounts ? $resAgg['equipment'] : '0.00';

        $nComp = max(1, $resAgg['count'], 4);
        $tolPos = $wholeRubleMode
            ? bcmul('1.00', (string) $nComp, 2)
            : EstimateBcMath::max('0.05', bcmul('0.01', (string) max(1, $resAgg['count']), 2), 2);

        $computedPz = null;
        $computedFot = null;

        if ($hasLaborSplit) {
            $computedFot = EstimateBcMath::roundMoney(EstimateBcMath::add($ozp, $zpm));

            // Reconcile declared FOT only when ОЗП/ЗПМ split is present.
            $declaredFot = EstimateBcMath::parse($row->fotCurr);
            if ($declaredFot !== null && ! EstimateBcMath::withinTolerance($computedFot, $declaredFot, $tolPos, 2)) {
                $msg = "ФОТ позиции (row_index={$row->rowIndex}): ОЗП ({$ozp}) + ЗПМ ({$zpm}) = {$computedFot} ≠ {$declaredFot}.";
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'row_arithmetic_mismatch',
                        level: 1,
                        severity: 'error',
                        message: $msg,
                        rowIndex: $row->rowIndex,
                        expected: $computedFot,
                        actual: $declaredFot,
                        delta: EstimateBcMath::sub($declaredFot, $computedFot, 2),
                    ),
                );
                $anomalousRowIndexes[] = $row->rowIndex;
            }
        }

        if ($hasComponentBreakdown) {
            // BIM: ZPM (ОТм) is INSIDE EM — NEVER add ZPM again!
            // RIM: ZPM (4-100-xxx) is EXCLUDED from EM — PZ = OZP + EM_no_ZPM + ZPM + MAT.
            $effectiveMethod = $calcMethod ?? CalcMethod::ResourceIndex;
            if ($effectiveMethod === CalcMethod::BaseIndex) {
                $computedPz = EstimateBcMath::roundMoney(
                    EstimateBcMath::add(
                        EstimateBcMath::add($ozp, $em),
                        EstimateBcMath::add($mat, $equip),
                    ),
                );
            } else {
                $computedPz = EstimateBcMath::roundMoney(
                    EstimateBcMath::add(
                        EstimateBcMath::add($ozp, $em),
                        EstimateBcMath::add($zpm, EstimateBcMath::add($mat, $equip)),
                    ),
                );
            }

            // Reconcile declared direct costs (PZ), with dedicated BIM double-counted ZPM detector!
            $declaredPz = EstimateBcMath::parse($row->directCostsCurr);
            if ($declaredPz !== null && ! EstimateBcMath::withinTolerance($computedPz, $declaredPz, $tolPos, 2)) {
                if ($effectiveMethod === CalcMethod::BaseIndex
                    && bccomp($zpm, '0', 2) > 0
                    && EstimateBcMath::withinTolerance(EstimateBcMath::add($computedPz, $zpm, 2), $declaredPz, $tolPos, 2)
                ) {
                    $msg = "БИМ (row_index={$row->rowIndex}): ЗПМ ({$zpm}) повторно прибавлена к ПЗ (ОТм уже входит в ЭМ)! Ожидалось ПЗ={$computedPz}, получено {$declaredPz}.";
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'bim_zpm_double_counted',
                            level: 1,
                            severity: 'error',
                            message: $msg,
                            rowIndex: $row->rowIndex,
                            expected: $computedPz,
                            actual: $declaredPz,
                            delta: EstimateBcMath::sub($declaredPz, $computedPz, 2),
                        ),
                    );
                } else {
                    $msg = "Прямые затраты позиции (row_index={$row->rowIndex}): расчётное ПЗ={$computedPz} ≠ {$declaredPz}.";
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'row_arithmetic_mismatch',
                            level: 1,
                            severity: 'error',
                            message: $msg,
                            rowIndex: $row->rowIndex,
                            expected: $computedPz,
                            actual: $declaredPz,
                            delta: EstimateBcMath::sub($declaredPz, $computedPz, 2),
                        ),
                    );
                }
                $anomalousRowIndexes[] = $row->rowIndex;
                $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
            }
        }

        // Verify NR / SP (Level 2 math on position: 3-hypothesis autodetector + Class 6 restoration override).
        $effectiveFot = EstimateBcMath::parse($row->fotCurr) ?? $computedFot;
        $effectivePz = EstimateBcMath::parse($row->directCostsCurr) ?? $computedPz;
        $nrAmount = EstimateBcMath::parse($row->nrAmount);
        $spAmount = EstimateBcMath::parse($row->spAmount);

        if ($exceptions['restoration']) {
            $this->verifyRestorationNrSp($row, $effectivePz, $ozp, $nrAmount, $spAmount, $cfg, $diagnostics, $anomalousRowIndexes, $notes);
        } elseif ($exceptions['equipment'] || $exceptions['unaccounted_material']) {
            // Classes 2 & 3: Equipment and unaccounted materials MUST have zero NR/SP even when FOT is absent.
            $zeroTol = $cfg['line_rounding_tolerance_rub'];
            if ($nrAmount !== null && ! EstimateBcMath::withinTolerance('0.00', $nrAmount, $zeroTol, 2)) {
                $msg = "НУЛь НР (row_index={$row->rowIndex}): для оборудования и неучтённых материалов НР должны быть 0.00 ≠ {$nrAmount}.";
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'nr_arithmetic_mismatch',
                        level: 2,
                        severity: 'error',
                        message: $msg,
                        rowIndex: $row->rowIndex,
                        expected: '0.00',
                        actual: $nrAmount,
                        delta: $nrAmount,
                    ),
                );
                $anomalousRowIndexes[] = $row->rowIndex;
                $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
            }
            if ($spAmount !== null && ! EstimateBcMath::withinTolerance('0.00', $spAmount, $zeroTol, 2)) {
                $msg = "Нуль СП (row_index={$row->rowIndex}): для оборудования и неучтённых материалов СП должна быть 0.00 ≠ {$spAmount}.";
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'sp_arithmetic_mismatch',
                        level: 2,
                        severity: 'error',
                        message: $msg,
                        rowIndex: $row->rowIndex,
                        expected: '0.00',
                        actual: $spAmount,
                        delta: $spAmount,
                    ),
                );
                $anomalousRowIndexes[] = $row->rowIndex;
                $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
            }
        } else {
            $order209Active = $passport->frsnDate === null || strcmp($passport->frsnDate, self::ORDER_209_210_EFFECTIVE_DATE) >= 0;
            $ban209NrCoeffs = $order209Active
                && $row->nrTableItem !== null
                && in_array($row->nrTableItem, self::BANNED_NR_TABLE_ITEMS_209_PR, true);
            $isUsmRegime = in_array($passport->taxRegime, [
                TaxRegime::UsnNoVatCompensation,
                TaxRegime::UsnVat5,
                TaxRegime::UsnVat7,
            ], true);

            if ($nrAmount !== null && $effectiveFot !== null && ($row->nrRateBase !== null || $row->nrRateApplied !== null)) {
                $this->verifySingleNrSpLine(
                    kind: 'nr',
                    rowIndex: $row->rowIndex,
                    base: $effectiveFot,
                    rateBase: $row->nrRateBase,
                    coeff: $row->nrCoeff,
                    rateApplied: $row->nrRateApplied,
                    declaredAmount: $nrAmount,
                    cfg: $cfg,
                    diagnostics: $diagnostics,
                    anomalousRowIndexes: $anomalousRowIndexes,
                    notes: $notes,
                    nrSpHits: $nrSpHits,
                    banProhibited209Coeffs: $ban209NrCoeffs,
                    usmRequiredCoeff: $isUsmRegime ? '0.85' : null,
                );
            }

            if ($spAmount !== null && $effectiveFot !== null && ($row->spRateBase !== null || $row->spRateApplied !== null)) {
                $this->verifySingleNrSpLine(
                    kind: 'sp',
                    rowIndex: $row->rowIndex,
                    base: $effectiveFot,
                    rateBase: $row->spRateBase,
                    coeff: $row->spCoeff,
                    rateApplied: $row->spRateApplied,
                    declaredAmount: $spAmount,
                    cfg: $cfg,
                    diagnostics: $diagnostics,
                    anomalousRowIndexes: $anomalousRowIndexes,
                    notes: $notes,
                    nrSpHits: $nrSpHits,
                    usmRequiredCoeff: $isUsmRegime ? '0.80' : null,
                );
            }
        }

        // Reconcile Position Total = PZ + NR + SP (when PZ and NR/SP are present).
        $declaredTotal = EstimateBcMath::parse($row->totalPriceCurr);
        if ($declaredTotal !== null && $effectivePz !== null && ($nrAmount !== null || $spAmount !== null)) {
            $expectedTotal = EstimateBcMath::roundMoney(
                EstimateBcMath::add(
                    $effectivePz,
                    EstimateBcMath::add($nrAmount ?? '0.00', $spAmount ?? '0.00'),
                ),
            );
            if (! EstimateBcMath::withinTolerance($expectedTotal, $declaredTotal, $tolPos, 2)) {
                $msg = "Итого позиции (row_index={$row->rowIndex}): ПЗ + НР + СП = {$expectedTotal} ≠ {$declaredTotal}.";
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'row_arithmetic_mismatch',
                        level: 1,
                        severity: 'error',
                        message: $msg,
                        rowIndex: $row->rowIndex,
                        expected: $expectedTotal,
                        actual: $declaredTotal,
                        delta: EstimateBcMath::sub($declaredTotal, $expectedTotal, 2),
                    ),
                );
                $anomalousRowIndexes[] = $row->rowIndex;
                $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
            }
        }
    }

    /**
     * Class 6: Ремонтно-реставрационные работы (база 1984 г.) — отключаем инвариант «база = ФОТ»:
     * `НР = 21.9% от ПЗ` (или `85% от ОТ`), `СП = 8% от (ПЗ + НР)`.
     *
     * @param  numeric-string|null  $pz
     * @param  numeric-string  $ozp
     * @param  numeric-string|null  $nrAmount
     * @param  numeric-string|null  $spAmount
     * @param  VerifierConfig  $cfg
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  list<string>  $notes
     */
    private function verifyRestorationNrSp(
        VerifiableRow $row,
        ?string $pz,
        string $ozp,
        ?string $nrAmount,
        ?string $spAmount,
        array $cfg,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$notes,
    ): void {
        if ($nrAmount !== null && $pz !== null) {
            $nrFromPz = EstimateBcMath::roundMoney(EstimateBcMath::mul($pz, '0.219'));
            $nrFromOzp = EstimateBcMath::roundMoney(EstimateBcMath::mul($ozp, '0.85'));
            $tol = EstimateBcMath::max(
                $cfg['line_rounding_tolerance_rub'],
                EstimateBcMath::mul(EstimateBcMath::abs($nrFromPz), $cfg['line_rounding_tolerance_pct']),
            );

            $matches = EstimateBcMath::withinTolerance($nrFromPz, $nrAmount, $tol, 2)
                || EstimateBcMath::withinTolerance($nrFromOzp, $nrAmount, $tol, 2);

            if (! $matches && $row->nrRateApplied !== null) {
                $rate = EstimateBcMath::parse($row->nrRateApplied);
                if ($rate !== null) {
                    $base = $row->nrSpBaseOverride === 'ozp' ? $ozp : $pz;
                    $custom = EstimateBcMath::roundMoney(EstimateBcMath::div(EstimateBcMath::mul($base, $rate), '100'));
                    $matches = EstimateBcMath::withinTolerance($custom, $nrAmount, $tol, 2);
                }
            }

            if (! $matches) {
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'restoration_nr_sp_mismatch',
                        level: 2,
                        severity: 'error',
                        message: "Реставрация НР (row_index={$row->rowIndex}): ожидалось {$nrFromPz} (21.9% ПЗ) или {$nrFromOzp} (85% ОТ), получено {$nrAmount}.",
                        rowIndex: $row->rowIndex,
                        expected: $nrFromPz,
                        actual: $nrAmount,
                        delta: EstimateBcMath::sub($nrAmount, $nrFromPz, 2),
                    ),
                );
                $anomalousRowIndexes[] = $row->rowIndex;
            }
        }

        if ($spAmount !== null && $pz !== null) {
            $spBase = EstimateBcMath::add($pz, $nrAmount ?? '0.00', 2);
            $expectedSp = EstimateBcMath::roundMoney(EstimateBcMath::mul($spBase, '0.08'));
            $tol = EstimateBcMath::max(
                $cfg['line_rounding_tolerance_rub'],
                EstimateBcMath::mul(EstimateBcMath::abs($expectedSp), $cfg['line_rounding_tolerance_pct']),
            );

            $matches = EstimateBcMath::withinTolerance($expectedSp, $spAmount, $tol, 2);
            if (! $matches && $row->spRateApplied !== null) {
                $rate = EstimateBcMath::parse($row->spRateApplied);
                if ($rate !== null) {
                    $custom = EstimateBcMath::roundMoney(EstimateBcMath::div(EstimateBcMath::mul($spBase, $rate), '100'));
                    $matches = EstimateBcMath::withinTolerance($custom, $spAmount, $tol, 2);
                }
            }

            if (! $matches) {
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'restoration_nr_sp_mismatch',
                        level: 2,
                        severity: 'error',
                        message: "Реставрация СП (row_index={$row->rowIndex}): ожидалось {$expectedSp} (8% от ПЗ+НР), получено {$spAmount}.",
                        rowIndex: $row->rowIndex,
                        expected: $expectedSp,
                        actual: $spAmount,
                        delta: EstimateBcMath::sub($spAmount, $expectedSp, 2),
                    ),
                );
                $anomalousRowIndexes[] = $row->rowIndex;
            }
        }
    }

    /**
     * Проверяет НР или СП по 3-гипотезному автодетектору округления процента (`04 §5.2`)
     * и независимому понижающему коэффициенту УСН (`0.85` для НР, `0.80` для СП).
     *
     * @param  'nr'|'sp'  $kind
     * @param  numeric-string  $base
     * @param  numeric-string  $declaredAmount
     * @param  numeric-string|null  $usmRequiredCoeff
     * @param  VerifierConfig  $cfg
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  list<string>  $notes
     * @param  array{integer: int, two_decimals: int, unrounded: int}  $nrSpHits
     */
    private function verifySingleNrSpLine(
        string $kind,
        int $rowIndex,
        string $base,
        ?string $rateBase,
        ?string $coeff,
        ?string $rateApplied,
        string $declaredAmount,
        array $cfg,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$notes,
        array &$nrSpHits,
        bool $banProhibited209Coeffs = false,
        ?string $usmRequiredCoeff = null,
    ): void {
        $rBase = EstimateBcMath::parse($rateBase);
        $k = EstimateBcMath::parse($coeff) ?? '1';
        $rApplied = EstimateBcMath::parse($rateApplied);
        $mode = $cfg['nr_sp_rate_rounding_mode'];

        // Ban K=1.03 and K=1.15 from establishing valid NR arithmetic on applicable post-effective-date items (209/пр).
        $effectiveK = $k;
        $coeffWasBanned = false;
        if ($banProhibited209Coeffs) {
            foreach (self::BANNED_NR_COEFFS_209_PR as $banned) {
                if (bccomp($k, $banned, 4) === 0) {
                    $effectiveK = '1';
                    $coeffWasBanned = true;
                    break;
                }
            }
        }

        // Build candidate coefficients respecting independent USM NR (0.85) / SP (0.80) reduction.
        /** @var list<numeric-string> $candidateKs */
        $candidateKs = [$effectiveK];
        if ($usmRequiredCoeff !== null) {
            $swappedUsmCoeff = $usmRequiredCoeff === '0.85' ? '0.80' : '0.85';
            if ($coeff === null || $coeffWasBanned || bccomp($effectiveK, '1', 4) === 0) {
                $candidateKs = [$usmRequiredCoeff];
            } elseif (bccomp($effectiveK, $usmRequiredCoeff, 4) === 0) {
                $candidateKs = [$usmRequiredCoeff];
            } elseif (bccomp($effectiveK, $swappedUsmCoeff, 4) === 0 || bccomp($effectiveK, $usmRequiredCoeff, 4) > 0) {
                $candidateKs = [EstimateBcMath::multiplyCoefficients([$effectiveK, $usmRequiredCoeff])];
            } else {
                // When K < usmRequiredCoeff (e.g. 0.765 = 0.9 * 0.85), allow either K*usm or already-combined K.
                $candidateKs = [
                    EstimateBcMath::multiplyCoefficients([$effectiveK, $usmRequiredCoeff]),
                    $effectiveK,
                ];
            }
        }

        $matched = false;
        $referenceExpected = $declaredAmount;

        if ($rBase !== null) {
            $modesToTest = $mode === 'auto' ? ['integer', 'two_decimals', 'unrounded'] : [$mode];
            foreach ($candidateKs as $candIdx => $candidateK) {
                $hypotheses = $this->evaluateNrSpHypotheses($base, $rBase, $candidateK);
                if ($candIdx === 0) {
                    $referenceExpected = $hypotheses[$mode === 'auto' ? 'two_decimals' : $mode] ?? $hypotheses['two_decimals'];
                }

                $exactMatches = [];
                $tolerantMatches = [];

                foreach ($modesToTest as $candidateMode) {
                    if (! isset($hypotheses[$candidateMode])) {
                        continue;
                    }
                    $expected = $hypotheses[$candidateMode];
                    if (EstimateBcMath::withinTolerance($expected, $declaredAmount, $cfg['line_rounding_tolerance_rub'], 2)) {
                        $exactMatches[] = $candidateMode;
                    } else {
                        $tol = EstimateBcMath::max(
                            $cfg['line_rounding_tolerance_rub'],
                            EstimateBcMath::mul(EstimateBcMath::abs($expected), $cfg['line_rounding_tolerance_pct']),
                        );
                        if (EstimateBcMath::withinTolerance($expected, $declaredAmount, $tol, 2)) {
                            $tolerantMatches[] = $candidateMode;
                        }
                    }
                }

                $winningModes = $exactMatches !== [] ? $exactMatches : $tolerantMatches;

                // When BOTH base rate and applied rate are supplied, applied_rate MUST agree with reconstructed rate(s).
                if ($rApplied !== null) {
                    $kRounded7 = EstimateBcMath::roundCoefficient($candidateK);
                    $rawRate = EstimateBcMath::mul($rBase, $kRounded7, EstimateBcMath::INTERMEDIATE_SCALE);
                    $allowedRates = [
                        'integer' => EstimateBcMath::round($rawRate, 0),
                        'two_decimals' => EstimateBcMath::round($rawRate, 2),
                        'unrounded' => $rawRate,
                    ];
                    $modesToCheckRate = $winningModes !== [] ? $winningModes : $modesToTest;
                    $rateAgrees = false;
                    foreach ($modesToCheckRate as $m) {
                        if (isset($allowedRates[$m]) && EstimateBcMath::withinTolerance($allowedRates[$m], $rApplied, '0.01', 4)) {
                            $rateAgrees = true;
                            break;
                        }
                    }
                    if (! $rateAgrees) {
                        $winningModes = [];
                    }
                }

                if ($winningModes !== []) {
                    foreach ($winningModes as $winningMode) {
                        $nrSpHits[$winningMode]++;
                        $matched = true;
                    }
                    break;
                }
            }
        } elseif ($rApplied !== null) {
            // Use printed applied_rate ONLY as fallback when base calculation cannot be reconstructed.
            $directExpected = EstimateBcMath::roundMoney(
                EstimateBcMath::div(EstimateBcMath::mul($base, $rApplied), '100'),
            );
            $referenceExpected = $directExpected;
            $tol = EstimateBcMath::max(
                $cfg['line_rounding_tolerance_rub'],
                EstimateBcMath::mul(EstimateBcMath::abs($directExpected), $cfg['line_rounding_tolerance_pct']),
            );
            if (EstimateBcMath::withinTolerance($directExpected, $declaredAmount, $tol, 2)) {
                $matched = true;
            }
        }

        if (! $matched) {
            $label = $kind === 'nr' ? 'НР' : 'СП';
            $code = $kind === 'nr' ? 'nr_arithmetic_mismatch' : 'sp_arithmetic_mismatch';
            $usmSuffix = $usmRequiredCoeff !== null ? " (УСН K={$usmRequiredCoeff})" : '';
            $this->recordDiagnostic(
                diagnostics: $diagnostics,
                notes: $notes,
                diagnostic: new VerificationDiagnostic(
                    code: $code,
                    level: 2,
                    severity: 'error',
                    message: "Расчёт {$label}{$usmSuffix} (row_index={$rowIndex}): ФОТ={$base}, ожидалось {$referenceExpected} ≠ {$declaredAmount}.",
                    rowIndex: $rowIndex,
                    expected: $referenceExpected,
                    actual: $declaredAmount,
                    delta: EstimateBcMath::sub($declaredAmount, $referenceExpected, 2),
                ),
            );
            $anomalousRowIndexes[] = $rowIndex;
        }
    }

    /**
     * Уровень 2: иерархический стек `[section_acc, subsection_acc]` (чинит сброс раздела на каждом подразделе!)
     * и проверка монотонности `source_position_number` с формированием точного `SectionRepairTarget`.
     *
     * @param  list<VerifiableRow>  $rows
     * @param  VerifierConfig  $cfg
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<SectionRepairTarget>  $repairTargets
     * @param  list<int>  $anomalousRowIndexes
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     * @param  list<string>  $notes
     */
    private function verifyLevel2SectionsAndGaps(
        array $rows,
        int $estimateOrdinal,
        array $cfg,
        array &$diagnostics,
        array &$repairTargets,
        array &$anomalousRowIndexes,
        array &$rowReasons,
        array &$rowNotes,
        array &$notes,
    ): void {
        $chapter = null;
        $chapters = [];
        $sectionTitle = 'Документ';
        $sectionHeaderRowIndex = null;
        $sectionAcc = '0.00';
        $sectionItemCount = 0;
        // Все позиции области, включая позиции без текущей цены. Отличает потерю
        // строк раздела от позиций, оценённых в другом уровне цен.
        $sectionItemRows = 0;
        $sectionBaseItems = 0;
        $sectionRowIndexes = [];
        $sectionPages = [];
        $sectionMissingPositions = [];
        $sectionHadSubtotal = false;

        $subsectionOpen = false;
        $subsectionTitle = null;
        $subsectionHeaderRowIndex = null;
        $subsectionAcc = '0.00';
        $subsectionItemCount = 0;
        $subsectionItemRows = 0;
        $subsectionBaseItems = 0;
        $subsectionRowIndexes = [];
        $subsectionPages = [];
        $subsectionMissingPositions = [];

        $prevMajorPos = null;
        $prevRawPos = null;

        foreach ($rows as $row) {
            if ($row->rowType === RowType::SectionHeader) {
                $this->appendUnclosedGapTarget(
                    $sectionTitle,
                    $sectionAcc,
                    $sectionRowIndexes,
                    $sectionPages,
                    $sectionMissingPositions,
                    $sectionHadSubtotal,
                    $repairTargets,
                    $estimateOrdinal,
                    $sectionHeaderRowIndex,
                );

                $sectionTitle = trim($row->name) !== '' ? trim($row->name) : "Раздел #{$row->rowIndex}";
                $chapter = preg_match('/^(?:глава|гл\.)\s*№?\s*(\d+)\b/iu', $sectionTitle, $match) === 1 ? (int) $match[1] : null;
                $sectionHeaderRowIndex = $row->rowIndex;
                $sectionAcc = '0.00';
                $sectionItemCount = 0;
                $sectionItemRows = 0;
                $sectionBaseItems = 0;
                $sectionRowIndexes = [];
                $sectionPages = $row->pageNumber !== null ? [$row->pageNumber] : [];
                $sectionMissingPositions = [];
                $sectionHadSubtotal = false;

                $subsectionOpen = false;
                $subsectionTitle = null;
                $subsectionHeaderRowIndex = null;
                $subsectionAcc = '0.00';
                $subsectionItemCount = 0;
                $subsectionItemRows = 0;
                $subsectionBaseItems = 0;
                $subsectionRowIndexes = [];
                $subsectionPages = [];
                $subsectionMissingPositions = [];

                // Reset per-section position tracking so numbering restarting at 1 still detects gaps inside each section.
                $prevMajorPos = null;
                $prevRawPos = null;

                continue;
            }

            if ($row->rowType === RowType::SubsectionHeader) {
                // CRITICAL FIX (EV-1 / 04 §5.2): opening a subsection MUST NOT reset $sectionAcc!
                $subsectionOpen = true;
                $subsectionTitle = trim($row->name) !== '' ? trim($row->name) : "Подраздел #{$row->rowIndex}";
                $subsectionHeaderRowIndex = $row->rowIndex;
                $subsectionAcc = '0.00';
                $subsectionItemCount = 0;
                $subsectionItemRows = 0;
                $subsectionBaseItems = 0;
                $subsectionRowIndexes = [];
                $subsectionPages = $row->pageNumber !== null ? [$row->pageNumber] : [];
                $subsectionMissingPositions = [];

                if ($row->pageNumber !== null) {
                    $sectionPages[] = $row->pageNumber;
                }

                continue;
            }

            if ($row->rowType === RowType::Item) {
                if ($this->isReturnableLabel($row->name)) {
                    continue;
                }

                $sectionItemRows++;
                if ($subsectionOpen) {
                    $subsectionItemRows++;
                }

                if ($row->pageNumber !== null) {
                    $sectionPages[] = $row->pageNumber;
                    if ($subsectionOpen) {
                        $subsectionPages[] = $row->pageNumber;
                    }
                }

                // Check source_position_number monotonicity (supports fractional 9.1, 9.2, 7.2.1).
                $parsedPos = $this->parseSourcePositionNumber($row->sourcePositionNumber);
                if ($parsedPos !== null) {
                    $major = $parsedPos[0];
                    if ($prevMajorPos !== null && $major > $prevMajorPos + 1) {
                        $missing = $this->buildMissingPositionList($prevMajorPos, $major);
                        $sectionMissingPositions = [...$sectionMissingPositions, ...$missing];
                        if ($subsectionOpen) {
                            $subsectionMissingPositions = [...$subsectionMissingPositions, ...$missing];
                        }
                        $msg = sprintf(
                            'Разрыв нумерации позиций в «%s»: %s → %s (пропущены: %s).',
                            $subsectionOpen && $subsectionTitle !== null ? $subsectionTitle : $sectionTitle,
                            $prevRawPos ?? (string) $prevMajorPos,
                            $row->sourcePositionNumber ?? (string) $major,
                            implode(', ', $missing),
                        );
                        $this->recordDiagnostic(
                            diagnostics: $diagnostics,
                            notes: $notes,
                            diagnostic: new VerificationDiagnostic(
                                code: 'numbering_gap',
                                level: 2,
                                severity: 'warning',
                                message: $msg,
                                rowIndex: $row->rowIndex,
                                context: [
                                    'previous' => $prevRawPos,
                                    'current' => $row->sourcePositionNumber,
                                    'missing' => $missing,
                                ],
                            ),
                        );
                        $anomalousRowIndexes[] = $row->rowIndex;
                        $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::NumberingGap, $msg);
                    }
                    if ($prevMajorPos === null || $major >= $prevMajorPos) {
                        $prevMajorPos = $major;
                        $prevRawPos = $row->sourcePositionNumber;
                    }
                }

                $amount = EstimateBcMath::parse($row->totalPriceCurr);
                // Накапливаем только позиции. Подытоги главы и подразделов не добавляют стоимость.
                if ($chapter !== null) {
                    $chapters[$chapter] ??= ['sum' => '0.00', 'item_rows' => 0, 'priced_items' => 0, 'base_items' => 0];
                    $chapters[$chapter]['item_rows']++;
                }
                if ($amount !== null) {
                    $rounded = EstimateBcMath::roundMoney($amount);
                    if ($chapter !== null) {
                        $chapters[$chapter]['sum'] = EstimateBcMath::add($chapters[$chapter]['sum'], $rounded, 2);
                        $chapters[$chapter]['priced_items']++;
                    }
                    $sectionAcc = EstimateBcMath::add($sectionAcc, $rounded, EstimateBcMath::MONEY_PRECISION);
                    $sectionItemCount++;
                    $sectionRowIndexes[] = $row->rowIndex;

                    if ($subsectionOpen) {
                        $subsectionAcc = EstimateBcMath::add($subsectionAcc, $rounded, EstimateBcMath::MONEY_PRECISION);
                        $subsectionItemCount++;
                        $subsectionRowIndexes[] = $row->rowIndex;
                    }
                } elseif (EstimateBcMath::parse($row->totalPriceBase) !== null) {
                    $sectionBaseItems++;
                    if ($chapter !== null) {
                        $chapters[$chapter]['base_items']++;
                    }
                    if ($subsectionOpen) {
                        $subsectionBaseItems++;
                    }
                }

                continue;
            }

            if ($row->rowType !== RowType::Subtotal) {
                continue;
            }

            // Classify component/position subtotal rows (FOT, NR, SP, ПЗ, Всего по позиции) BEFORE closing a section!
            if ($this->isComponentOrPositionSubtotal($row)) {
                continue;
            }

            $declared = EstimateBcMath::parse($row->totalPriceCurr);
            if ($declared === null) {
                continue;
            }

            // Накопительный итог ССР может следовать и за итогом, и за пустой главой.
            // Он не закрывает текущую область и не заменяет её собственный подытог.
            $range = $this->chapterRange($row->name);
            if ($range !== null) {
                [$first, $last] = $range;
                $sum = '0.00';
                $counts = ['item_rows' => 0, 'priced_items' => 0, 'base_items' => 0];
                foreach ($chapters as $number => $cost) {
                    if ($number < $first || $number > $last) {
                        continue;
                    }
                    $sum = EstimateBcMath::add($sum, $cost['sum'], 2);
                    $counts['item_rows'] += $cost['item_rows'];
                    $counts['priced_items'] += $cost['priced_items'];
                    $counts['base_items'] += $cost['base_items'];
                }
                $total = EstimateBcMath::roundMoney($declared);
                $tol = $this->sectionTolerance($counts['priced_items'], $total, $cfg);
                if (! EstimateBcMath::withinTolerance($sum, $total, $tol, 2)) {
                    $note = "Итог глав {$first}–{$last} равен {$total}, сумма позиций {$sum} (row_index={$row->rowIndex})";
                    $this->recordDiagnostic($diagnostics, $notes, new VerificationDiagnostic(
                        code: 'section_subtotal_mismatch',
                        level: 2,
                        severity: 'error',
                        message: $note,
                        rowIndex: $row->rowIndex,
                        expected: $sum,
                        actual: $total,
                        delta: EstimateBcMath::sub($total, $sum, 2),
                        context: [...$counts, 'chapter_range' => $range],
                    ));
                    $anomalousRowIndexes[] = $row->rowIndex;
                    $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::ArithmeticMismatch, $note);
                }

                continue;
            }

            // «Итого по смете», оставленное строкой после разделов, относится ко всей смете.
            // Сравнение с последним разделом дало бы ложную потерю; общий итог проверяет уровень 3.
            if ($sectionHeaderRowIndex !== null && $this->isEstimateLevelSubtotal($row)) {
                continue;
            }

            // Повторный подытог сразу после закрытия области («Итого по разделу» → «Всего по разделу»)
            // не относится ни к одной позиции. Сравнение с нулём дало бы ложную потерю раздела.
            // Раздел с заголовком без позиций по-прежнему сверяется: это признак потерянных строк.
            if (! $subsectionOpen && $sectionHadSubtotal && $sectionItemRows === 0) {
                continue;
            }
            $declaredRounded = EstimateBcMath::roundMoney($declared);
            if ($row->pageNumber !== null) {
                $sectionPages[] = $row->pageNumber;
                if ($subsectionOpen) {
                    $subsectionPages[] = $row->pageNumber;
                }
            }

            $isSubsectionSubtotal = $this->isSubsectionSubtotal($row, $subsectionOpen, $subsectionItemCount);

            if ($isSubsectionSubtotal) {
                $tol = $this->sectionTolerance($subsectionItemCount, $declaredRounded, $cfg);
                if (! EstimateBcMath::withinTolerance($subsectionAcc, $declaredRounded, $tol, EstimateBcMath::MONEY_PRECISION)) {
                    $delta = EstimateBcMath::sub($declaredRounded, $subsectionAcc, EstimateBcMath::MONEY_PRECISION);
                    $affected = [...$subsectionRowIndexes, $row->rowIndex];
                    $anomalousRowIndexes = [...$anomalousRowIndexes, ...$affected];
                    $note = "арифметика подраздела: сумма позиций {$subsectionAcc} ≠ subtotal {$declaredRounded} (row_index={$row->rowIndex})";
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'subsection_subtotal_mismatch',
                            level: 2,
                            severity: 'error',
                            message: $note,
                            rowIndex: $row->rowIndex,
                            expected: $subsectionAcc,
                            actual: $declaredRounded,
                            delta: $delta,
                            context: ['item_rows' => $subsectionItemRows, 'priced_items' => $subsectionItemCount, 'base_items' => $subsectionBaseItems],
                        ),
                    );
                    foreach ($affected as $idx) {
                        $this->addRowIssue($rowReasons, $rowNotes, $idx, RowQualityReason::ArithmeticMismatch, $note);
                    }
                    [$subStart, $subEnd] = self::resolvePageBounds($subsectionPages);
                    $subTargetTitle = $subsectionTitle ?? $sectionTitle;
                    $subHeaderIdx = $subsectionHeaderRowIndex ?? $sectionHeaderRowIndex;
                    $repairTargets[] = new SectionRepairTarget(
                        sectionId: $subTargetTitle,
                        pageRange: self::formatPageRange($subsectionPages),
                        missingPositionNumbers: array_values(array_unique($subsectionMissingPositions)),
                        declaredSubtotal: $declaredRounded,
                        computedSubtotal: $subsectionAcc,
                        delta: $delta,
                        anomalousRowIndexes: $affected,
                        reason: 'section_gap_or_subtotal',
                        estimateOrdinal: $estimateOrdinal,
                        sectionIdentity: self::buildSectionIdentity($estimateOrdinal, $subTargetTitle, $subHeaderIdx),
                        pageStart: $subStart,
                        pageEnd: $subEnd,
                    );
                }

                // Close ONLY the subsection accumulator — preserve $sectionAcc!
                $subsectionOpen = false;
                $subsectionTitle = null;
                $subsectionHeaderRowIndex = null;
                $subsectionAcc = '0.00';
                $subsectionItemCount = 0;
                $subsectionItemRows = 0;
                $subsectionBaseItems = 0;
                $subsectionRowIndexes = [];
                $subsectionPages = [];
                $subsectionMissingPositions = [];

                continue;
            }

            // Section subtotal.
            $sectionHadSubtotal = true;
            $tol = $this->sectionTolerance($sectionItemCount, $declaredRounded, $cfg);
            if (! EstimateBcMath::withinTolerance($sectionAcc, $declaredRounded, $tol, EstimateBcMath::MONEY_PRECISION)) {
                $delta = EstimateBcMath::sub($declaredRounded, $sectionAcc, EstimateBcMath::MONEY_PRECISION);
                $affected = [...$sectionRowIndexes, $row->rowIndex];
                $anomalousRowIndexes = [...$anomalousRowIndexes, ...$affected];
                $note = "арифметика раздела: сумма позиций {$sectionAcc} ≠ subtotal {$declaredRounded} (row_index={$row->rowIndex})";
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'section_subtotal_mismatch',
                        level: 2,
                        severity: 'error',
                        message: $note,
                        rowIndex: $row->rowIndex,
                        expected: $sectionAcc,
                        actual: $declaredRounded,
                        delta: $delta,
                        context: ['item_rows' => $sectionItemRows, 'priced_items' => $sectionItemCount, 'base_items' => $sectionBaseItems],
                    ),
                );
                foreach ($affected as $idx) {
                    $this->addRowIssue($rowReasons, $rowNotes, $idx, RowQualityReason::ArithmeticMismatch, $note);
                }
                [$secStart, $secEnd] = self::resolvePageBounds($sectionPages);
                $repairTargets[] = new SectionRepairTarget(
                    sectionId: $sectionTitle,
                    pageRange: self::formatPageRange($sectionPages),
                    missingPositionNumbers: array_values(array_unique($sectionMissingPositions)),
                    declaredSubtotal: $declaredRounded,
                    computedSubtotal: $sectionAcc,
                    delta: $delta,
                    anomalousRowIndexes: $affected,
                    reason: 'section_gap_or_subtotal',
                    estimateOrdinal: $estimateOrdinal,
                    sectionIdentity: self::buildSectionIdentity($estimateOrdinal, $sectionTitle, $sectionHeaderRowIndex),
                    pageStart: $secStart,
                    pageEnd: $secEnd,
                );
            }

            // Reset both section and subsection accumulators after closing section subtotal.
            $sectionAcc = '0.00';
            $sectionItemCount = 0;
            $sectionItemRows = 0;
            $sectionBaseItems = 0;
            $sectionRowIndexes = [];
            $sectionPages = [];
            $sectionMissingPositions = [];
            $subsectionOpen = false;
            $subsectionTitle = null;
            $subsectionHeaderRowIndex = null;
            $subsectionAcc = '0.00';
            $subsectionItemCount = 0;
            $subsectionItemRows = 0;
            $subsectionBaseItems = 0;
            $subsectionRowIndexes = [];
            $subsectionPages = [];
            $subsectionMissingPositions = [];
        }

        $this->appendUnclosedGapTarget(
            $sectionTitle,
            $sectionAcc,
            $sectionRowIndexes,
            $sectionPages,
            $sectionMissingPositions,
            $sectionHadSubtotal,
            $repairTargets,
            $estimateOrdinal,
            $sectionHeaderRowIndex,
        );
    }

    /**
     * @param  list<int>  $sectionRowIndexes
     * @param  list<int>  $sectionPages
     * @param  list<string>  $sectionMissingPositions
     * @param  list<SectionRepairTarget>  $repairTargets
     */
    private function appendUnclosedGapTarget(
        string $sectionTitle,
        string $sectionAcc,
        array $sectionRowIndexes,
        array $sectionPages,
        array $sectionMissingPositions,
        bool $sectionHadSubtotal,
        array &$repairTargets,
        int $estimateOrdinal = 1,
        ?int $sectionHeaderRowIndex = null,
    ): void {
        if ($sectionMissingPositions === [] || $sectionHadSubtotal) {
            return;
        }

        [$secStart, $secEnd] = self::resolvePageBounds($sectionPages);
        $repairTargets[] = new SectionRepairTarget(
            sectionId: $sectionTitle,
            pageRange: self::formatPageRange($sectionPages),
            missingPositionNumbers: array_values(array_unique($sectionMissingPositions)),
            declaredSubtotal: $sectionAcc,
            computedSubtotal: $sectionAcc,
            delta: '0.00',
            anomalousRowIndexes: $sectionRowIndexes,
            reason: 'section_gap_or_subtotal',
            estimateOrdinal: $estimateOrdinal,
            sectionIdentity: self::buildSectionIdentity($estimateOrdinal, $sectionTitle, $sectionHeaderRowIndex),
            pageStart: $secStart,
            pageEnd: $secEnd,
        );
    }

    /**
     * Уровень 3: приоритетный поиск итога (словарь `estimate_total_labels`), масштаб `×1000`,
     * исключение возвратных сумм и полная матрица ВСЕХ 5 налоговых режимов 2026 (ФЗ № 425-ФЗ).
     *
     * @param  list<VerifiableRow>  $rows
     * @param  array<string, list<string>>  $aliases
     * @param  VerifierConfig  $cfg
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  list<string>  $notes
     * @param  array{integer: int, two_decimals: int, unrounded: int}  $nrSpHits
     * @return array{scale_thousand_detected: bool, tax_regime: ?TaxRegime, resolved_grand_total: ?numeric-string, computed_grand_total: ?numeric-string, grand_total_delta: ?numeric-string}
     */
    private function verifyLevel3TotalsAndTaxes(
        VerifiableEstimate $estimate,
        array $rows,
        ?CalcMethod $calcMethod,
        array $aliases,
        array $cfg,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$notes,
        array &$nrSpHits,
    ): array {
        $totals = $estimate->totals;
        $itemSum = '0.00';
        $hasItemsWithPrice = false;
        $hasItemsWithBasePriceOnly = false;
        $hasItemsWithoutAmount = false;

        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item || $this->isReturnableLabel($row->name)) {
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

        // Classify totals via kind + estimate_total_labels dictionary aliases.
        $grandTotalLine = null;
        $subtotalWithCompLine = null;
        $subtotalNoVatLine = null;
        $legacyTotalLine = null;
        $compensationLine = null;
        $returnableLine = null;
        $toPayLine = null;
        $overheadNode = null;
        $profitNode = null;
        $vatLines = [];
        $components = [
            'materials' => null,
            'machines' => null,
            'machinist_salary' => null,
            'equipment' => null,
            'overhead' => null,
            'profit' => null,
            'labor' => null,
            'direct_costs' => null,
            'contingency_reserve' => null,
            'st149_exempt_deduction' => null,
        ];

        foreach ($totals as $node) {
            $category = $this->classifyTotalNode($node, $aliases);

            if ($category === 'returnable_informational') {
                $returnableLine ??= $node;

                continue;
            }

            if ($category === 'to_pay') {
                $toPayLine ??= $node;

                continue;
            }

            if ($category === 'grand_total') {
                $grandTotalLine ??= $node;
            } elseif ($category === 'subtotal_with_compensation') {
                $subtotalWithCompLine ??= $node;
            } elseif ($category === 'subtotal_no_vat') {
                $subtotalNoVatLine ??= $node;
            } elseif ($category === 'input_vat_compensation') {
                $compensationLine ??= $node;
            } elseif (in_array($category, ['vat', 'vat_standard_22', 'vat_transitional_20', 'vat_reduced_10', 'vat_usn_5', 'vat_usn_7'], true)) {
                $vatLines[] = ['node' => $node, 'category' => $category];
            } elseif ($category === 'legacy_total') {
                $legacyTotalLine ??= $node;
            } elseif (array_key_exists($category, $components)) {
                $val = EstimateBcMath::parse($node->value);
                if ($val !== null) {
                    $components[$category] = EstimateBcMath::roundMoney($val);
                }
                if ($category === 'overhead') {
                    $overheadNode ??= $node;
                } elseif ($category === 'profit') {
                    $profitNode ??= $node;
                }
            }
        }

        // Fallback: when declared compensation is explicitly 0 (or missing footer components and compensation is 0),
        // accumulate row-level materials/machines/nr/sp so skipped USN compensation is still caught cleanly.
        $declaredCompRaw = $compensationLine !== null
            ? EstimateBcMath::parse($compensationLine->value)
            : EstimateBcMath::parse($estimate->passport->inputVatCompensationAmount);
        $isZeroCompensation = $declaredCompRaw !== null && bccomp(EstimateBcMath::roundMoney($declaredCompRaw), '0', 2) === 0;
        $hasFooterMaterials = $components['materials'] !== null;
        $hasFooterMachines = $components['machines'] !== null;
        $hasFooterOverhead = $components['overhead'] !== null;
        $hasFooterProfit = $components['profit'] !== null;
        if ($isZeroCompensation) {
            foreach ($rows as $row) {
                if ($row->rowType !== RowType::Item || $this->isReturnableLabel($row->name)) {
                    continue;
                }
                if (! $hasFooterMaterials && $row->matCurr !== null && ($m = EstimateBcMath::parse($row->matCurr)) !== null) {
                    $components['materials'] = EstimateBcMath::add($components['materials'] ?? '0.00', EstimateBcMath::roundMoney($m), 2);
                }
                if (! $hasFooterMachines && $row->emCurr !== null && ($em = EstimateBcMath::parse($row->emCurr)) !== null) {
                    $components['machines'] = EstimateBcMath::add($components['machines'] ?? '0.00', EstimateBcMath::roundMoney($em), 2);
                }
                if (! $hasFooterOverhead && $row->nrAmount !== null && ($nr = EstimateBcMath::parse($row->nrAmount)) !== null) {
                    $components['overhead'] = EstimateBcMath::add($components['overhead'] ?? '0.00', EstimateBcMath::roundMoney($nr), 2);
                }
                if (! $hasFooterProfit && $row->spAmount !== null && ($sp = EstimateBcMath::parse($row->spAmount)) !== null) {
                    $components['profit'] = EstimateBcMath::add($components['profit'] ?? '0.00', EstimateBcMath::roundMoney($sp), 2);
                }
            }
        }

        // Priority total lookup (04 §5.3 п. 1): grand_total -> subtotal_with_compensation -> subtotal_no_vat -> legacy standalone total.
        $resolvedTotalNode = $grandTotalLine ?? $subtotalWithCompLine ?? $subtotalNoVatLine ?? $legacyTotalLine;
        $resolvedGrandTotal = $resolvedTotalNode !== null ? EstimateBcMath::parse($resolvedTotalNode->value) : EstimateBcMath::parse($estimate->totalAmount);
        if ($resolvedGrandTotal !== null) {
            $resolvedGrandTotal = EstimateBcMath::roundMoney($resolvedGrandTotal);
        }

        $scaleThousandDetected = false;
        $computedGrandTotal = $hasItemsWithPrice ? $itemSum : null;
        $grandTotalDelta = null;

        // Compare item sum against pre-tax subtotal (or resolved total / header totalAmount when no VAT/compensation lines exist).
        $preTaxTargetNode = $subtotalNoVatLine
            ?? (($vatLines === [] && $compensationLine === null) ? ($grandTotalLine ?? $legacyTotalLine) : null);

        $preTaxValueRaw = $preTaxTargetNode?->value;
        $preTaxLabel = $preTaxTargetNode !== null ? $preTaxTargetNode->label : 'Итого по смете (header total_amount)';
        if ($preTaxValueRaw === null
            && $preTaxTargetNode === null
            && $vatLines === []
            && $compensationLine === null
            && $grandTotalLine === null
            && $legacyTotalLine === null
            && $estimate->passport->estimateType !== EstimateType::SummaryCertificate
            && $estimate->totalAmount !== null
        ) {
            $preTaxValueRaw = $estimate->totalAmount;
        }

        if ($hasItemsWithPrice && $preTaxValueRaw !== null) {
            $declaredPreTax = EstimateBcMath::parse($preTaxValueRaw);
            if ($declaredPreTax !== null) {
                $declaredPreTax = EstimateBcMath::roundMoney($declaredPreTax);
                $tol = $this->totalTolerance($declaredPreTax, count($rows), $cfg);

                if (! EstimateBcMath::withinTolerance($itemSum, $declaredPreTax, $tol, EstimateBcMath::MONEY_PRECISION)) {
                    // Check ×1000 scale ONLY when passport does not forbid it (unitScaleRub === 1000).
                    $scaledDiv = EstimateBcMath::roundMoney(EstimateBcMath::div($itemSum, '1000'));
                    $scaledMul = EstimateBcMath::roundMoney(EstimateBcMath::mul($itemSum, '1000'));
                    $tolThousand = EstimateBcMath::max('0.05', EstimateBcMath::mul(EstimateBcMath::abs($declaredPreTax), $cfg['section_tolerance_pct']));

                    if ($estimate->passport->unitScaleRub === 1000
                        && (EstimateBcMath::withinTolerance($scaledDiv, $declaredPreTax, $tolThousand, EstimateBcMath::MONEY_PRECISION)
                            || EstimateBcMath::withinTolerance($scaledMul, $declaredPreTax, $tolThousand, EstimateBcMath::MONEY_PRECISION))
                    ) {
                        $scaleThousandDetected = true;
                        $this->recordDiagnostic(
                            diagnostics: $diagnostics,
                            notes: $notes,
                            diagnostic: new VerificationDiagnostic(
                                code: 'scale_thousand_detected',
                                level: 3,
                                severity: 'info',
                                message: "Обнаружен масштаб тыс. руб. (×1000): сумма позиций {$itemSum} соответствует итогу {$declaredPreTax} тыс. руб.",
                                expected: $scaledDiv,
                                actual: $declaredPreTax,
                                nonReaskable: true,
                            ),
                        );
                    } else {
                        $delta = EstimateBcMath::sub($declaredPreTax, $itemSum, EstimateBcMath::MONEY_PRECISION);
                        $grandTotalDelta = $delta;
                        $msg = "итог: сумма позиций {$itemSum} ≠ «{$preTaxLabel}» {$declaredPreTax} (best-effort сверка)";
                        $this->recordDiagnostic(
                            diagnostics: $diagnostics,
                            notes: $notes,
                            diagnostic: new VerificationDiagnostic(
                                code: 'grand_total_mismatch',
                                level: 3,
                                severity: 'error',
                                message: $msg,
                                expected: $itemSum,
                                actual: $declaredPreTax,
                                delta: $delta,
                            ),
                        );
                    }
                }
            }
        }

        if (! $hasItemsWithPrice && $hasItemsWithBasePriceOnly && ! $hasItemsWithoutAmount && $calcMethod === CalcMethod::BaseIndex
            && $estimate->passport->estimateType !== EstimateType::SummaryCertificate) {
            // БИМ с индексацией в концовке: позиции законно содержат только базисные суммы,
            // а итог заявлен в текущих ценах. Без индекса уровни цен несравнимы, и нулевая «текущая» сумма
            // позиций ложно блокировала бы публикацию. Полноту тогда подтверждает только манифест позиций;
            // без точного манифеста смета уходит на проверку (CanonicalEstimateDocument::withCheckedCoverage).
            $this->recordDiagnostic($diagnostics, $notes, new VerificationDiagnostic(
                code: 'cost_coverage_unverified',
                level: 3,
                severity: 'info',
                message: 'Позиции содержат только базисные суммы: покрытие стоимости не проверяется деньгами.',
                nonReaskable: true,
            ));
        } elseif (! $scaleThousandDetected && $estimate->passport->estimateType !== EstimateType::SummaryCertificate
            && ($hasItemsWithPrice || $estimate->passport->estimateType?->hasCostTotals() === true)) {
            $target = $this->costCoverageTarget(
                EstimateBcMath::parse($preTaxValueRaw),
                EstimateBcMath::parse($estimate->totalAmount) ?? $resolvedGrandTotal,
                $vatLines,
                $declaredCompRaw,
            );
            if (bccomp($target, '0', 2) > 0 && bccomp($itemSum, EstimateBcMath::mul($target, self::MIN_COST_COVERAGE), 4) < 0) {
                $this->recordDiagnostic($diagnostics, $notes, new VerificationDiagnostic(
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

        if ($resolvedTotalNode !== null
            && $resolvedGrandTotal !== null
            && ! $scaleThousandDetected
            && $estimate->passport->estimateType !== EstimateType::SummaryCertificate
            && $estimate->totalAmount !== null
        ) {
            $headerTotal = EstimateBcMath::parse($estimate->totalAmount);
            if ($headerTotal !== null) {
                $headerTotal = EstimateBcMath::roundMoney($headerTotal);
                $headerTol = $this->totalTolerance($resolvedGrandTotal, count($rows), $cfg);
                if (! EstimateBcMath::withinTolerance($headerTotal, $resolvedGrandTotal, $headerTol, EstimateBcMath::MONEY_PRECISION)) {
                    $delta = EstimateBcMath::sub($headerTotal, $resolvedGrandTotal, EstimateBcMath::MONEY_PRECISION);
                    $grandTotalDelta ??= $delta;
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'grand_total_mismatch',
                            level: 3,
                            severity: 'error',
                            message: "итог в заголовке (total_amount={$headerTotal}) ≠ итоговой строке сметы ({$resolvedGrandTotal}).",
                            expected: $resolvedGrandTotal,
                            actual: $headerTotal,
                            delta: $delta,
                        ),
                    );
                }
            }
        }

        // Class 5: Returnable sums — verify they were NOT deducted from GrandTotal, and verify "К оплате = Всего - Возврат" if present.
        if ($returnableLine !== null && $returnableLine->value !== null && $resolvedGrandTotal !== null) {
            $retVal = EstimateBcMath::parse($returnableLine->value);
            if ($retVal !== null && bccomp($retVal, '0', 2) > 0) {
                if ($subtotalNoVatLine !== null && $grandTotalLine !== null && $vatLines === [] && $compensationLine === null) {
                    $subVal = EstimateBcMath::parse($subtotalNoVatLine->value);
                    if ($subVal !== null) {
                        $this->checkReturnableDeductedFromTotal(
                            EstimateBcMath::roundMoney($subVal),
                            $resolvedGrandTotal,
                            $retVal,
                            EstimateBcMath::max($cfg['line_rounding_tolerance_rub'], '0.02'),
                            $diagnostics,
                            $notes,
                        );
                    }
                }
                if ($toPayLine !== null && $toPayLine->value !== null) {
                    $toPayVal = EstimateBcMath::parse($toPayLine->value);
                    if ($toPayVal !== null) {
                        $expectedToPay = EstimateBcMath::roundMoney(EstimateBcMath::sub($resolvedGrandTotal, $retVal));
                        if (! EstimateBcMath::withinTolerance($expectedToPay, $toPayVal, '0.02', 2)) {
                            $this->recordDiagnostic(
                                diagnostics: $diagnostics,
                                notes: $notes,
                                diagnostic: new VerificationDiagnostic(
                                    code: 'returnable_to_pay_mismatch',
                                    level: 3,
                                    severity: 'error',
                                    message: "Давальческие/возвратные суммы: К оплате ({$toPayVal}) ≠ Всего ({$resolvedGrandTotal}) − Возврат ({$retVal}) = {$expectedToPay}.",
                                    expected: $expectedToPay,
                                    actual: $toPayVal,
                                    delta: EstimateBcMath::sub($toPayVal, $expectedToPay, 2),
                                ),
                            );
                        }
                    }
                }
            }
        }

        // Fill missing footer component aggregates from rows if present (enables USN compensation check from row data too).
        $components = $this->backfillComponentsFromRows($components, $rows);

        // Footer-level NR/SP math check when footer explicitly carries rate and FOT is known.
        $footerFot = EstimateBcMath::add($components['labor'] ?? '0.00', $components['machinist_salary'] ?? '0.00', 2);
        if (bccomp($footerFot, '0', 2) > 0) {
            if ($overheadNode !== null && $overheadNode->rate !== null && $overheadNode->value !== null) {
                $ovVal = EstimateBcMath::parse($overheadNode->value);
                if ($ovVal !== null) {
                    $this->verifySingleNrSpLine(
                        kind: 'nr',
                        rowIndex: 0,
                        base: $footerFot,
                        rateBase: $overheadNode->rate,
                        coeff: null,
                        rateApplied: $overheadNode->rate,
                        declaredAmount: EstimateBcMath::roundMoney($ovVal),
                        cfg: $cfg,
                        diagnostics: $diagnostics,
                        anomalousRowIndexes: $anomalousRowIndexes,
                        notes: $notes,
                        nrSpHits: $nrSpHits,
                    );
                }
            }
            if ($profitNode !== null && $profitNode->rate !== null && $profitNode->value !== null) {
                $prVal = EstimateBcMath::parse($profitNode->value);
                if ($prVal !== null) {
                    $this->verifySingleNrSpLine(
                        kind: 'sp',
                        rowIndex: 0,
                        base: $footerFot,
                        rateBase: $profitNode->rate,
                        coeff: null,
                        rateApplied: $profitNode->rate,
                        declaredAmount: EstimateBcMath::roundMoney($prVal),
                        cfg: $cfg,
                        diagnostics: $diagnostics,
                        anomalousRowIndexes: $anomalousRowIndexes,
                        notes: $notes,
                        nrSpHits: $nrSpHits,
                    );
                }
            }
        }

        // Tax regime classification and verification across ALL 5 regimes of 425-FZ 2026!
        $detectedRegime = $this->resolveTaxRegime($estimate->passport, $vatLines, $compensationLine);

        if ($detectedRegime !== null && ($vatLines !== [] || $compensationLine !== null || $grandTotalLine !== null)) {
            $taxSummary = $this->verifyTaxRegimeFooter(
                regime: $detectedRegime,
                passport: $estimate->passport,
                calcMethod: $calcMethod,
                subtotalNoVatLine: $subtotalNoVatLine,
                compensationLine: $compensationLine,
                subtotalWithCompLine: $subtotalWithCompLine,
                vatLines: $vatLines,
                grandTotalLine: $grandTotalLine,
                returnableLine: $returnableLine,
                components: $components,
                fallbackSubtotal: $hasItemsWithPrice ? $itemSum : null,
                cfg: $cfg,
                diagnostics: $diagnostics,
                notes: $notes,
            );
            if ($taxSummary['computed_grand_total'] !== null) {
                $computedGrandTotal = $taxSummary['computed_grand_total'];
            }
            if ($taxSummary['delta'] !== null) {
                $grandTotalDelta = $taxSummary['delta'];
            }
        }

        return [
            'scale_thousand_detected' => $scaleThousandDetected,
            'tax_regime' => $detectedRegime,
            'resolved_grand_total' => $resolvedGrandTotal,
            'computed_grand_total' => $computedGrandTotal,
            'grand_total_delta' => $grandTotalDelta,
        ];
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
    private function costCoverageTarget(?string $subtotal, ?string $gross, array $vatLines, ?string $compensation): string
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

    /**
     * Полная проверка концовки по всем 5 налоговым режимам 425-ФЗ (2026) (`04 §5.3`).
     *
     * @param  list<array{node: VerifiableTotal, category: string}>  $vatLines
     * @param  FooterComponents  $components
     * @param  numeric-string|null  $fallbackSubtotal
     * @param  VerifierConfig  $cfg
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<string>  $notes
     * @return array{computed_grand_total: ?numeric-string, delta: ?numeric-string}
     */
    private function verifyTaxRegimeFooter(
        TaxRegime $regime,
        VerifiablePassport $passport,
        ?CalcMethod $calcMethod,
        ?VerifiableTotal $subtotalNoVatLine,
        ?VerifiableTotal $compensationLine,
        ?VerifiableTotal $subtotalWithCompLine,
        array $vatLines,
        ?VerifiableTotal $grandTotalLine,
        ?VerifiableTotal $returnableLine,
        array $components,
        ?string $fallbackSubtotal,
        array $cfg,
        array &$diagnostics,
        array &$notes,
    ): array {
        $subtotal = $subtotalNoVatLine !== null ? EstimateBcMath::parse($subtotalNoVatLine->value) : $fallbackSubtotal;
        if ($subtotal === null) {
            return ['computed_grand_total' => null, 'delta' => null];
        }
        $subtotal = EstimateBcMath::roundMoney($subtotal);
        $declaredGrand = $grandTotalLine !== null ? EstimateBcMath::parse($grandTotalLine->value) : null;
        if ($declaredGrand !== null) {
            $declaredGrand = EstimateBcMath::roundMoney($declaredGrand);
        }
        $returnableVal = $returnableLine !== null ? EstimateBcMath::parse($returnableLine->value) : null;

        $tol = EstimateBcMath::max($cfg['line_rounding_tolerance_rub'], '0.02');
        $delta = null;

        // Dispatch by tax regime BEFORE mixed-rate handling: mixed rates only apply when regime permits AND distinct rates exist.
        $allowMixedRates = count($vatLines) > 1
            && ! in_array($regime, [
                TaxRegime::UsnVat5,
                TaxRegime::UsnVat7,
                TaxRegime::UsnNoVatCompensation,
                TaxRegime::VatExemptNoCompensation,
            ], true)
            && count(array_unique(array_filter(array_map(
                fn (array $entry): ?string => $this->extractVatRateFraction($entry['node'], $entry['category']),
                $vatLines,
            )))) > 1;

        // Mixed VAT rates (e.g., 22% SMR + 10% medical equipment) allowed under §5.3 Regime 3!
        if ($allowMixedRates) {
            $vatSum = '0.00';
            foreach ($vatLines as $entry) {
                $vNode = $entry['node'];
                $vVal = EstimateBcMath::parse($vNode->value);
                $vRate = $this->extractVatRateFraction($vNode, $entry['category']);
                if ($vVal === null) {
                    continue;
                }
                $vatSum = EstimateBcMath::add($vatSum, EstimateBcMath::roundMoney($vVal), 2);
                if ($vNode->taxableBase !== null && $vRate !== null) {
                    $base = EstimateBcMath::parse($vNode->taxableBase);
                    if ($base !== null) {
                        $expectedVat = EstimateBcMath::roundMoney(EstimateBcMath::mul($base, $vRate));
                        if (! EstimateBcMath::withinTolerance($expectedVat, $vVal, $tol, 2)) {
                            $this->recordDiagnostic(
                                diagnostics: $diagnostics,
                                notes: $notes,
                                diagnostic: new VerificationDiagnostic(
                                    code: 'vat_arithmetic_mismatch',
                                    level: 3,
                                    severity: 'error',
                                    message: "Смешанный НДС «{$vNode->label}»: ожидалось {$expectedVat} ≠ {$vVal}.",
                                    expected: $expectedVat,
                                    actual: $vVal,
                                    delta: EstimateBcMath::sub($vVal, $expectedVat, 2),
                                ),
                            );
                        }
                    }
                }
            }
            $expectedTotal = EstimateBcMath::roundMoney(EstimateBcMath::add($subtotal, $vatSum));
            if ($declaredGrand !== null && ! EstimateBcMath::withinTolerance($expectedTotal, $declaredGrand, $tol, 2)) {
                $delta = EstimateBcMath::sub($declaredGrand, $expectedTotal, 2);
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'vat_arithmetic_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "Всего с НДС (смешанные ставки): {$subtotal} + {$vatSum} = {$expectedTotal} ≠ {$declaredGrand}.",
                        expected: $expectedTotal,
                        actual: $declaredGrand,
                        delta: $delta,
                    ),
                );
            }

            return ['computed_grand_total' => $expectedTotal, 'delta' => $delta];
        }

        // Regime 1: OSNO / USN standard 22% VAT (with 20% inertia hallucination guard + SSRSS ст. 149 НК deduction).
        if ($regime === TaxRegime::OsnoVat22) {
            $exemptDeduction = $components['st149_exempt_deduction'] ?? '0.00';
            $taxableSubtotal = EstimateBcMath::max('0.00', EstimateBcMath::sub($subtotal, $exemptDeduction, 2), 2);
            $expectedVat22 = EstimateBcMath::roundMoney(EstimateBcMath::mul($taxableSubtotal, '0.22'));
            $expectedVat20 = EstimateBcMath::roundMoney(EstimateBcMath::mul($taxableSubtotal, '0.20'));
            $expectedTotal = EstimateBcMath::roundMoney(EstimateBcMath::add($subtotal, $expectedVat22));

            $vatAnalysis = $this->reconcileOsnoVatLines($vatLines, '0.22', $tol, $diagnostics, $notes);
            $declaredVat = $vatAnalysis['declared_vat'];

            $isInertia20 = $declaredVat !== null
                && EstimateBcMath::withinTolerance($expectedVat20, $declaredVat, $tol, 2);

            if ($declaredVat !== null && ! EstimateBcMath::withinTolerance($expectedVat22, $declaredVat, $tol, 2)) {
                if ($isInertia20) {
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'vat_rate_inertia_20_vs_22',
                            level: 3,
                            severity: 'warning',
                            message: "Инерция ставки НДС 20% вместо 22%: при базе {$subtotal} получено {$declaredVat} (20%), ожидалось {$expectedVat22} (22%).",
                            expected: $expectedVat22,
                            actual: $declaredVat,
                            delta: EstimateBcMath::sub($declaredVat, $expectedVat22, 2),
                            nonReaskable: true,
                        ),
                    );
                } else {
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'vat_arithmetic_mismatch',
                            level: 3,
                            severity: 'error',
                            message: "НДС 22%: от базы {$subtotal} ожидалось {$expectedVat22} ≠ {$declaredVat}.",
                            expected: $expectedVat22,
                            actual: $declaredVat,
                            delta: EstimateBcMath::sub($declaredVat, $expectedVat22, 2),
                        ),
                    );
                }
            }

            if ($declaredGrand !== null && ! EstimateBcMath::withinTolerance($expectedTotal, $declaredGrand, $tol, 2)) {
                $this->checkReturnableDeductedFromTotal($expectedTotal, $declaredGrand, $returnableVal, $tol, $diagnostics, $notes);
                $totalWith20 = EstimateBcMath::roundMoney(EstimateBcMath::add($subtotal, $expectedVat20));
                $matchesInertia20Grand = $isInertia20 && EstimateBcMath::withinTolerance($totalWith20, $declaredGrand, $tol, 2);
                if (! $matchesInertia20Grand) {
                    $delta = EstimateBcMath::sub($declaredGrand, $expectedTotal, 2);
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'vat_arithmetic_mismatch',
                            level: 3,
                            severity: 'error',
                            message: "Всего с НДС 22%: ожидалось {$expectedTotal} ≠ {$declaredGrand}.",
                            expected: $expectedTotal,
                            actual: $declaredGrand,
                            delta: $delta,
                        ),
                    );
                }
            }

            return ['computed_grand_total' => $expectedTotal, 'delta' => $delta];
        }

        // Regime 2: Transitional / legacy 20% VAT (and strict direct S * 1.22 check on 2026 recalculation).
        if ($regime === TaxRegime::TransitionalVat20) {
            $unsupportedRates = [];
            $supportedRate = null;
            foreach ($vatLines as $entry) {
                $printedRate = $this->extractVatRateFraction($entry['node'], $entry['category']);
                if ($printedRate !== null) {
                    if (bccomp($printedRate, '0.20', 4) !== 0 && bccomp($printedRate, '0.22', 4) !== 0) {
                        $unsupportedRates[] = $printedRate;
                        $pctLabel = rtrim(rtrim(EstimateBcMath::mul($printedRate, '100', 2), '0'), '.');
                        $this->recordDiagnostic(
                            diagnostics: $diagnostics,
                            notes: $notes,
                            diagnostic: new VerificationDiagnostic(
                                code: 'vat_arithmetic_mismatch',
                                level: 3,
                                severity: 'error',
                                message: "Переходный режим 20%→22%: недопустимая ставка НДС {$pctLabel}% в строке «{$entry['node']->label}» (допустимы 20% или 22%).",
                                expected: '20%',
                                actual: "{$pctLabel}%",
                            ),
                        );
                    } else {
                        $supportedRate ??= $printedRate;
                    }
                }
            }
            if ($vatLines === [] && $passport->vatRate !== null) {
                $passportFrac = $this->normalizeRateToFraction($passport->vatRate);
                if ($passportFrac !== null && bccomp($passportFrac, '0.20', 4) !== 0 && bccomp($passportFrac, '0.22', 4) !== 0) {
                    $pctLabel = rtrim(rtrim(EstimateBcMath::mul($passportFrac, '100', 2), '0'), '.');
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'vat_arithmetic_mismatch',
                            level: 3,
                            severity: 'error',
                            message: "Переходный режим 20%→22%: недопустимая ставка НДС {$pctLabel}% в паспорте (допустимы 20% или 22%).",
                            expected: '20%',
                            actual: "{$pctLabel}%",
                        ),
                    );
                } elseif ($passportFrac !== null) {
                    $supportedRate = $passportFrac;
                }
            }

            $rateFrac = $supportedRate ?? '0.20';

            $expectedVat = EstimateBcMath::roundMoney(EstimateBcMath::mul($subtotal, $rateFrac));
            $expectedTotal = EstimateBcMath::roundMoney(EstimateBcMath::add($subtotal, $expectedVat));

            $vatAnalysis = $this->reconcileOsnoVatLines($vatLines, $rateFrac, $tol, $diagnostics, $notes);
            $declaredVat = $vatAnalysis['declared_vat'];
            if ($declaredVat !== null && $unsupportedRates === [] && ! EstimateBcMath::withinTolerance($expectedVat, $declaredVat, $tol, 2)) {
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'vat_arithmetic_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "Переходный НДС: от базы {$subtotal} ожидалось {$expectedVat} ≠ {$declaredVat}.",
                        expected: $expectedVat,
                        actual: $declaredVat,
                        delta: EstimateBcMath::sub($declaredVat, $expectedVat, 2),
                    ),
                );
            }

            if ($declaredGrand !== null && ! EstimateBcMath::withinTolerance($expectedTotal, $declaredGrand, $tol, 2)) {
                // Detect wrong 2025->2026 indirect multiplier T_2025 * 1.01667 when rate is 22%!
                $wrongIndirect = EstimateBcMath::roundMoney(
                    EstimateBcMath::mul(EstimateBcMath::roundMoney(EstimateBcMath::mul($subtotal, '1.20')), '1.01667'),
                );
                $code = (bccomp($rateFrac, '0.22', 4) === 0 && EstimateBcMath::withinTolerance($wrongIndirect, $declaredGrand, $tol, 2))
                    ? 'vat_transitional_recalc_error'
                    : 'vat_arithmetic_mismatch';
                $delta = EstimateBcMath::sub($declaredGrand, $expectedTotal, 2);
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: $code,
                        level: 3,
                        severity: 'error',
                        message: $code === 'vat_transitional_recalc_error'
                            ? "Пересчёт 20%→22% выполнен через T_2025×1.01667 ({$declaredGrand}) вместо прямого S×1.22 ({$expectedTotal})."
                            : "Итого с переходным НДС: ожидалось {$expectedTotal} ≠ {$declaredGrand}.",
                        expected: $expectedTotal,
                        actual: $declaredGrand,
                        delta: $delta,
                    ),
                );
            }

            return ['computed_grand_total' => $expectedTotal, 'delta' => $delta];
        }

        // Regime 3: Reduced 10% VAT.
        if ($regime === TaxRegime::ReducedVat10) {
            $vatNode = $vatLines[0]['node'] ?? null;
            $base10 = ($vatNode !== null && $vatNode->taxableBase !== null)
                ? (EstimateBcMath::parse($vatNode->taxableBase) ?? $subtotal)
                : $subtotal;
            $expectedVat = EstimateBcMath::roundMoney(EstimateBcMath::mul($base10, '0.10'));
            $expectedTotal = EstimateBcMath::roundMoney(EstimateBcMath::add($subtotal, $expectedVat));

            $declaredVat = $vatNode !== null ? EstimateBcMath::parse($vatNode->value) : null;
            if ($declaredVat !== null && ! EstimateBcMath::withinTolerance($expectedVat, $declaredVat, $tol, 2)) {
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'vat_arithmetic_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "Льготный НДС 10%: от базы {$base10} ожидалось {$expectedVat} ≠ {$declaredVat}.",
                        expected: $expectedVat,
                        actual: $declaredVat,
                        delta: EstimateBcMath::sub($declaredVat, $expectedVat, 2),
                    ),
                );
            }

            if ($declaredGrand !== null && ! EstimateBcMath::withinTolerance($expectedTotal, $declaredGrand, $tol, 2)) {
                $delta = EstimateBcMath::sub($declaredGrand, $expectedTotal, 2);
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'vat_arithmetic_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "Всего со льготным НДС 10%: ожидалось {$expectedTotal} ≠ {$declaredGrand}.",
                        expected: $expectedTotal,
                        actual: $declaredGrand,
                        delta: $delta,
                    ),
                );
            }

            return ['computed_grand_total' => $expectedTotal, 'delta' => $delta];
        }

        // Regime 4b: Exempt / No VAT and no compensation (`vat_exempt_no_compensation` / `vat_0`).
        if ($regime === TaxRegime::VatExemptNoCompensation) {
            foreach ($vatLines as $entry) {
                $vVal = EstimateBcMath::parse($entry['node']->value);
                if ($vVal !== null && ! EstimateBcMath::withinTolerance('0.00', $vVal, $tol, 2)) {
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'vat_arithmetic_mismatch',
                            level: 3,
                            severity: 'error',
                            message: "Смета без НДС: строка «{$entry['node']->label}» должна быть 0.00 ≠ {$vVal}.",
                            expected: '0.00',
                            actual: $vVal,
                            delta: $vVal,
                        ),
                    );
                }
            }
            if ($declaredGrand !== null && ! EstimateBcMath::withinTolerance($subtotal, $declaredGrand, $tol, 2)) {
                $this->checkReturnableDeductedFromTotal($subtotal, $declaredGrand, $returnableVal, $tol, $diagnostics, $notes);
                $delta = EstimateBcMath::sub($declaredGrand, $subtotal, 2);
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'vat_arithmetic_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "Смета без НДС: итог {$declaredGrand} ≠ базе {$subtotal}.",
                        expected: $subtotal,
                        actual: $declaredGrand,
                        delta: $delta,
                    ),
                );
            }

            return ['computed_grand_total' => $subtotal, 'delta' => $delta];
        }

        // Regime 4 (USN exempt + input VAT compensation) AND Regime 5 (USN 5% / 7% with cascade!).
        $declaredComp = $compensationLine !== null
            ? EstimateBcMath::parse($compensationLine->value)
            : EstimateBcMath::parse($passport->inputVatCompensationAmount);
        $effectiveComp = $declaredComp !== null ? EstimateBcMath::roundMoney($declaredComp) : '0.00';
        $cascadeComp = $effectiveComp;

        // Verify compensation formula whenever components (MAT / EM / OB / NR / SP) are provided (including zero declared compensation!).
        $hasCompComponents = $components['materials'] !== null
            || $components['machines'] !== null
            || $components['equipment'] !== null
            || $components['overhead'] !== null
            || $components['profit'] !== null;

        if ($hasCompComponents && $declaredComp !== null) {
            $bComp = $this->computeUsnCompensationBase(
                materials: $components['materials'] ?? '0.00',
                machines: $components['machines'] ?? '0.00',
                machinistSalary: $components['machinist_salary'] ?? '0.00',
                equipment: $components['equipment'] ?? '0.00',
                overhead: $components['overhead'] ?? '0.00',
                profit: $components['profit'] ?? '0.00',
                calcMethod: $calcMethod ?? CalcMethod::BaseIndex,
                nrShareOverride: $cfg['usn_compensation_nr_share'],
                spShareOverride: $cfg['usn_compensation_sp_share'],
            );

            $inRatePrimary = $cfg['usn_input_vat_rate'];
            $expectedComp22 = EstimateBcMath::roundMoney(EstimateBcMath::mul($bComp, $inRatePrimary));
            $expectedComp20 = EstimateBcMath::roundMoney(EstimateBcMath::mul($bComp, '0.20'));

            $compMatches = EstimateBcMath::withinTolerance($expectedComp22, $effectiveComp, $tol, 2)
                || EstimateBcMath::withinTolerance($expectedComp20, $effectiveComp, $tol, 2);

            if (! $compMatches) {
                $cascadeComp = $expectedComp22;
                $fot = EstimateBcMath::add($components['labor'] ?? '0.00', $components['machinist_salary'] ?? '0.00', 2);
                $bCompWithFot = EstimateBcMath::add($bComp, $fot, 2);
                $wrongWithFot22 = EstimateBcMath::roundMoney(EstimateBcMath::mul($bCompWithFot, $inRatePrimary));
                $fotIncluded = bccomp($fot, '0', 2) > 0
                    && EstimateBcMath::withinTolerance($wrongWithFot22, $effectiveComp, $tol, 2);

                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'usn_compensation_mismatch',
                        level: 3,
                        severity: 'error',
                        message: $fotIncluded
                            ? "Компенсация входного НДС при УСН ошибочно включает ФОТ ({$fot}): получено {$effectiveComp}, ожидалось {$expectedComp22} (база {$bComp})."
                            : "Компенсация входного НДС при УСН: от базы {$bComp} ожидалось {$expectedComp22} (22%) ≠ {$effectiveComp}.",
                        expected: $expectedComp22,
                        actual: $effectiveComp,
                        delta: EstimateBcMath::sub($effectiveComp, $expectedComp22, 2),
                        context: ['compensation_base' => $bComp],
                    ),
                );
            }
        }

        if ($regime === TaxRegime::UsnNoVatCompensation) {
            foreach ($vatLines as $entry) {
                $vVal = EstimateBcMath::parse($entry['node']->value);
                if ($vVal !== null && ! EstimateBcMath::withinTolerance('0.00', $vVal, $tol, 2)) {
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'vat_arithmetic_mismatch',
                            level: 3,
                            severity: 'error',
                            message: "УСН без выходного НДС: строка «{$entry['node']->label}» должна быть 0.00 ≠ {$vVal}.",
                            expected: '0.00',
                            actual: $vVal,
                            delta: $vVal,
                        ),
                    );
                }
            }
            $expectedTotal = EstimateBcMath::roundMoney(EstimateBcMath::add($subtotal, $cascadeComp));
            if ($declaredGrand !== null && ! EstimateBcMath::withinTolerance($expectedTotal, $declaredGrand, $tol, 2)) {
                $this->checkReturnableDeductedFromTotal($expectedTotal, $declaredGrand, $returnableVal, $tol, $diagnostics, $notes);
                $delta = EstimateBcMath::sub($declaredGrand, $expectedTotal, 2);
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'usn_compensation_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "УСН без выходного НДС: S ({$subtotal}) + K_НДС ({$cascadeComp}) = {$expectedTotal} ≠ {$declaredGrand}.",
                        expected: $expectedTotal,
                        actual: $declaredGrand,
                        delta: $delta,
                    ),
                );
            }

            return ['computed_grand_total' => $expectedTotal, 'delta' => $delta];
        }

        // Regime 5: USN 5% / 7% with CASCADE (`B = S + K_НДС`, `V_УСН = bcround(B * r, 2)`, `T = B + V_УСН`).
        $cascade = $this->computeUsnTaxCascade($subtotal, $cascadeComp, $regime);
        $rateFrac = $regime === TaxRegime::UsnVat5 ? '0.05' : '0.07';
        $ratePct = $regime === TaxRegime::UsnVat5 ? '5%' : '7%';

        // Check intermediate "Итого с учётом компенсации" (B) if present.
        if ($subtotalWithCompLine !== null && $subtotalWithCompLine->value !== null) {
            $declaredB = EstimateBcMath::parse($subtotalWithCompLine->value);
            if ($declaredB !== null && ! EstimateBcMath::withinTolerance($cascade['base_with_compensation'], $declaredB, $tol, 2)) {
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'usn_cascade_vat_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "УСН {$ratePct}: база с компенсацией B = S + K_НДС = {$cascade['base_with_compensation']} ≠ {$declaredB}.",
                        expected: $cascade['base_with_compensation'],
                        actual: $declaredB,
                        delta: EstimateBcMath::sub($declaredB, $cascade['base_with_compensation'], 2),
                    ),
                );
            }
        }

        // Check cascade output VAT (V_УСН = bcround(B * r, 2)), summing multiple VAT lines if present.
        $declaredVat = null;
        if ($vatLines !== []) {
            $vatAccum = '0.00';
            $hasAnyVat = false;
            foreach ($vatLines as $entry) {
                $v = EstimateBcMath::parse($entry['node']->value);
                if ($v !== null) {
                    $vatAccum = EstimateBcMath::add($vatAccum, EstimateBcMath::roundMoney($v), 2);
                    $hasAnyVat = true;
                }
            }
            if ($hasAnyVat) {
                $declaredVat = $vatAccum;
            }
        }
        if ($declaredVat !== null && ! EstimateBcMath::withinTolerance($cascade['output_vat'], $declaredVat, $tol, 2)) {
            $nonCascadeVat = EstimateBcMath::roundMoney(EstimateBcMath::mul($subtotal, $rateFrac));
            $forgotCascade = bccomp($cascadeComp, '0', 2) > 0
                && EstimateBcMath::withinTolerance($nonCascadeVat, $declaredVat, $tol, 2);

            $this->recordDiagnostic(
                diagnostics: $diagnostics,
                notes: $notes,
                diagnostic: new VerificationDiagnostic(
                    code: 'usn_cascade_vat_mismatch',
                    level: 3,
                    severity: 'error',
                    message: $forgotCascade
                        ? "УСН {$ratePct}: выходной НДС начислен только на S ({$declaredVat}) без каскада поверх компенсации K_НДС ({$cascadeComp}); ожидалось {$cascade['output_vat']}."
                        : "Каскадный НДС УСН {$ratePct}: от базы B={$cascade['base_with_compensation']} ожидалось {$cascade['output_vat']} ≠ {$declaredVat}.",
                    expected: $cascade['output_vat'],
                    actual: $declaredVat,
                    delta: EstimateBcMath::sub($declaredVat, $cascade['output_vat'], 2),
                ),
            );
        }

        // Check grand total T = B + V_УСН.
        if ($declaredGrand !== null && ! EstimateBcMath::withinTolerance($cascade['grand_total'], $declaredGrand, $tol, 2)) {
            $this->checkReturnableDeductedFromTotal($cascade['grand_total'], $declaredGrand, $returnableVal, $tol, $diagnostics, $notes);
            $delta = EstimateBcMath::sub($declaredGrand, $cascade['grand_total'], 2);
            $this->recordDiagnostic(
                diagnostics: $diagnostics,
                notes: $notes,
                diagnostic: new VerificationDiagnostic(
                    code: 'usn_cascade_vat_mismatch',
                    level: 3,
                    severity: 'error',
                    message: "Всего с НДС (УСН {$ratePct} каскад): B ({$cascade['base_with_compensation']}) + V ({$cascade['output_vat']}) = {$cascade['grand_total']} ≠ {$declaredGrand}.",
                    expected: $cascade['grand_total'],
                    actual: $declaredGrand,
                    delta: $delta,
                ),
            );
        }

        return ['computed_grand_total' => $cascade['grand_total'], 'delta' => $delta];
    }

    /**
     * Уровень 4 (КС-2 ↔ ЛСР): накопленный объём по актам КС-2 `∑ Q_KS2 <= Q_LSR` по `(estimate_position_no, code)`.
     *
     * @param  list<VerifiableRow>  $rows
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  list<string>  $notes
     */
    private function verifyKs2Level4(
        VerifiableEstimate $estimate,
        array $rows,
        VerificationContext $ctx,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$notes,
    ): void {
        if ($ctx->pairedLsr === null) {
            return;
        }

        /** @var array<string, array{qty: numeric-string, base_unit: string}> $lsrVolumes */
        $lsrVolumes = [];
        foreach ($ctx->pairedLsr->rows as $lsrRow) {
            if ($lsrRow->rowType !== RowType::Item || $lsrRow->quantity === null) {
                continue;
            }
            $qty = EstimateBcMath::parse($lsrRow->quantity);
            if ($qty === null) {
                continue;
            }
            $key = $this->ks2PositionKey($lsrRow->sourcePositionNumber, $lsrRow->code);
            if ($key === null) {
                continue;
            }
            $norm = UnitNormalizer::normalize($lsrRow->unit);
            $baseUnit = UnitNormalizer::canonicalBase($norm['unit_base']);
            $scaled = EstimateBcMath::roundQuantity(EstimateBcMath::mul($qty, $norm['unit_multiplier']));
            if (! isset($lsrVolumes[$key])) {
                $lsrVolumes[$key] = ['qty' => $scaled, 'base_unit' => $baseUnit];
            } else {
                $lsrVolumes[$key]['qty'] = EstimateBcMath::add($lsrVolumes[$key]['qty'], $scaled, EstimateBcMath::QUANTITY_PRECISION);
            }
        }

        // Accumulate cumulative KS-2 volumes from paired prior acts + current act, tracking canonical base unit.
        /** @var array<string, numeric-string> $cumulativeKs2 */
        $cumulativeKs2 = [];
        /** @var array<string, string> $ks2BaseUnits */
        $ks2BaseUnits = [];
        /** @var array<string, bool> $unitMismatchKeys */
        $unitMismatchKeys = [];
        /** @var array<string, int> $rowIndexByKey */
        $rowIndexByKey = [];

        foreach ($ctx->pairedKs2Acts as $priorAct) {
            foreach ($priorAct->rows as $actRow) {
                if ($actRow->rowType !== RowType::Item || $actRow->quantity === null) {
                    continue;
                }
                $qty = EstimateBcMath::parse($actRow->quantity);
                $key = $this->ks2PositionKey($actRow->estimatePositionNo ?? $actRow->sourcePositionNumber, $actRow->code);
                if ($qty === null || $key === null) {
                    continue;
                }
                $norm = UnitNormalizer::normalize($actRow->unit);
                $baseUnit = UnitNormalizer::canonicalBase($norm['unit_base']);
                if (isset($lsrVolumes[$key]) && $baseUnit !== '' && $lsrVolumes[$key]['base_unit'] !== '' && $baseUnit !== $lsrVolumes[$key]['base_unit']) {
                    $unitMismatchKeys[$key] = true;
                    $ks2BaseUnits[$key] ??= $baseUnit;
                }
                $scaled = EstimateBcMath::roundQuantity(EstimateBcMath::mul($qty, $norm['unit_multiplier']));
                $cumulativeKs2[$key] = isset($cumulativeKs2[$key])
                    ? EstimateBcMath::add($cumulativeKs2[$key], $scaled, EstimateBcMath::QUANTITY_PRECISION)
                    : $scaled;
            }
        }

        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item || $row->quantity === null) {
                continue;
            }
            $qty = EstimateBcMath::parse($row->quantity);
            $key = $this->ks2PositionKey($row->estimatePositionNo ?? $row->sourcePositionNumber, $row->code);
            if ($qty === null || $key === null) {
                continue;
            }
            $norm = UnitNormalizer::normalize($row->unit);
            $baseUnit = UnitNormalizer::canonicalBase($norm['unit_base']);
            if (isset($lsrVolumes[$key]) && $baseUnit !== '' && $lsrVolumes[$key]['base_unit'] !== '' && $baseUnit !== $lsrVolumes[$key]['base_unit']) {
                $unitMismatchKeys[$key] = true;
                $ks2BaseUnits[$key] = $baseUnit;
            }
            $scaled = EstimateBcMath::roundQuantity(EstimateBcMath::mul($qty, $norm['unit_multiplier']));
            $cumulativeKs2[$key] = isset($cumulativeKs2[$key])
                ? EstimateBcMath::add($cumulativeKs2[$key], $scaled, EstimateBcMath::QUANTITY_PRECISION)
                : $scaled;
            $rowIndexByKey[$key] = $row->rowIndex;
        }

        foreach ($cumulativeKs2 as $key => $cumQty) {
            if (! isset($lsrVolumes[$key])) {
                continue;
            }
            $rowIdx = $rowIndexByKey[$key] ?? null;
            if (isset($unitMismatchKeys[$key])) {
                $lsrBase = $lsrVolumes[$key]['base_unit'];
                $ks2Base = $ks2BaseUnits[$key] ?? '';
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'ks2_lsr_unit_mismatch',
                        level: 4,
                        severity: 'error',
                        message: "КС-2 ({$key}): несовместимые единицы измерения «{$ks2Base}» (КС-2) и «{$lsrBase}» (ЛСР).",
                        rowIndex: $rowIdx,
                        expected: $lsrBase,
                        actual: $ks2Base,
                    ),
                );
                if ($rowIdx !== null) {
                    $anomalousRowIndexes[] = $rowIdx;
                }

                continue;
            }
            $lsrQty = $lsrVolumes[$key]['qty'];
            $excess = EstimateBcMath::sub($cumQty, $lsrQty, EstimateBcMath::QUANTITY_PRECISION);
            if (bccomp($excess, self::QUANTITY_TOLERANCE, EstimateBcMath::QUANTITY_PRECISION) > 0) {
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'ks2_cumulative_exceeds_lsr',
                        level: 4,
                        severity: 'error',
                        message: "КС-2 ({$key}): накопленный объём ∑Q_КС2 ({$cumQty}) превышает объём ЛСР ({$lsrQty}) на {$excess}.",
                        rowIndex: $rowIdx,
                        expected: $lsrQty,
                        actual: $cumQty,
                        delta: $excess,
                    ),
                );
                if ($rowIdx !== null) {
                    $anomalousRowIndexes[] = $rowIdx;
                }
            }
        }
    }

    /**
     * Уровень 4 (КС-3, ОКУД 0322001):
     * 1. Монотонность `гр.4 >= гр.5 >= гр.6 >= 0` (при отсутствии сторно).
     * 2. Рекуррентный баланс периодов: `гр.4_t = гр.4_{t-1} + гр.6_t` и внутри года `гр.5_t = гр.5_{t-1} + гр.6_t`.
     * 3. Кросс-инвариант КС-3 ↔ КС-2: `гр.6 КС-3 (без НДС) = ∑ КС-2 (без НДС) + прямые затраты`.
     *
     * @param  list<VerifiableRow>  $rows
     * @param  array<string, list<string>>  $aliases
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<SectionRepairTarget>  $repairTargets
     * @param  list<int>  $anomalousRowIndexes
     * @param  list<string>  $notes
     */
    private function verifyKs3Level4(
        VerifiableEstimate $estimate,
        array $rows,
        VerificationContext $ctx,
        array $aliases,
        array &$diagnostics,
        array &$repairTargets,
        array &$anomalousRowIndexes,
        array &$notes,
    ): void {
        $ks3Rows = array_values(array_filter(
            $rows,
            static fn (VerifiableRow $r): bool => $r->ks3SinceStart !== null
                || $r->ks3SinceYearStart !== null
                || $r->ks3ReportingPeriod !== null,
        ));

        // 1. Monotonicity check: col4 >= col5 >= col6 >= 0 (unless deductible/storno).
        foreach ($ks3Rows as $row) {
            if ($row->isDeductible) {
                continue;
            }
            $col4 = EstimateBcMath::parse($row->ks3SinceStart);
            $col5 = EstimateBcMath::parse($row->ks3SinceYearStart);
            $col6 = EstimateBcMath::parse($row->ks3ReportingPeriod);

            $violated = false;
            if ($col6 !== null && bccomp($col6, '0', 2) < 0) {
                $violated = true;
            }
            if ($col5 !== null && $col6 !== null && bccomp($col5, $col6, 2) < 0) {
                $violated = true;
            }
            if ($col4 !== null && $col5 !== null && bccomp($col4, $col5, 2) < 0) {
                $violated = true;
            }
            if ($col4 !== null && $col6 !== null && bccomp($col4, $col6, 2) < 0) {
                $violated = true;
            }

            if ($violated) {
                $msg = "КС-3 (row_index={$row->rowIndex}): нарушена монотонность гр.4 ({$col4}) >= гр.5 ({$col5}) >= гр.6 ({$col6}) >= 0.";
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'ks3_monotonicity_violation',
                        level: 4,
                        severity: 'error',
                        message: $msg,
                        rowIndex: $row->rowIndex,
                        context: ['since_start' => $col4, 'since_year_start' => $col5, 'reporting_period' => $col6],
                    ),
                );
                $anomalousRowIndexes[] = $row->rowIndex;
                $repairTargets[] = new SectionRepairTarget(
                    sectionId: "КС-3:{$row->name}",
                    pageRange: $row->pageNumber !== null ? (string) $row->pageNumber : null,
                    missingPositionNumbers: [],
                    declaredSubtotal: $col4 ?? '0.00',
                    computedSubtotal: $col5 ?? ($col6 ?? '0.00'),
                    delta: EstimateBcMath::sub($col4 ?? '0.00', $col5 ?? ($col6 ?? '0.00'), 2),
                    anomalousRowIndexes: [$row->rowIndex],
                    reason: 'ks3_invariant_break',
                    estimateOrdinal: $estimate->ordinal,
                    sectionIdentity: "estimate:{$estimate->ordinal}:ks3:{$row->rowIndex}",
                    pageStart: $row->pageNumber,
                    pageEnd: $row->pageNumber,
                );
            }
        }

        // 2. Recurrent period balance against previous KS-3 (t-1).
        if ($ctx->previousKs3 !== null) {
            /** @var array<string, VerifiableRow> $prevMap */
            $prevMap = [];
            foreach ($ctx->previousKs3->rows as $prevRow) {
                if ($prevRow->ks3SinceStart === null && $prevRow->ks3SinceYearStart === null) {
                    continue;
                }
                $prevMap[$this->ks3RowMatchKey($prevRow)] = $prevRow;
            }

            $sameYear = $this->ks3SameCalendarYear($ctx->previousKs3->passport, $estimate->passport);

            foreach ($ks3Rows as $row) {
                $prevRow = $prevMap[$this->ks3RowMatchKey($row)]
                    ?? (count($ks3Rows) === 1 && count($prevMap) === 1 ? array_values($prevMap)[0] : null);
                if ($prevRow === null) {
                    continue;
                }

                $col4 = EstimateBcMath::parse($row->ks3SinceStart);
                $col5 = EstimateBcMath::parse($row->ks3SinceYearStart);
                $col6 = EstimateBcMath::parse($row->ks3ReportingPeriod);
                $prev4 = EstimateBcMath::parse($prevRow->ks3SinceStart);
                $prev5 = EstimateBcMath::parse($prevRow->ks3SinceYearStart);

                if ($col4 !== null && $prev4 !== null && $col6 !== null) {
                    $expected4 = EstimateBcMath::roundMoney(EstimateBcMath::add($prev4, $col6));
                    if (! EstimateBcMath::withinTolerance($expected4, $col4, '0.02', 2)) {
                        $delta = EstimateBcMath::sub($col4, $expected4, 2);
                        $this->recordDiagnostic(
                            diagnostics: $diagnostics,
                            notes: $notes,
                            diagnostic: new VerificationDiagnostic(
                                code: 'ks3_period_balance_violation',
                                level: 4,
                                severity: 'error',
                                message: "КС-3 баланс с начала работ (row_index={$row->rowIndex}): гр.4_t ({$col4}) ≠ гр.4_{t-1} ({$prev4}) + гр.6_t ({$col6}) = {$expected4}.",
                                rowIndex: $row->rowIndex,
                                expected: $expected4,
                                actual: $col4,
                                delta: $delta,
                            ),
                        );
                        $anomalousRowIndexes[] = $row->rowIndex;
                        $repairTargets[] = new SectionRepairTarget(
                            sectionId: "КС-3:{$row->name}",
                            pageRange: $row->pageNumber !== null ? (string) $row->pageNumber : null,
                            missingPositionNumbers: [],
                            declaredSubtotal: $col4,
                            computedSubtotal: $expected4,
                            delta: $delta,
                            anomalousRowIndexes: [$row->rowIndex],
                            reason: 'ks3_invariant_break',
                            estimateOrdinal: $estimate->ordinal,
                            sectionIdentity: "estimate:{$estimate->ordinal}:ks3:{$row->rowIndex}",
                            pageStart: $row->pageNumber,
                            pageEnd: $row->pageNumber,
                        );
                    }
                }

                if ($sameYear && $col5 !== null && $prev5 !== null && $col6 !== null) {
                    $expected5 = EstimateBcMath::roundMoney(EstimateBcMath::add($prev5, $col6));
                    if (! EstimateBcMath::withinTolerance($expected5, $col5, '0.02', 2)) {
                        $delta = EstimateBcMath::sub($col5, $expected5, 2);
                        $this->recordDiagnostic(
                            diagnostics: $diagnostics,
                            notes: $notes,
                            diagnostic: new VerificationDiagnostic(
                                code: 'ks3_period_balance_violation',
                                level: 4,
                                severity: 'error',
                                message: "КС-3 баланс с начала года (row_index={$row->rowIndex}): гр.5_t ({$col5}) ≠ гр.5_{t-1} ({$prev5}) + гр.6_t ({$col6}) = {$expected5}.",
                                rowIndex: $row->rowIndex,
                                expected: $expected5,
                                actual: $col5,
                                delta: $delta,
                            ),
                        );
                        $anomalousRowIndexes[] = $row->rowIndex;
                        $repairTargets[] = new SectionRepairTarget(
                            sectionId: "КС-3:{$row->name}",
                            pageRange: $row->pageNumber !== null ? (string) $row->pageNumber : null,
                            missingPositionNumbers: [],
                            declaredSubtotal: $col5,
                            computedSubtotal: $expected5,
                            delta: $delta,
                            anomalousRowIndexes: [$row->rowIndex],
                            reason: 'ks3_invariant_break',
                            estimateOrdinal: $estimate->ordinal,
                            sectionIdentity: "estimate:{$estimate->ordinal}:ks3:{$row->rowIndex}",
                            pageStart: $row->pageNumber,
                            pageEnd: $row->pageNumber,
                        );
                    }
                }
            }
        }

        // 3. Reconcile KS-3 column 6 (summary rows FIRST) against footer subtotal AND paired KS-2 acts.
        $ks3RowsCol6Total = $this->resolveKs3ReportingPeriodTotal($estimate, $ks3Rows, $aliases);
        $ks3FooterNoVat = $this->resolveKs3FooterSubtotalNoVat($estimate, $aliases);

        if ($ks3RowsCol6Total !== null && $ks3FooterNoVat !== null && ! EstimateBcMath::withinTolerance($ks3RowsCol6Total, $ks3FooterNoVat, '0.05', 2)) {
            $delta = EstimateBcMath::sub($ks3FooterNoVat, $ks3RowsCol6Total, 2);
            $this->recordDiagnostic(
                diagnostics: $diagnostics,
                notes: $notes,
                diagnostic: new VerificationDiagnostic(
                    code: 'ks3_period_balance_violation',
                    level: 4,
                    severity: 'error',
                    message: "Сверка КС-3: итог гр.6 по строкам ({$ks3RowsCol6Total}) ≠ итогу без НДС в концовке ({$ks3FooterNoVat}).",
                    expected: $ks3RowsCol6Total,
                    actual: $ks3FooterNoVat,
                    delta: $delta,
                ),
            );
            $ks3Pages = array_values(array_filter(array_map(static fn (VerifiableRow $r): ?int => $r->pageNumber, $ks3Rows), static fn (?int $p): bool => $p !== null));
            [$ks3Start, $ks3End] = self::resolvePageBounds($ks3Pages);
            $repairTargets[] = new SectionRepairTarget(
                sectionId: 'КС-3:итог_отчётного_периода',
                pageRange: self::formatPageRange($ks3Pages),
                missingPositionNumbers: [],
                declaredSubtotal: $ks3FooterNoVat,
                computedSubtotal: $ks3RowsCol6Total,
                delta: $delta,
                anomalousRowIndexes: array_map(static fn (VerifiableRow $r): int => $r->rowIndex, $ks3Rows),
                reason: 'ks3_invariant_break',
                estimateOrdinal: $estimate->ordinal,
                sectionIdentity: "estimate:{$estimate->ordinal}:ks3:footer",
                pageStart: $ks3Start,
                pageEnd: $ks3End,
            );
        }

        if ($ctx->pairedKs2Acts !== []) {
            $ks2Sum = '0.00';
            foreach ($ctx->pairedKs2Acts as $act) {
                $actSubtotal = $this->resolveEstimateSubtotalNoVat($act, $aliases);
                if ($actSubtotal !== null) {
                    $ks2Sum = EstimateBcMath::add($ks2Sum, $actSubtotal, 2);
                }
            }
            $direct = EstimateBcMath::parse($ctx->ks3DirectCostsWithoutKs2) ?? '0.00';
            $expectedCol6 = EstimateBcMath::roundMoney(EstimateBcMath::add($ks2Sum, $direct));

            $ks3Col6Total = $ks3RowsCol6Total ?? $ks3FooterNoVat;
            if ($ks3Col6Total !== null) {
                $tol = EstimateBcMath::max('0.05', bcmul('0.01', (string) max(1, count($ctx->pairedKs2Acts)), 2), 2);
                if (! EstimateBcMath::withinTolerance($expectedCol6, $ks3Col6Total, $tol, 2)) {
                    $delta = EstimateBcMath::sub($ks3Col6Total, $expectedCol6, 2);
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'ks3_ks2_reconciliation_mismatch',
                            level: 4,
                            severity: 'error',
                            message: "Сверка КС-3↔КС-2: итог гр.6 КС-3 ({$ks3Col6Total}) ≠ ∑КС-2 ({$ks2Sum}) + прямые ({$direct}) = {$expectedCol6}.",
                            expected: $expectedCol6,
                            actual: $ks3Col6Total,
                            delta: $delta,
                        ),
                    );
                    $ks3Pages = array_values(array_filter(array_map(static fn (VerifiableRow $r): ?int => $r->pageNumber, $ks3Rows), static fn (?int $p): bool => $p !== null));
                    [$ks3Start, $ks3End] = self::resolvePageBounds($ks3Pages);
                    $repairTargets[] = new SectionRepairTarget(
                        sectionId: 'КС-3:итог_отчётного_периода',
                        pageRange: self::formatPageRange($ks3Pages),
                        missingPositionNumbers: [],
                        declaredSubtotal: $ks3Col6Total,
                        computedSubtotal: $expectedCol6,
                        delta: $delta,
                        anomalousRowIndexes: array_map(static fn (VerifiableRow $r): int => $r->rowIndex, $ks3Rows),
                        reason: 'ks3_invariant_break',
                        estimateOrdinal: $estimate->ordinal,
                        sectionIdentity: "estimate:{$estimate->ordinal}:ks3:footer",
                        pageStart: $ks3Start,
                        pageEnd: $ks3End,
                    );
                }
            }
        }
    }

    /**
     * Неблокирующий нормативный аудит 2026 (Приказы № 209/пр и № 210/пр, `04 §5.2`, `04 §5.4` п. 5):
     * - Запрет `K = 1.03 / 1.15` на пп. 109, 110, 112, 113 таблицы НР (п. 27.1 812/пр).
     * - Диапазон ставок СП (36%–140%) при `frsn_date >= 2026-10-20`.
     *
     * @param  list<VerifiableRow>  $rows
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<string>  $notes
     */
    private function verifyRegulatoryAudit2026(
        array $rows,
        VerifiablePassport $passport,
        array &$diagnostics,
        array &$notes,
    ): void {
        $frsnDate = $passport->frsnDate;
        $order209Active = $frsnDate === null || strcmp($frsnDate, self::ORDER_209_210_EFFECTIVE_DATE) >= 0;
        $order210RangeActive = $frsnDate !== null && strcmp($frsnDate, self::ORDER_209_210_EFFECTIVE_DATE) >= 0;

        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item) {
                continue;
            }

            // 209/пр п. 27.1 812/пр: ban K = 1.03 / 1.15 on NR table items 109, 110, 112, 113.
            if ($order209Active && $row->nrTableItem !== null && in_array($row->nrTableItem, self::BANNED_NR_TABLE_ITEMS_209_PR, true)) {
                $candidateCoeffs = [];
                $nrCoeff = EstimateBcMath::parse($row->nrCoeff);
                if ($nrCoeff !== null) {
                    $candidateCoeffs[] = $nrCoeff;
                }
                foreach ($row->modifiers as $mod) {
                    $modVal = EstimateBcMath::parse($mod->value);
                    if ($modVal !== null) {
                        $candidateCoeffs[] = $modVal;
                    }
                }

                foreach ($candidateCoeffs as $coeffVal) {
                    foreach (self::BANNED_NR_COEFFS_209_PR as $banned) {
                        if (bccomp($coeffVal, $banned, 4) === 0) {
                            $this->recordDiagnostic(
                                diagnostics: $diagnostics,
                                notes: $notes,
                                diagnostic: new VerificationDiagnostic(
                                    code: 'audit_209_pr_banned_coeff',
                                    level: 4,
                                    severity: 'warning',
                                    message: "Аудит 209/пр (п. 27.1 812/пр, row_index={$row->rowIndex}): коэффициент K={$banned} запрещён для п. {$row->nrTableItem} таблицы НР.",
                                    rowIndex: $row->rowIndex,
                                    actual: $coeffVal,
                                    nonReaskable: true,
                                    context: ['nr_table_item' => $row->nrTableItem, 'banned_coeff' => $banned],
                                ),
                            );
                            break 2;
                        }
                    }
                }
            }

            // 210/пр SP rate range check (36%..140%) conditioned on frsn_date >= 2026-10-20.
            if ($order210RangeActive && $row->spRateBase !== null) {
                $spBase = EstimateBcMath::parse($row->spRateBase);
                if ($spBase !== null && (bccomp($spBase, '36', 2) < 0 || bccomp($spBase, '140', 2) > 0)) {
                    $this->recordDiagnostic(
                        diagnostics: $diagnostics,
                        notes: $notes,
                        diagnostic: new VerificationDiagnostic(
                            code: 'audit_210_pr_sp_range',
                            level: 4,
                            severity: 'warning',
                            message: "Аудит 210/пр (row_index={$row->rowIndex}): ставка СП {$spBase}% выходит за допустимый диапазон 36%–140%.",
                            rowIndex: $row->rowIndex,
                            actual: $spBase,
                            nonReaskable: true,
                        ),
                    );
                }
            }
        }
    }

    /**
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<SectionRepairTarget>  $repairTargets
     * @param  list<int>  $anomalousRowIndexes
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     * @param  list<string>  $notes
     * @param  array<string, mixed>  $metadata
     */
    private function finalizeResult(
        bool $severeCompleteness,
        array $diagnostics,
        array $repairTargets,
        array $anomalousRowIndexes,
        array $rowReasons,
        array $rowNotes,
        array $notes,
        ?string $detectedNrSpRoundingMode,
        bool $wholeRubleMode,
        bool $scaleThousandDetected,
        ?TaxRegime $detectedTaxRegime,
        ?string $resolvedGrandTotal,
        ?string $computedGrandTotal,
        ?string $grandTotalDelta,
        ?string $nmckVariancePct,
        array $metadata,
    ): VerificationResult {
        $hasSuspiciousDiagnostic = false;
        foreach ($diagnostics as $diag) {
            if ($diag->severity === 'error') {
                $hasSuspiciousDiagnostic = true;
                break;
            }
            if ($diag->severity === 'warning' && ! in_array($diag->code, ['audit_209_pr_banned_coeff', 'audit_210_pr_sp_range'], true)) {
                $hasSuspiciousDiagnostic = true;
                break;
            }
        }

        $status = match (true) {
            $severeCompleteness => EstimateValidationStatus::Invalid,
            $repairTargets !== [] || $hasSuspiciousDiagnostic => EstimateValidationStatus::Suspicious,
            default => EstimateValidationStatus::Valid,
        };

        return new VerificationResult(
            status: $status,
            diagnostics: $diagnostics,
            repairTargets: $repairTargets,
            anomalousRowIndexes: array_values(array_unique($anomalousRowIndexes)),
            rowReasons: $rowReasons,
            rowNotes: $rowNotes,
            notes: $notes,
            detectedNrSpRoundingMode: $detectedNrSpRoundingMode,
            wholeRubleMode: $wholeRubleMode,
            scaleThousandDetected: $scaleThousandDetected,
            detectedTaxRegime: $detectedTaxRegime,
            resolvedGrandTotal: $resolvedGrandTotal,
            computedGrandTotal: $computedGrandTotal,
            grandTotalDelta: $grandTotalDelta,
            nmckVariancePct: $nmckVariancePct,
            metadata: $metadata,
        );
    }

    /**
     * @return array{deductible: bool, unaccounted_material: bool, equipment: bool, transport_prr: bool, restoration: bool, pnr: bool}
     */
    private function classifyRowExceptions(VerifiableRow $row, VerifiablePassport $passport): array
    {
        $code = trim($row->code ?? '');
        $name = mb_strtolower($row->name);
        $qty = EstimateBcMath::parse($row->quantity);
        $totalCurr = EstimateBcMath::parse($row->totalPriceCurr);
        $totalBase = EstimateBcMath::parse($row->totalPriceBase);

        $deductible = $row->isDeductible
            || $passport->isCorrectionEstimate
            || ($qty !== null && bccomp($qty, '0', 7) < 0)
            || ($totalCurr !== null && bccomp($totalCurr, '0', 2) < 0)
            || ($totalBase !== null && bccomp($totalBase, '0', 2) < 0)
            || preg_match('/\b(исключить|замена|за\s+минусом|вычет)\b/iu', $name) === 1;

        $unaccounted = $row->isUnaccountedMaterial ?? (
            str_starts_with($code, 'ТЦ_')
            || preg_match('/^ТЦ[_\-\s]/u', $code) === 1
        );

        $allEquipmentResources = $row->resources !== []
            && count(array_filter($row->resources, static fn (VerifiableResource $r): bool => $r->resourceType === ResourceType::Equipment)) === count($row->resources);

        $equipment = $row->isEquipment ?? (
            $passport->estimateType !== EstimateType::MarketAnalysis && (
                $row->equipmentTransportCost !== null
                || $row->equipmentZsrCost !== null
                || $allEquipmentResources
                || preg_match('/^(ОБ[\s\-_]|ФСБЦ)/iu', $code) === 1
            )
        );

        $transportPrr = $row->isTransportOrPrr ?? (
            $row->haulDistanceKm !== null
            || preg_match('/ФССЦпг|ПРР/iu', $code) === 1
            || preg_match('/перевозк|погрузочно-разгрузочн|\bпрр\b/iu', $name) === 1
        );

        $regBase = mb_strtolower($passport->regulatoryBase ?? '');
        $restoration = $row->isRestoration ?? (
            preg_match('/^(ССН|РЭСН|ГЭСНр-84)/iu', $code) === 1
            || str_contains($regBase, '1984')
            || str_contains($regBase, 'ссн-84')
            || str_contains($regBase, 'реставр')
        );

        $pnr = $row->isPnr ?? (
            $row->loadPercent !== null
            || $row->idlePercent !== null
            || preg_match('/^(ГЭСНп|ФЕРп|ТЕРп)/iu', $code) === 1
        );

        return [
            'deductible' => $deductible,
            'unaccounted_material' => $unaccounted,
            'equipment' => $equipment,
            'transport_prr' => $transportPrr,
            'restoration' => $restoration,
            'pnr' => $pnr,
        ];
    }

    private function isMachinistSalaryResource(VerifiableResource $res): bool
    {
        if ($res->isMachinistSalary) {
            return true;
        }
        $code = trim($res->code ?? '');
        if (str_starts_with($code, '4-100-') || preg_match('/^4[\-.]100[\-.]/u', $code) === 1) {
            return true;
        }

        return $res->resourceType === ResourceType::Labor
            && preg_match('/машинист|\bзпм\b|\bотм\b|тзм/iu', $res->name) === 1;
    }

    /**
     * @param  list<VerifiableModifier>  $modifiers
     * @return list<numeric-string>
     */
    private function extractModifierValues(array $modifiers, bool $includeQty = true, bool $includeCost = true): array
    {
        $factors = [];
        foreach ($modifiers as $modifier) {
            $isQty = $modifier->kind === ModifierKind::Qty;
            if (($isQty && ! $includeQty) || (! $isQty && ! $includeCost)) {
                continue;
            }
            $val = EstimateBcMath::parse($modifier->value);
            if ($val !== null) {
                $factors[] = $val;
            }
        }

        return $factors;
    }

    /**
     * @param  list<VerifiableRow>  $rows
     */
    private function inferCalcMethod(array $rows): ?CalcMethod
    {
        $hasBase = false;
        $hasIndex = false;
        $hasResources = false;
        foreach ($rows as $row) {
            if ($row->unitPriceBase !== null || $row->totalPriceBase !== null || $row->ozpBase !== null) {
                $hasBase = true;
            }
            if ($row->indexValue !== null || $row->indexCode !== null) {
                $hasIndex = true;
            }
            if ($row->resources !== []) {
                $hasResources = true;
            }
        }

        if ($hasBase && $hasResources) {
            return CalcMethod::ResourceIndex;
        }
        if ($hasBase || $hasIndex) {
            return CalcMethod::BaseIndex;
        }
        if ($hasResources) {
            return CalcMethod::Resource;
        }

        return null;
    }

    /**
     * @param  list<VerifiableRow>  $rows
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     * @param  list<string>  $notes
     */
    private function checkRowIndexMonotonicity(
        array $rows,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$rowReasons,
        array &$rowNotes,
        array &$notes,
    ): void {
        $previousIndex = null;
        $seen = [];

        foreach ($rows as $row) {
            if (isset($seen[$row->rowIndex])) {
                $anomalousRowIndexes[] = $row->rowIndex;
                $note = "дубль row_index={$row->rowIndex} после стичинга (не должен встречаться, defensive-проверка)";
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'duplicate_row_index',
                        level: 2,
                        severity: 'warning',
                        message: $note,
                        rowIndex: $row->rowIndex,
                    ),
                );
                $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::NumberingGap, $note);

                continue;
            }

            $seen[$row->rowIndex] = true;

            if ($previousIndex !== null && $row->rowIndex > $previousIndex + 1) {
                $anomalousRowIndexes[] = $row->rowIndex;
                $note = "разрыв нумерации: row_index {$previousIndex} → {$row->rowIndex}";
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'numbering_gap',
                        level: 2,
                        severity: 'warning',
                        message: $note,
                        rowIndex: $row->rowIndex,
                    ),
                );
                $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, RowQualityReason::NumberingGap, $note);
            }

            $previousIndex = $row->rowIndex;
        }
    }

    /**
     * @param  list<VerifiableRow>  $rows
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<string>  $notes
     */
    private function checkCompleteness(?int $rowsExpected, array $rows, array &$diagnostics, array &$notes, bool $allowSummaryRows = false): bool
    {
        $extracted = count(array_filter(
            $rows,
            static fn (VerifiableRow $r): bool => $r->rowType === RowType::Item
                || ($allowSummaryRows && $r->rowType === RowType::SummaryRow),
        ));
        if ($extracted === 0) {
            $this->recordDiagnostic($diagnostics, $notes, new VerificationDiagnostic(
                code: 'no_item_rows',
                level: 2,
                severity: 'error',
                message: 'В смете нет ни одной позиции. Заголовки и итоги не подтверждают полноту.',
                expected: (string) max(1, $rowsExpected ?? 0),
                actual: '0',
            ));

            return true;
        }

        if ($rowsExpected === null || $rowsExpected <= 0) {
            return false;
        }

        $diff = abs($extracted - $rowsExpected);

        if ($diff === 0) {
            return false;
        }

        $ratio = EstimateBcMath::div((string) $diff, (string) $rowsExpected);
        // Потеря даже одной ожидаемой позиции существенна. Окончательный допуск
        // проверяет независимые координаты, поэтому ошибка счётчика модели не блокирует запись.
        $severe = $extracted < $rowsExpected || bccomp($ratio, self::SEVERE_COMPLETENESS_RATIO, 8) > 0;
        $note = "полнота: rows_expected={$rowsExpected}, извлечено позиций={$extracted} (расхождение {$diff})";

        $this->recordDiagnostic(
            diagnostics: $diagnostics,
            notes: $notes,
            diagnostic: new VerificationDiagnostic(
                code: 'completeness_mismatch',
                level: 2,
                severity: $severe ? 'error' : 'warning',
                message: $note,
                expected: (string) $rowsExpected,
                actual: (string) $extracted,
                delta: (string) ($extracted - $rowsExpected),
            ),
        );

        return $severe;
    }

    /**
     * @param  list<VerifiableRow>  $rows
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     */
    private function checkRequiredItemFields(array $rows, array &$rowReasons, array &$rowNotes): void
    {
        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item) {
                continue;
            }

            $fields = [
                'source_position_number' => $row->sourcePositionNumber,
                'code' => $row->code,
                'name' => $row->name,
                'unit' => $row->unit,
                'quantity' => $row->quantity,
            ];

            foreach ($fields as $fieldName => $value) {
                if ($value !== null && trim($value) !== '') {
                    continue;
                }
                $label = self::REQUIRED_FIELD_LABELS[$fieldName];
                $this->addRowIssue(
                    $rowReasons,
                    $rowNotes,
                    $row->rowIndex,
                    RowQualityReason::RequiredFieldMissing,
                    "не заполнено обязательное поле «{$label}»",
                );
            }
        }
    }

    /**
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  list<string>  $notes
     * @return numeric-string|null
     */
    private function parseRowDecimal(
        ?string $raw,
        string $fieldName,
        int $rowIndex,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$notes,
    ): ?string {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $parsed = EstimateBcMath::parse($raw);
        if ($parsed === null) {
            $this->recordDiagnostic(
                diagnostics: $diagnostics,
                notes: $notes,
                diagnostic: new VerificationDiagnostic(
                    code: 'invalid_numeric_value',
                    level: 1,
                    severity: 'error',
                    message: "Нечисловое значение поля {$fieldName} «{$raw}» в строке row_index={$rowIndex}.",
                    rowIndex: $rowIndex,
                    actual: $raw,
                ),
            );
            $anomalousRowIndexes[] = $rowIndex;

            return null;
        }

        return $parsed;
    }

    private function isComponentOrPositionSubtotal(VerifiableRow $row): bool
    {
        $label = mb_strtolower(trim($row->name));
        $code = mb_strtolower(trim($row->code ?? ''));

        if (str_contains($label, 'по позиции') || str_contains($label, 'по расценке')) {
            return true;
        }

        if ($code !== '' && preg_match('/^(?:пр\/)?(?:812|774|мдс)/iu', $code) === 1) {
            return true;
        }

        if (in_array($label, [
            'фот',
            'итого фот',
            'итого прямые затраты',
            'прямые затраты',
            'всего прямые затраты',
            'итого пз',
            'нр',
            'сп',
        ], true)) {
            return true;
        }

        return preg_match('/^(?:итого\s+|всего\s+)?(?:нр|накладные расходы|сп|сметная прибыль|фот|фонд оплаты труда|оплата труда|озп|зпм|отм|эм|эксплуатация машин|материалы|оборудование)(?:\s|$)/iu', $label) === 1;
    }

    /** @return array{int, int}|null */
    private function chapterRange(string $label): ?array
    {
        if (preg_match('/^\s*(?:итого|всего)\s+по\s+(?:главам|гл\.)\s*(?:с\s+)?№?\s*(\d+)\s*(?:\p{Pd}|−|по)\s*№?\s*(\d+)\s*[.:]?\s*$/iu', $label, $match) !== 1) {
            return null;
        }
        $first = (int) $match[1];
        $last = (int) $match[2];

        return $first > 0 && $last >= $first ? [$first, $last] : null;
    }

    /** Строка-итог всей сметы (а не раздела), которую модель оставила среди строк таблицы. */
    private function isEstimateLevelSubtotal(VerifiableRow $row): bool
    {
        $label = str_replace('ё', 'е', mb_strtolower(trim($row->name)));
        foreach (['по смете', 'по локальной смете', 'по локальному сметному расчету', 'по сметному расчету', 'по лср', 'по акту', 'по разделам', 'по объекту'] as $needle) {
            if (str_contains($label, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function isSubsectionSubtotal(VerifiableRow $row, bool $subsectionOpen, int $subsectionItemCount): bool
    {
        if ($row->isSubtotalSubsection !== null) {
            return $row->isSubtotalSubsection && $subsectionOpen;
        }

        $label = mb_strtolower($row->name);
        if (str_contains($label, 'подраздел')) {
            return $subsectionOpen;
        }
        if (str_contains($label, 'раздел')) {
            return false;
        }

        return $subsectionOpen && $subsectionItemCount > 0;
    }

    /**
     * @param  numeric-string  $declared
     * @param  VerifierConfig  $cfg
     * @return numeric-string
     */
    private function sectionTolerance(int $itemCount, string $declared, array $cfg): string
    {
        if ($cfg['override_section_tol_rub'] !== null) {
            return $cfg['override_section_tol_rub'];
        }

        $base = bcmul('0.05', (string) max(1, $itemCount), 2);
        $pct = EstimateBcMath::mul(EstimateBcMath::abs($declared), $cfg['section_tolerance_pct']);

        return EstimateBcMath::max($base, $pct);
    }

    /**
     * @param  numeric-string  $declared
     * @param  VerifierConfig  $cfg
     * @return numeric-string
     */
    private function totalTolerance(string $declared, int $rowCount, array $cfg): string
    {
        if ($cfg['override_section_tol_rub'] !== null) {
            return $cfg['override_section_tol_rub'];
        }

        $base = EstimateBcMath::max('0.05', bcmul('0.01', (string) max(1, $rowCount), 2), 2);
        $pct = EstimateBcMath::mul(EstimateBcMath::abs($declared), $cfg['section_tolerance_pct']);

        return EstimateBcMath::max($base, $pct);
    }

    /**
     * @param  array<string, list<string>>  $aliases
     */
    private function classifyTotalNode(VerifiableTotal $node, array $aliases): string
    {
        $label = mb_strtolower(trim($node->label));

        // Explicit TotalKind takes priority (except legacy Total, which is further disambiguated by label).
        if ($node->kind !== null && $node->kind !== TotalKind::Total && $node->kind !== TotalKind::Other && $node->kind !== TotalKind::Additional) {
            if ($node->kind === TotalKind::Vat) {
                return $this->classifyVatSubcategory($node, $label);
            }

            return $node->kind->value;
        }

        if (str_contains($label, 'к оплате')) {
            return 'to_pay';
        }

        if (preg_match('/ст\.?\s*149/u', $label) === 1) {
            return 'st149_exempt_deduction';
        }

        // Match specific subtotal_no_vat labels («Итого без НДС», «Итого по смете без НДС») BEFORE generic «ндс»!
        $priorityOrder = [
            'returnable_informational',
            'input_vat_compensation',
            'subtotal_with_compensation',
            'grand_total',
            'section_subtotal',
            'direct_costs',
            'overhead',
            'profit',
            'machinist_salary',
            'labor',
            'machines',
            'materials',
            'equipment',
            'contingency_reserve',
            'limited',
            'subtotal_no_vat',
            'vat_standard_22',
            'vat_transitional_20',
            'vat_reduced_10',
            'vat_usn_5',
            'vat_usn_7',
            'vat',
        ];

        foreach ($priorityOrder as $key) {
            foreach ($aliases[$key] ?? [] as $alias) {
                $needle = mb_strtolower(trim($alias));
                if ($needle !== '' && str_contains($label, $needle)) {
                    return $key;
                }
            }
        }

        if ($node->kind === TotalKind::Total || in_array($label, ['итого', 'всего'], true)) {
            return 'legacy_total';
        }

        return 'other';
    }

    private function classifyVatSubcategory(VerifiableTotal $node, string $label): string
    {
        $rate = $this->extractVatRateFraction($node, 'vat');
        if ($rate !== null) {
            return match (true) {
                bccomp($rate, '0.22', 4) === 0 => 'vat_standard_22',
                bccomp($rate, '0.20', 4) === 0 => 'vat_transitional_20',
                bccomp($rate, '0.10', 4) === 0 => 'vat_reduced_10',
                bccomp($rate, '0.05', 4) === 0 => 'vat_usn_5',
                bccomp($rate, '0.07', 4) === 0 => 'vat_usn_7',
                default => 'vat',
            };
        }

        if (str_contains($label, '22%')) {
            return 'vat_standard_22';
        }
        if (str_contains($label, '20%')) {
            return 'vat_transitional_20';
        }
        if (str_contains($label, '10%')) {
            return 'vat_reduced_10';
        }
        if (str_contains($label, '5%')) {
            return 'vat_usn_5';
        }
        if (str_contains($label, '7%')) {
            return 'vat_usn_7';
        }

        return 'vat';
    }

    /**
     * @param  list<array{node: VerifiableTotal, category: string}>  $vatLines
     */
    private function resolveTaxRegime(
        VerifiablePassport $passport,
        array $vatLines,
        ?VerifiableTotal $compensationLine,
    ): ?TaxRegime {
        if ($passport->taxRegime !== null) {
            return $passport->taxRegime;
        }

        $hasComp = $compensationLine !== null
            || ($passport->inputVatCompensationAmount !== null && bccomp(EstimateBcMath::parse($passport->inputVatCompensationAmount) ?? '0', '0', 2) > 0);

        $rate = null;
        if ($vatLines !== []) {
            $rate = $this->extractVatRateFraction($vatLines[0]['node'], $vatLines[0]['category']);
        } elseif ($passport->vatRate !== null) {
            $rate = $this->normalizeRateToFraction($passport->vatRate);
        }

        if ($rate !== null) {
            if (bccomp($rate, '0.05', 4) === 0) {
                return TaxRegime::UsnVat5;
            }
            if (bccomp($rate, '0.07', 4) === 0) {
                return TaxRegime::UsnVat7;
            }
            if (bccomp($rate, '0.22', 4) === 0) {
                return TaxRegime::OsnoVat22;
            }
            if (bccomp($rate, '0.20', 4) === 0) {
                return TaxRegime::TransitionalVat20;
            }
            if (bccomp($rate, '0.10', 4) === 0) {
                return TaxRegime::ReducedVat10;
            }
            if (bccomp($rate, '0.00', 4) === 0) {
                return $hasComp ? TaxRegime::UsnNoVatCompensation : TaxRegime::VatExemptNoCompensation;
            }
        }

        return $hasComp ? TaxRegime::UsnNoVatCompensation : null;
    }

    /**
     * @return numeric-string|null Decimal fraction like `'0.22'`, `'0.05'`, `'0.07'`.
     */
    private function extractVatRateFraction(VerifiableTotal $node, string $category): ?string
    {
        if ($node->rate !== null) {
            $norm = $this->normalizeRateToFraction($node->rate);
            if ($norm !== null) {
                return $norm;
            }
        }

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*%/u', $node->label, $matches) === 1) {
            return $this->normalizeRateToFraction($matches[1]);
        }

        return match ($category) {
            'vat_standard_22' => '0.22',
            'vat_transitional_20' => '0.20',
            'vat_reduced_10' => '0.10',
            'vat_usn_5' => '0.05',
            'vat_usn_7' => '0.07',
            default => null,
        };
    }

    /**
     * @return numeric-string|null
     */
    private function normalizeRateToFraction(string $raw): ?string
    {
        $parsed = EstimateBcMath::parse($raw);
        if ($parsed === null || bccomp($parsed, '0', 6) < 0) {
            return null;
        }
        // Rates >= 1 are percentages (e.g., '22', '5', '7', '10', '20'); rates in (0, 1) are already fractions ('0.22').
        if (bccomp($parsed, '1', 6) >= 0) {
            return EstimateBcMath::div($parsed, '100', 6);
        }

        return $parsed;
    }

    /**
     * @param  numeric-string  $expectedTotal
     * @param  numeric-string  $declaredGrand
     * @param  numeric-string|null  $returnableVal
     * @param  numeric-string  $tol
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<string>  $notes
     */
    private function checkReturnableDeductedFromTotal(
        string $expectedTotal,
        string $declaredGrand,
        ?string $returnableVal,
        string $tol,
        array &$diagnostics,
        array &$notes,
    ): void {
        if ($returnableVal === null || bccomp($returnableVal, '0', 2) <= 0) {
            return;
        }

        $minusReturnable = EstimateBcMath::roundMoney(EstimateBcMath::sub($expectedTotal, $returnableVal));
        if (EstimateBcMath::withinTolerance($minusReturnable, $declaredGrand, $tol, 2)) {
            $this->recordDiagnostic(
                diagnostics: $diagnostics,
                notes: $notes,
                diagnostic: new VerificationDiagnostic(
                    code: 'returnable_included_in_total',
                    level: 3,
                    severity: 'error',
                    message: "Справочные возвратные суммы ({$returnableVal}) ошибочно вычтены из «Всего по смете» ({$declaredGrand} вместо {$expectedTotal}).",
                    expected: $expectedTotal,
                    actual: $declaredGrand,
                    delta: EstimateBcMath::sub($declaredGrand, $expectedTotal, 2),
                ),
            );
        }
    }

    /**
     * @param  FooterComponents  $components
     * @param  list<VerifiableRow>  $rows
     * @return FooterComponents
     */
    private function backfillComponentsFromRows(array $components, array $rows): array
    {
        if ($components['materials'] !== null
            || $components['machines'] !== null
            || $components['equipment'] !== null
            || $components['overhead'] !== null
            || $components['profit'] !== null
        ) {
            return $components;
        }

        $rowSums = [
            'labor' => '0.00',
            'machinist_salary' => '0.00',
            'machines' => '0.00',
            'materials' => '0.00',
            'equipment' => '0.00',
            'overhead' => '0.00',
            'profit' => '0.00',
        ];
        $hasAny = false;

        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item) {
                continue;
            }
            foreach ([
                'labor' => $row->ozpCurr,
                'machinist_salary' => $row->zpmCurr,
                'machines' => $row->emCurr,
                'materials' => $row->matCurr,
                'overhead' => $row->nrAmount,
                'profit' => $row->spAmount,
            ] as $key => $raw) {
                $val = EstimateBcMath::parse($raw);
                if ($val !== null) {
                    $rowSums[$key] = EstimateBcMath::add($rowSums[$key], EstimateBcMath::roundMoney($val), 2);
                    $hasAny = true;
                }
            }
            if (($row->isEquipment === true || $row->equipmentTransportCost !== null || $row->equipmentZsrCost !== null) && $row->totalPriceCurr !== null) {
                $eqVal = EstimateBcMath::parse($row->totalPriceCurr);
                if ($eqVal !== null) {
                    $rowSums['equipment'] = EstimateBcMath::add($rowSums['equipment'], EstimateBcMath::roundMoney($eqVal), 2);
                    $hasAny = true;
                }
            }
        }

        if (! $hasAny) {
            return $components;
        }

        foreach ($rowSums as $key => $val) {
            $components[$key] ??= $val;
        }

        return $components;
    }

    private function isReturnableLabel(string $label): bool
    {
        $lower = mb_strtolower($label);

        return str_contains($lower, 'возвратн') || str_contains($lower, 'возврат материал');
    }

    /**
     * @return non-empty-list<int>|null
     */
    private function parseSourcePositionNumber(?string $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        $clean = trim(preg_replace('/^[№#\s]+/u', '', $raw) ?? '');
        $clean = rtrim($clean, '.');
        if ($clean === '' || preg_match('/^\d+(?:\.\d+)*$/D', $clean) !== 1) {
            return null;
        }

        return array_map(static fn (string $part): int => (int) $part, explode('.', $clean));
    }

    /**
     * @return list<string>
     */
    private function buildMissingPositionList(int $prevMajor, int $currMajor): array
    {
        $count = $currMajor - $prevMajor - 1;
        if ($count <= 0) {
            return [];
        }
        if ($count > 50) {
            return [($prevMajor + 1).'..'.($currMajor - 1)];
        }

        return array_map(static fn (int $n): string => (string) $n, range($prevMajor + 1, $currMajor - 1));
    }

    /**
     * @param  list<int>  $pages
     */
    private static function formatPageRange(array $pages): ?string
    {
        if ($pages === []) {
            return null;
        }
        $min = min($pages);
        $max = max($pages);

        return $min === $max ? (string) $min : "{$min}-{$max}";
    }

    /**
     * @param  list<int>  $pages
     * @return array{0: int|null, 1: int|null}
     */
    private static function resolvePageBounds(array $pages): array
    {
        if ($pages === []) {
            return [null, null];
        }

        return [min($pages), max($pages)];
    }

    private static function buildSectionIdentity(int $estimateOrdinal, string $sectionTitle, ?int $headerRowIndex): string
    {
        $idxPart = $headerRowIndex !== null ? (string) $headerRowIndex : 'root';

        return "estimate:{$estimateOrdinal}:section:{$idxPart}:{$sectionTitle}";
    }

    /**
     * Reconciles all applicable VAT lines under uniform VAT regimes (respecting parent-child VAT hierarchy and taxable bases).
     *
     * @param  list<array{node: VerifiableTotal, category: string}>  $vatLines
     * @param  numeric-string  $expectedRateFrac
     * @param  numeric-string  $tol
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<string>  $notes
     * @return array{declared_vat: ?numeric-string}
     */
    private function reconcileOsnoVatLines(
        array $vatLines,
        string $expectedRateFrac,
        string $tol,
        array &$diagnostics,
        array &$notes,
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
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'vat_arithmetic_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "Сумма дочерних строк НДС ({$childSum}) ≠ итоговому узлу НДС «{$parentNode->label}» ({$parentVal}).",
                        expected: $childSum,
                        actual: $parentVal,
                        delta: EstimateBcMath::sub($parentVal, $childSum, 2),
                    ),
                );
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
            $lineRate = $this->extractVatRateFraction($vNode, $entry['category']) ?? $expectedRateFrac;
            $expectedLineVat = EstimateBcMath::roundMoney(EstimateBcMath::mul($base, $lineRate));
            if (! EstimateBcMath::withinTolerance($expectedLineVat, $vVal, $tol, 2)) {
                $this->recordDiagnostic(
                    diagnostics: $diagnostics,
                    notes: $notes,
                    diagnostic: new VerificationDiagnostic(
                        code: 'vat_arithmetic_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "НДС по строке «{$vNode->label}»: от базы {$base} ожидалось {$expectedLineVat} ≠ {$vVal}.",
                        expected: $expectedLineVat,
                        actual: $vVal,
                        delta: EstimateBcMath::sub($vVal, $expectedLineVat, 2),
                    ),
                );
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

    private function ks2PositionKey(?string $posNo, ?string $code): ?string
    {
        $p = trim($posNo ?? '');
        $c = mb_strtolower(trim($code ?? ''));
        if ($p === '' && $c === '') {
            return null;
        }

        return "{$p}|{$c}";
    }

    private function ks3RowMatchKey(VerifiableRow $row): string
    {
        $code = mb_strtolower(trim($row->code ?? ''));
        if ($code !== '') {
            return 'code:'.$code;
        }
        $pos = trim($row->sourcePositionNumber ?? '');
        if ($pos !== '') {
            return 'pos:'.$pos;
        }

        return 'name:'.EstimateRowName::prefix($row->name);
    }

    private function ks3SameCalendarYear(VerifiablePassport $prev, VerifiablePassport $curr): bool
    {
        $prevDate = $prev->periodEnd ?? $prev->documentDate;
        $currDate = $curr->periodEnd ?? $curr->documentDate;
        if ($prevDate === null || $currDate === null || strlen($prevDate) < 4 || strlen($currDate) < 4) {
            return true;
        }

        return substr($prevDate, 0, 4) === substr($currDate, 0, 4);
    }

    /**
     * @param  array<string, list<string>>  $aliases
     * @return numeric-string|null
     */
    private function resolveEstimateSubtotalNoVat(VerifiableEstimate $estimate, array $aliases): ?string
    {
        foreach ($estimate->totals as $node) {
            if ($this->classifyTotalNode($node, $aliases) === 'subtotal_no_vat') {
                $val = EstimateBcMath::parse($node->value);
                if ($val !== null) {
                    return EstimateBcMath::roundMoney($val);
                }
            }
        }

        $sum = '0.00';
        $hasItems = false;
        foreach ($estimate->rows as $row) {
            if ($row->rowType === RowType::Item && $row->totalPriceCurr !== null) {
                $val = EstimateBcMath::parse($row->totalPriceCurr);
                if ($val !== null) {
                    $sum = EstimateBcMath::add($sum, EstimateBcMath::roundMoney($val), 2);
                    $hasItems = true;
                }
            }
        }

        return $hasItems ? $sum : EstimateBcMath::parse($estimate->totalAmount);
    }

    /**
     * Computes KS-3 reporting period (col 6) FIRST from summary rows / KS-3 rows before footer fallback.
     *
     * @param  list<VerifiableRow>  $ks3Rows
     * @param  array<string, list<string>>  $aliases
     * @return numeric-string|null
     */
    private function resolveKs3ReportingPeriodTotal(VerifiableEstimate $estimate, array $ks3Rows, array $aliases): ?string
    {
        $summaryRows = array_values(array_filter(
            $ks3Rows,
            static fn (VerifiableRow $r): bool => $r->rowType === RowType::SummaryRow && $r->ks3ReportingPeriod !== null,
        ));
        $sourceRows = $summaryRows !== [] ? $summaryRows : $ks3Rows;

        if (count($sourceRows) === 1 && $sourceRows[0]->ks3ReportingPeriod !== null) {
            $val = EstimateBcMath::parse($sourceRows[0]->ks3ReportingPeriod);

            return $val !== null ? EstimateBcMath::roundMoney($val) : null;
        }

        $sum = '0.00';
        $hasAny = false;
        foreach ($sourceRows as $row) {
            $val = EstimateBcMath::parse($row->ks3ReportingPeriod);
            if ($val !== null) {
                $sum = EstimateBcMath::add($sum, EstimateBcMath::roundMoney($val), 2);
                $hasAny = true;
            }
        }

        if ($hasAny) {
            return $sum;
        }

        return $this->resolveKs3FooterSubtotalNoVat($estimate, $aliases);
    }

    /**
     * @param  array<string, list<string>>  $aliases
     * @return numeric-string|null
     */
    private function resolveKs3FooterSubtotalNoVat(VerifiableEstimate $estimate, array $aliases): ?string
    {
        foreach ($estimate->totals as $node) {
            if ($this->classifyTotalNode($node, $aliases) === 'subtotal_no_vat') {
                $val = EstimateBcMath::parse($node->value);
                if ($val !== null) {
                    return EstimateBcMath::roundMoney($val);
                }
            }
        }

        return null;
    }

    /**
     * @param  array{integer: int, two_decimals: int, unrounded: int}  $hits
     */
    private function resolveDominantNrSpMode(array $hits, string $configuredMode): ?string
    {
        if ($configuredMode !== 'auto') {
            return $configuredMode;
        }

        $max = max($hits);
        if ($max === 0) {
            return null;
        }

        // Prefer two_decimals -> integer -> unrounded on ties (most specific 421/пр / software convention).
        foreach (['two_decimals', 'integer', 'unrounded'] as $candidate) {
            if ($hits[$candidate] === $max) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<string>  $notes
     */
    private function recordDiagnostic(array &$diagnostics, array &$notes, VerificationDiagnostic $diagnostic): void
    {
        $diagnostics[] = $diagnostic;
        $notes[] = $diagnostic->message;
    }

    /**
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     */
    private function addRowIssue(
        array &$rowReasons,
        array &$rowNotes,
        int $rowIndex,
        RowQualityReason $reason,
        string $note,
    ): void {
        $rowReasons[$rowIndex][] = $reason;
        $rowNotes[$rowIndex][] = $note;
    }

    /**
     * @return array{
     *     line_rounding_tolerance_rub: numeric-string,
     *     line_rounding_tolerance_pct: numeric-string,
     *     section_tolerance_pct: numeric-string,
     *     legacy_whole_ruble_mode: bool,
     *     nr_sp_rate_rounding_mode: string,
     *     usn_compensation_nr_share: numeric-string,
     *     usn_compensation_sp_share: numeric-string,
     *     usn_input_vat_rate: numeric-string,
     *     override_coeff_tol_rub: ?numeric-string,
     *     override_section_tol_rub: ?numeric-string,
     * }
     */
    private function resolveConfig(VerificationContext $ctx): array
    {
        $rawSettings = $this->readSettingsSnapshot();

        $lineTolRub = EstimateBcMath::parse($ctx->overrideLineToleranceRub)
            ?? EstimateBcMath::parse($rawSettings['line_rounding_tolerance_rub'])
            ?? '0.02';

        $lineTolPct = $ctx->overrideLineToleranceRub !== null
            ? '0'
            : (EstimateBcMath::fromScalar($rawSettings['line_rounding_tolerance_pct']) ?? '0.001');

        $sectionTolPct = EstimateBcMath::fromScalar($rawSettings['section_tolerance_pct']) ?? '0.0005';

        $nrShare = EstimateBcMath::parse($rawSettings['usn_compensation_nr_share']) ?? '0.1712';
        $spShare = EstimateBcMath::parse($rawSettings['usn_compensation_sp_share']) ?? '0.15';
        $usnInputVat = EstimateBcMath::parse($rawSettings['usn_input_vat_rate']) ?? '0.22';

        return [
            'line_rounding_tolerance_rub' => $lineTolRub,
            'line_rounding_tolerance_pct' => $lineTolPct,
            'section_tolerance_pct' => $sectionTolPct,
            'legacy_whole_ruble_mode' => $rawSettings['legacy_whole_ruble_mode'],
            'nr_sp_rate_rounding_mode' => $rawSettings['nr_sp_rate_rounding_mode'],
            'usn_compensation_nr_share' => $nrShare,
            'usn_compensation_sp_share' => $spShare,
            'usn_input_vat_rate' => $usnInputVat,
            'override_coeff_tol_rub' => EstimateBcMath::parse($ctx->overrideCoefficientToleranceRub),
            'override_section_tol_rub' => EstimateBcMath::parse($ctx->overrideSectionToleranceRub),
        ];
    }

    /**
     * @return array{
     *     line_rounding_tolerance_rub: ?string,
     *     line_rounding_tolerance_pct: ?float,
     *     section_tolerance_pct: ?float,
     *     legacy_whole_ruble_mode: bool,
     *     nr_sp_rate_rounding_mode: string,
     *     usn_compensation_nr_share: ?string,
     *     usn_compensation_sp_share: ?string,
     *     usn_input_vat_rate: ?string,
     * }
     */
    private function readSettingsSnapshot(): array
    {
        $defaults = [
            'line_rounding_tolerance_rub' => null,
            'line_rounding_tolerance_pct' => null,
            'section_tolerance_pct' => null,
            'legacy_whole_ruble_mode' => false,
            'nr_sp_rate_rounding_mode' => 'auto',
            'usn_compensation_nr_share' => null,
            'usn_compensation_sp_share' => null,
            'usn_input_vat_rate' => null,
        ];

        $settings = $this->settings;
        if ($settings === null && function_exists('app')) {
            try {
                $settings = app(EstimateParsingSettings::class);
            } catch (Throwable) {
                return $defaults;
            }
        }

        if ($settings === null) {
            return $defaults;
        }

        try {
            $data = $settings->toArray();

            return [
                'line_rounding_tolerance_rub' => is_string($data['line_rounding_tolerance_rub'] ?? null) ? $data['line_rounding_tolerance_rub'] : null,
                'line_rounding_tolerance_pct' => is_float($data['line_rounding_tolerance_pct'] ?? null) ? $data['line_rounding_tolerance_pct'] : (is_int($data['line_rounding_tolerance_pct'] ?? null) ? (float) $data['line_rounding_tolerance_pct'] : null),
                'section_tolerance_pct' => is_float($data['section_tolerance_pct'] ?? null) ? $data['section_tolerance_pct'] : (is_int($data['section_tolerance_pct'] ?? null) ? (float) $data['section_tolerance_pct'] : null),
                'legacy_whole_ruble_mode' => (bool) ($data['legacy_whole_ruble_mode'] ?? false),
                'nr_sp_rate_rounding_mode' => is_string($data['nr_sp_rate_rounding_mode'] ?? null) ? $data['nr_sp_rate_rounding_mode'] : 'auto',
                'usn_compensation_nr_share' => is_string($data['usn_compensation_nr_share'] ?? null) ? $data['usn_compensation_nr_share'] : null,
                'usn_compensation_sp_share' => is_string($data['usn_compensation_sp_share'] ?? null) ? $data['usn_compensation_sp_share'] : null,
                'usn_input_vat_rate' => is_string($data['usn_input_vat_rate'] ?? null) ? $data['usn_input_vat_rate'] : null,
            ];
        } catch (Throwable) {
            return $defaults;
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function resolveTotalLabelAliases(): array
    {
        $repo = $this->dictionaries;
        if ($repo === null && function_exists('app')) {
            try {
                $repo = app(ParsingDictionaryRepository::class);
            } catch (Throwable) {
                $repo = null;
            }
        }

        if ($repo !== null) {
            try {
                $fromDb = $repo->aliasesMap('estimate_total_labels');
                if ($fromDb !== []) {
                    return array_merge(self::DEFAULT_TOTAL_LABEL_ALIASES, $fromDb);
                }
            } catch (Throwable) {
                // Pure unit-test context without DB/Redis falls back cleanly to canonical defaults.
            }
        }

        return self::DEFAULT_TOTAL_LABEL_ALIASES;
    }

    /**
     * Prevents false `Valid` verdicts when a non-VOR document has item rows with zero populated prices.
     *
     * @param  list<VerifiableRow>  $rows
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<string>  $notes
     */
    private function checkMissingPricesInItems(
        array $rows,
        ?EstimateType $estimateType,
        bool $isKs3,
        bool $checkRequiredFields,
        array &$diagnostics,
        array &$notes,
    ): void {
        if ($estimateType === EstimateType::BillOfQuantities || $estimateType === EstimateType::DefectList) {
            return;
        }

        if ($estimateType === null && $checkRequiredFields) {
            return;
        }

        $itemRows = [];
        foreach ($rows as $row) {
            if ($row->rowType === RowType::Item) {
                $itemRows[] = $row;
            }
        }

        if ($itemRows === []) {
            return;
        }

        $hasAnyComponentCost = false;
        foreach ($itemRows as $row) {
            if (self::hasNonEmptyPrice($row->unitPriceCurr)
                || self::hasNonEmptyPrice($row->unitPriceBase)
                || self::hasNonEmptyPrice($row->totalPriceCurr)
                || self::hasNonEmptyPrice($row->totalPriceBase)
                || ($isKs3 && (
                    self::hasNonEmptyPrice($row->ks3SinceStart)
                    || self::hasNonEmptyPrice($row->ks3SinceYearStart)
                    || self::hasNonEmptyPrice($row->ks3ReportingPeriod)
                ))
            ) {
                return;
            }

            if ($estimateType === null && (
                self::hasNonEmptyPrice($row->fotCurr)
                || self::hasNonEmptyPrice($row->directCostsCurr)
                || self::hasNonEmptyPrice($row->nrAmount)
                || self::hasNonEmptyPrice($row->spAmount)
                || self::hasNonEmptyPrice($row->ozpCurr)
                || self::hasNonEmptyPrice($row->zpmCurr)
                || self::hasNonEmptyPrice($row->emCurr)
                || self::hasNonEmptyPrice($row->matCurr)
            )) {
                $hasAnyComponentCost = true;
            }
        }

        if ($estimateType === null && $hasAnyComponentCost) {
            return;
        }

        $itemCount = count($itemRows);
        $this->recordDiagnostic(
            diagnostics: $diagnostics,
            notes: $notes,
            diagnostic: new VerificationDiagnostic(
                code: 'missing_prices',
                level: 1,
                severity: 'warning',
                message: "В документе найдено позиций: {$itemCount}, но ни у одной позиции не заполнена цена.",
                nonReaskable: true,
            ),
        );
    }

    private static function hasNonEmptyPrice(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }

    /**
     * Фиксирует строки с модельным маркером `quality.reason = 'unreadable'` как ненадёжные (`Suspicious`),
     * чтобы документ с нечитаемыми полями никогда не получал тихий статус `Valid`.
     *
     * @param  list<VerifiableRow>  $rows
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<int>  $anomalousRowIndexes
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     * @param  list<string>  $notes
     */
    private function checkModelQualityMarkings(
        array $rows,
        array &$diagnostics,
        array &$anomalousRowIndexes,
        array &$rowReasons,
        array &$rowNotes,
        array &$notes,
    ): void {
        $markedRows = [];
        foreach ($rows as $row) {
            if ($row->modelQuality === null) {
                continue;
            }
            $reason = RowQualityReason::tryFrom($row->modelQuality['reason']) ?? RowQualityReason::Unreadable;
            $fields = array_values(array_filter(
                $row->modelQuality['fields'],
                static fn (string $f): bool => trim($f) !== '',
            ));
            $fieldsText = $fields !== [] ? implode(', ', $fields) : 'отдельные поля';
            $this->addRowIssue($rowReasons, $rowNotes, $row->rowIndex, $reason, "не удалось надёжно прочитать: {$fieldsText}");
            $anomalousRowIndexes[] = $row->rowIndex;
            $markedRows[] = $row->rowIndex;
        }

        if ($markedRows === []) {
            return;
        }

        $count = count($markedRows);
        $this->recordDiagnostic(
            diagnostics: $diagnostics,
            notes: $notes,
            diagnostic: new VerificationDiagnostic(
                code: 'model_unreadable_fields',
                level: 1,
                severity: 'warning',
                message: "Модель отметила нечитаемые/сомнительные поля в {$count} строк(ах); требуется проверка.",
                nonReaskable: true,
                context: ['rows' => $markedRows],
            ),
        );
    }
}
