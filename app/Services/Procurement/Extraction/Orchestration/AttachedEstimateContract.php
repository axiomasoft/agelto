<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Infrastructure\Eloquent\Prompt;
use ControLlm\Infrastructure\Repositories\PromptReadRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/**
 * @phpstan-type AttachedPassport array{
 *     estimate_type: ?string, reference: ?string, target: ?string,
 *     form_variant: ?string, calc_method: ?string, tax_regime: ?string,
 *     vat_rate: ?string, input_vat_compensation_amount: ?string,
 *     base_year: int|float|null, price_level: ?string, regulatory_base: ?string, regulatory_amendments: ?string,
 *     frsn_date: ?string, index_letter: ?string, estimate_guid: ?string,
 *     object_name: ?string, address: ?string, software: ?string,
 *     document_number: ?string, document_date: ?string, period_start: ?string, period_end: ?string,
 *     contract_number: ?string, contract_date: ?string,
 *     labor_hours_workers: ?string, labor_hours_machinists: ?string,
 *     unit_scale_rub: int|float, rows_expected: int|float|null
 * }
 * @phpstan-type AttachedResource array{
 *     resource_type: string, name: string, code?: ?string, unit?: ?string, quantity?: ?string,
 *     is_deductible?: bool, price_base?: ?string, price_curr?: ?string,
 *     index_code?: ?string, index_value?: ?string, transport_cost?: ?string, zsr_cost?: ?string
 * }
 * @phpstan-type AttachedModifier array{code: ?string, value: string, kind: ?string}
 * @phpstan-type AttachedEquipmentCosts array{transport_cost: ?string, zsr_cost: ?string}
 * @phpstan-type AttachedKs3Amounts array{since_start: ?string, since_year_start: ?string, reporting_period: ?string}
 * @phpstan-type AttachedQuality array{reason: string, fields: list<string>}
 * @phpstan-type AttachedRow array{
 *     row_index: int|float, row_type: string, name: string, source_location: string,
 *     code?: ?string, unit?: ?string, quantity?: ?string, is_deductible?: bool,
 *     unit_price_base?: ?string, unit_price_curr?: ?string,
 *     index_code?: ?string, index_value?: ?string,
 *     total_price_base?: ?string, total_price_curr?: ?string,
 *     fot_curr?: ?string,
 *     nr_rate_base?: ?string, nr_coeff?: ?string, nr_rate_applied?: ?string, nr_amount?: ?string, nr_table_item?: int|float|null,
 *     sp_rate_base?: ?string, sp_coeff?: ?string, sp_rate_applied?: ?string, sp_amount?: ?string,
 *     source_position_number?: ?string, work_type_name?: ?string,
 *     vor_formula?: ?string, quantity_formula?: ?string, vor_project_link?: ?string,
 *     equipment_costs?: ?AttachedEquipmentCosts, modifiers?: list<AttachedModifier>,
 *     ks3_amounts?: ?AttachedKs3Amounts, quality?: ?AttachedQuality,
 *     resources?: list<AttachedResource>
 * }
 * @phpstan-type AttachedTotal array{
 *     node_id: string, parent_id: ?string, label: string, value: ?string, source_location: string,
 *     kind?: ?string, rate?: ?string, chapter_number?: int|float|null
 * }
 * @phpstan-type AttachedEstimate array{
 *     ordinal: int|float, currency: string, estimate_number?: ?string, source_sheet_name?: ?string,
 *     source_row_start?: int|float|null, source_row_end?: int|float|null,
 *     source_page_start?: int|float|null, source_page_end?: int|float|null,
 *     total_amount?: ?string, passport?: AttachedPassport,
 *     rows: list<AttachedRow>, totals: list<AttachedTotal>
 * }
 * @phpstan-type AttachedResult array{estimates: non-empty-list<AttachedEstimate>}
 */
final class AttachedEstimateContract
{
    public const string ANALYZER_VERSION = 'attached-estimate/1';

    public const string COVERAGE_NOTE = 'Полнота покрытия не подтверждена независимым манифестом';

    private static ?CanonicalSchemaValidator $sharedValidator = null;

    private static ?CanonicalSchema $cachedSchema = null;

    public function __construct(private readonly ?CanonicalSchemaValidator $validator = null) {}

    private static function sharedValidator(): CanonicalSchemaValidator
    {
        return self::$sharedValidator ??= new CanonicalSchemaValidator;
    }

    /** @var list<string> */
    private const array ISO_4217_CURRENCIES = [
        'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN',
        'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF', 'BMD', 'BND', 'BOB', 'BOV',
        'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHE', 'CHF',
        'CHW', 'CLF', 'CLP', 'CNY', 'COP', 'COU', 'CRC', 'CUP', 'CVE', 'CZK',
        'DJF', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD', 'FKP',
        'GBP', 'GEL', 'GHS', 'GIP', 'GMD', 'GNF', 'GTQ', 'GYD', 'HKD', 'HNL',
        'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'IRR', 'ISK', 'JMD', 'JOD',
        'JPY', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KRW', 'KWD', 'KYD', 'KZT',
        'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'LYD', 'MAD', 'MDL', 'MGA', 'MKD',
        'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK', 'MXN', 'MXV', 'MYR',
        'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'OMR', 'PAB', 'PEN',
        'PGK', 'PHP', 'PKR', 'PLN', 'PYG', 'QAR', 'RON', 'RSD', 'RUB', 'RWF',
        'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE', 'SOS', 'SRD',
        'SSP', 'STN', 'SVC', 'SYP', 'SZL', 'THB', 'TJS', 'TMT', 'TND', 'TOP',
        'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'USD', 'USN', 'UYI', 'UYU',
        'UYW', 'UZS', 'VED', 'VES', 'VND', 'VUV', 'WST', 'XAF', 'XAG', 'XAU',
        'XBA', 'XBB', 'XBC', 'XBD', 'XCD', 'XCG', 'XDR', 'XOF', 'XPD', 'XPF',
        'XPT', 'XSU', 'XUA', 'YER', 'ZAR', 'ZMW', 'ZWG', 'ZWL',
    ];

    public static function schema(): CanonicalSchema
    {
        if (self::$cachedSchema !== null) {
            return self::$cachedSchema;
        }

        $definition = CanonicalJson::decodeObject(File::get(resource_path('ai/schemas/agelto_attached_estimate_result.v2.schema.json')));
        unset($definition->{'$id'});
        $schema = new CanonicalSchema($definition);
        self::sharedValidator()->assertSchema($schema);

        return self::$cachedSchema = $schema;
    }

    /** @return array{attached_schema:string,attached_system:string,attached_user:string,rules_hash:string} */
    public static function snapshot(
        ?PromptComposer $prompts = null,
        ?PromptReadRepository $promptRead = null,
        ?PromptScopeRegistry $scopes = null,
    ): array {
        $schema = self::schema();
        $prompts ??= app(PromptComposer::class);
        $promptRead ??= app(PromptReadRepository::class);
        $scopes ??= app(PromptScopeRegistry::class);
        $step = $scopes->promptStepFor(AiDocumentType::Estimate, 'extraction:attached_full');
        $resolvedPrompts = $promptRead->activeForSteps($step->compositionChain(), $step->documentTypeScope());
        $composed = $prompts->compose(
            $step,
            resolvedPrompts: $resolvedPrompts,
        );
        if ($composed->systemPart === '') {
            throw new \LogicException('Missing canonical analysis prompt for step extraction:attached_full.');
        }

        return [
            'attached_schema' => $schema->json,
            'attached_system' => $composed->systemPart,
            'attached_user' => self::resolveAttachedUserInstruction($resolvedPrompts, $step),
            'rules_hash' => $composed->rulesHash,
        ];
    }

    public static function resolveAttachedUserInstructionWithCandidate(
        PromptStep $step,
        ?Prompt $candidatePrompt = null,
        ?PromptReadRepository $promptRead = null,
    ): ?string {
        $promptRead ??= app(PromptReadRepository::class);
        $chain = $step->compositionChain();
        $scope = $step->documentTypeScope();
        $prompts = $promptRead->activeForSteps($chain, $scope);

        if ($candidatePrompt !== null) {
            $candidateId = $candidatePrompt->getKey();
            $prompts = $prompts
                ->reject(static fn (Prompt $prompt): bool => $candidateId !== null && $prompt->getKey() === $candidateId)
                ->push($candidatePrompt);
            $prompts = $promptRead->resolveFromCollection($prompts, $chain, $scope, $candidatePrompt);
        }

        $stepPrompt = $prompts->firstWhere('key', $step->value);
        if ($stepPrompt === null || trim($stepPrompt->content) === '') {
            return null;
        }

        return self::extractAttachedUserInstruction($stepPrompt->content);
    }

    /** @param Collection<int, Prompt> $resolvedPrompts */
    private static function resolveAttachedUserInstruction(Collection $resolvedPrompts, PromptStep $step): string
    {
        $stepPrompt = $resolvedPrompts->firstWhere('key', $step->value);

        if ($stepPrompt === null || trim($stepPrompt->content) === '') {
            throw new \LogicException('Missing canonical user instruction prompt for step extraction:attached_full.');
        }

        return self::extractAttachedUserInstruction($stepPrompt->content);
    }

    private static function extractAttachedUserInstruction(string $content): string
    {
        if (preg_match('/^##\s+Инструкция\s+для\s+user-сообщения\b[^\n]*\R+(.+?)(?=\R+##\s+|\z)/msu', $content, $matches) === 1
            && trim($matches[1]) !== '') {
            return trim($matches[1]);
        }

        return trim($content);
    }

    /**
     * @return AttachedResult
     *
     * @throws \InvalidArgumentException
     */
    public function validate(
        string $raw,
        CanonicalSchema $schema,
        ?ExtractionArithmeticPolicy $arithmetic = null,
        bool $validateWholeEstimateTotals = true,
    ): array {
        $normalizedRaw = WireToCanonicalHydrator::hydrateRawJsonIfCompact($raw);
        if (! ($this->validator ?? self::sharedValidator())->validate($normalizedRaw, $schema, CanonicalSchemaValidator::ATTACHED_MAX_BYTES)->valid()) {
            throw new \InvalidArgumentException('Структура ответа не соответствует схеме сметы.');
        }
        $decoded = CanonicalJson::decodeAssocObject($normalizedRaw);

        return $this->validateDecodedPayload(
            $decoded,
            $arithmetic,
            validateWholeEstimateTotals: $validateWholeEstimateTotals,
            requireNonEmptyRows: true,
        );
    }

    /**
     * Validates schema, storable strings, ranges, decimal precisions (including 421/пр 7 digits),
     * and totals tree WITHOUT rejecting on arithmetic discrepancies (used when ReaskPolicy handles repairs).
     *
     * @return ($allowEmpty is true ? array{estimates: list<AttachedEstimate>} : AttachedResult)
     *
     * @throws \InvalidArgumentException
     */
    public function validateStructure(
        string $raw,
        CanonicalSchema $schema,
        bool $allowEmpty = false,
        bool $requireNonEmptyRows = false,
    ): array {
        $normalizedRaw = WireToCanonicalHydrator::hydrateRawJsonIfCompact($raw);
        if (! ($this->validator ?? self::sharedValidator())->validate($normalizedRaw, $schema, CanonicalSchemaValidator::ATTACHED_MAX_BYTES)->valid()) {
            throw new \InvalidArgumentException('Структура ответа не соответствует схеме сметы.');
        }
        $decoded = CanonicalJson::decodeAssocObject($normalizedRaw);

        return $this->validateDecodedPayload(
            $decoded,
            validateArithmetic: false,
            allowEmpty: $allowEmpty,
            requireNonEmptyRows: $requireNonEmptyRows,
        );
    }

    /**
     * Validates a locally produced (e.g. Track 2a HybridExcelTrack) payload against
     * the pinned JSON Schema without the 1 MiB remote provider HTTP response-size cap.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $anomalousRowLocations  Source locations of in-threshold (`<= 5%`) diagnostic rows
     * @return AttachedResult
     */
    public function validateLocalPayload(
        array $payload,
        CanonicalSchema $schema,
        ?ExtractionArithmeticPolicy $arithmetic = null,
        array $anomalousRowLocations = [],
    ): array {
        $encoded = CanonicalJson::encode($payload);
        if (! ($this->validator ?? self::sharedValidator())->validateLocal($encoded, $schema)->valid()) {
            throw new \InvalidArgumentException('Структура ответа не соответствует схеме сметы.');
        }

        return $this->validateDecodedPayload($payload, $arithmetic, $anomalousRowLocations, requireNonEmptyRows: true);
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<string>  $anomalousRowLocations
     * @return ($allowEmpty is true ? array{estimates: list<AttachedEstimate>} : AttachedResult)
     */
    private function validateDecodedPayload(
        array $decoded,
        ?ExtractionArithmeticPolicy $arithmetic = null,
        array $anomalousRowLocations = [],
        bool $validateWholeEstimateTotals = true,
        bool $validateArithmetic = true,
        bool $allowEmpty = false,
        bool $requireNonEmptyRows = false,
    ): array {
        $this->assertStorableStrings($decoded);
        if (! isset($decoded['estimates']) || ! is_array($decoded['estimates'])) {
            throw new \InvalidArgumentException('Список смет не может быть пустым.');
        }
        if ($decoded['estimates'] === []) {
            if ($allowEmpty) {
                return ['estimates' => []];
            }

            throw new \InvalidArgumentException('Список смет не может быть пустым.');
        }
        /** @var AttachedResult $data Validated against the pinned attached estimate schema above. */
        $data = $decoded;
        $ordinals = [];
        $hasNonEmptyEstimate = false;
        foreach ($data['estimates'] as &$estimate) {
            $ordinal = $estimate['ordinal'];
            if (! is_int($ordinal) || $ordinal < 1 || $ordinal > 32_767 || isset($ordinals[$ordinal])) {
                throw new \InvalidArgumentException('Некорректный порядковый номер сметы.');
            }
            $ordinals[$ordinal] = true;
            if (preg_match('/^[A-Z]{3}$/D', $estimate['currency']) !== 1
                || ! in_array($estimate['currency'], self::ISO_4217_CURRENCIES, true)) {
                throw new \InvalidArgumentException('Некорректный код валюты ISO 4217.');
            }
            $rowStart = $estimate['source_row_start'] ?? null;
            $rowEnd = $estimate['source_row_end'] ?? null;
            if (($rowStart !== null && (! is_int($rowStart) || $rowStart < 1 || $rowStart > 2_147_483_647))
                || ($rowEnd !== null && (! is_int($rowEnd) || $rowEnd < 1 || $rowEnd > 2_147_483_647))
                || ($rowStart !== null && $rowEnd !== null && $rowEnd < $rowStart)) {
                throw new \InvalidArgumentException('Некорректный диапазон строк.');
            }
            $first = $estimate['source_page_start'] ?? null;
            $last = $estimate['source_page_end'] ?? null;
            if (($first !== null && (! is_int($first) || $first < 1 || $first > 32_767))
                || ($last !== null && (! is_int($last) || $last < 1 || $last > 32_767))
                || ($first !== null && $last !== null && $last < $first)) {
                throw new \InvalidArgumentException('Некорректный диапазон страниц.');
            }
            $this->decimal($estimate['total_amount'] ?? null, 2);
            if (isset($estimate['passport'])) {
                $this->validatePassport($estimate['passport']);
            }
            usort($estimate['rows'], static fn ($a, $b): int => $a['row_index'] <=> $b['row_index']);
            $previous = 0;
            foreach ($estimate['rows'] as $row) {
                $index = $row['row_index'];
                if (! is_int($index) || $index < 1 || $index > 2_147_483_647 || $index === $previous || trim($row['source_location']) === '' || trim($row['name']) === ''
                    || (in_array($row['row_type'], ['section_header', 'subsection_header'], true) && ($row['resources'] ?? []) !== [])) {
                    throw new \InvalidArgumentException('Некорректная строка сметы.');
                }
                $previous = $index;
                $this->decimal($row['quantity'] ?? null, 7);
                foreach (['unit_price_base', 'unit_price_curr'] as $field) {
                    $this->decimal($row[$field] ?? null, 6);
                }
                foreach (['total_price_base', 'total_price_curr', 'fot_curr', 'nr_amount', 'sp_amount'] as $field) {
                    $this->decimal($row[$field] ?? null, 2);
                }
                foreach (['nr_rate_base', 'nr_rate_applied', 'sp_rate_base', 'sp_rate_applied'] as $rateField) {
                    $this->decimal($row[$rateField] ?? null, 2, maxIntegerDigits: 12);
                }
                foreach (['nr_coeff', 'sp_coeff'] as $coeffField) {
                    $this->decimal($row[$coeffField] ?? null, 7);
                }
                if (isset($row['nr_table_item']) && (! is_int($row['nr_table_item']) || $row['nr_table_item'] < 1)) {
                    throw new \InvalidArgumentException('Некорректный пункт таблицы НР.');
                }
                $this->decimal($row['index_value'] ?? null, 7);
                if (isset($row['equipment_costs'])) {
                    $this->decimal($row['equipment_costs']['transport_cost'], 4);
                    $this->decimal($row['equipment_costs']['zsr_cost'], 4);
                }
                foreach ($row['modifiers'] ?? [] as $modifier) {
                    $modVal = $modifier['value'];
                    if (preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $modVal) === 1) {
                        $this->decimal($modVal, 7);
                    }
                }
                if (isset($row['ks3_amounts'])) {
                    $this->decimal($row['ks3_amounts']['since_start'], 2);
                    $this->decimal($row['ks3_amounts']['since_year_start'], 2);
                    $this->decimal($row['ks3_amounts']['reporting_period'], 2);
                }
                if (isset($row['quality'])) {
                    if ($row['quality']['fields'] === []) {
                        throw new \InvalidArgumentException('Список нечитаемых полей не может быть пустым.');
                    }
                    foreach ($row['quality']['fields'] as $qualityField) {
                        if (trim($qualityField) === '') {
                            throw new \InvalidArgumentException('Имя нечитаемого поля не может быть пустым.');
                        }
                    }
                }
                foreach ($row['resources'] ?? [] as $resource) {
                    if (trim($resource['name']) === '') {
                        throw new \InvalidArgumentException('Пустое имя ресурса.');
                    }
                    $this->decimal($resource['quantity'] ?? null, 7);
                    $this->decimal($resource['price_base'] ?? null, 6);
                    $this->decimal($resource['price_curr'] ?? null, 6);
                    $this->decimal($resource['index_value'] ?? null, 7);
                    $this->decimal($resource['transport_cost'] ?? null, 4);
                    $this->decimal($resource['zsr_cost'] ?? null, 4);
                }
            }
            $this->validateTotals($estimate['totals']);
            if ($requireNonEmptyRows && ! $allowEmpty) {
                if ($estimate['rows'] === []) {
                    throw new \InvalidArgumentException('Смета должна содержать хотя бы одну строку.');
                }
                if ($validateWholeEstimateTotals && self::itemCount($estimate) === 0) {
                    throw new \InvalidArgumentException('В смете нет ни одной позиции.');
                }
            }
            $totalAmount = $estimate['total_amount'] ?? null;
            if ($estimate['rows'] !== [] || $estimate['totals'] !== [] || (is_string($totalAmount) && trim($totalAmount) !== '')) {
                $hasNonEmptyEstimate = true;
            }
            if ($validateArithmetic) {
                $this->validateArithmetic(
                    $estimate,
                    $arithmetic,
                    $anomalousRowLocations,
                    validateWholeEstimateTotals: $validateWholeEstimateTotals,
                );
            }
        }
        unset($estimate);

        if ($validateWholeEstimateTotals && ! $allowEmpty && ! $hasNonEmptyEstimate) {
            throw new \InvalidArgumentException('Пустой результат разбора сметы: отсутствуют строки, итоги и общая сумма.');
        }

        return $data;
    }

    /**
     * Число кандидатов из prepare — нижняя граница для проверки потерь.
     * Модель может занизить rows_expected или ограничить диапазон первыми строками.
     *
     * @param  AttachedResult  $payload
     * @param  array<array-key, mixed>  $meta
     * @return AttachedResult
     */
    public static function withSourceRowCounts(array $payload, array $meta): array
    {
        $manifest = $meta['workbook_manifest'] ?? null;
        $candidates = is_array($manifest) ? ($manifest['candidate_row_candidates'] ?? null) : null;
        $sheets = is_array($candidates) ? ($candidates['sheets'] ?? null) : null;
        $bySheet = [];
        foreach (is_array($sheets) ? $sheets : [] as $sheet) {
            if (is_array($sheet) && is_string($sheet['sheet'] ?? null)) {
                $bySheet[$sheet['sheet']] = $sheet;
            }
        }

        $single = count($payload['estimates']) === 1;
        $sheetUses = array_count_values(array_filter(array_column($payload['estimates'], 'source_sheet_name'), 'is_string'));
        foreach ($payload['estimates'] as $index => $estimate) {
            if (! isset($estimate['passport'])) {
                continue;
            }

            $name = $estimate['source_sheet_name'] ?? '';
            $sheet = $bySheet[$name] ?? null;
            $expected = $sheet['candidate_rows'] ?? null;
            if (($sheetUses[$name] ?? 0) > 1) {
                // Несколько смет на листе: не приписываем каждой весь лист.
                $rows = $sheet['excel_rows'] ?? null;
                $start = $estimate['source_row_start'] ?? null;
                $end = $estimate['source_row_end'] ?? null;
                $expected = is_array($rows) && is_int($start) && is_int($end)
                    ? count(array_filter($rows, static fn (mixed $r): bool => is_int($r) && $r >= $start && $r <= $end))
                    : null;
            } elseif ($single && $expected === null) {
                $expected = is_array($candidates) ? ($candidates['total_candidate_rows'] ?? null) : null;
            }
            if ($single && is_int($meta['rows_expected'] ?? null)) {
                $expected = max($meta['rows_expected'], is_int($expected) ? $expected : 0);
            }
            if (! is_int($expected) || $expected <= ($estimate['passport']['rows_expected'] ?? 0) || $expected > 2_147_483_647) {
                continue;
            }

            if ($expected > self::itemCount($estimate)) {
                $estimate['passport']['rows_expected'] = $expected;
                $payload['estimates'][$index] = $estimate;
            }
        }

        return $payload;
    }

    /** @param AttachedEstimate $estimate */
    private static function itemCount(array $estimate): int
    {
        $ks3 = ($estimate['passport']['estimate_type'] ?? null) === 'ks3';

        return count(array_filter($estimate['rows'], static fn (array $row): bool => $row['row_type'] === 'item'
            || ($ks3 && $row['row_type'] === 'summary_row')));
    }

    /** @param AttachedEstimate $estimate */
    public function validateEstimateTotals(
        array $estimate,
        ?ExtractionArithmeticPolicy $arithmetic = null,
        bool $validateArithmetic = true,
    ): void {
        $this->validateTotals($estimate['totals']);
        if ($validateArithmetic) {
            $this->validateArithmetic(
                $estimate,
                $arithmetic,
                validateWholeEstimateTotals: true,
            );
        }
    }

    /**
     * @param  AttachedEstimate  $estimate
     */
    public function verifyEstimate(
        array $estimate,
        ?ExtractionArithmeticPolicy $arithmetic = null,
        ?VerificationContext $context = null,
        ?string $analysisTrack = null,
    ): VerificationResult {
        $ctx = $context ?? ($arithmetic !== null
            ? new VerificationContext(
                overrideLineToleranceRub: $arithmetic->roundingTolerance,
                overrideCoefficientToleranceRub: $arithmetic->coefficientTolerance,
            )
            : new VerificationContext);

        return (new EstimateArithmeticVerifier)->verifyAttached($estimate, $ctx, $analysisTrack);
    }

    /** @param AttachedPassport $passport */
    private function validatePassport(array $passport): void
    {
        $unitScale = $passport['unit_scale_rub'];
        if (! is_int($unitScale) || ! in_array($unitScale, [1, 1000], true)) {
            throw new \InvalidArgumentException('Масштаб рублей должен быть 1 или 1000.');
        }
        $baseYear = $passport['base_year'];
        if ($baseYear !== null && (! is_int($baseYear) || $baseYear < 1900 || $baseYear > 2100)) {
            throw new \InvalidArgumentException('Некорректный базовый год цен.');
        }
        $rowsExpected = $passport['rows_expected'];
        if ($rowsExpected !== null && (! is_int($rowsExpected) || $rowsExpected < 0 || $rowsExpected > 2_147_483_647)) {
            throw new \InvalidArgumentException('Некорректное ожидаемое количество строк.');
        }
        $vatRate = $passport['vat_rate'];
        if ($vatRate !== null) {
            $this->decimal($vatRate, 2);
            if (! is_numeric($vatRate) || bccomp($vatRate, '0', 2) < 0 || bccomp($vatRate, '100', 2) > 0) {
                throw new \InvalidArgumentException('Ставка НДС должна быть в диапазоне 0..100.');
            }
        }
        $this->decimal($passport['input_vat_compensation_amount'], 2);
        $this->decimal($passport['labor_hours_workers'], 6);
        $this->decimal($passport['labor_hours_machinists'], 6);
        foreach (['frsn_date', 'document_date', 'period_start', 'period_end', 'contract_date'] as $dateField) {
            $dateValue = $passport[$dateField];
            if ($dateValue !== null) {
                $this->assertIsoDate($dateValue);
            }
        }
    }

    private function assertIsoDate(string $value): void
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('Дата паспорта должна быть в формате YYYY-MM-DD.');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException('Некорректная календарная дата в паспорте.');
        }
    }

    /**
     * Делегирует полную 4-уровневую арифметическую проверку единому `EstimateArithmeticVerifier::verifyAttached()`.
     * Никогда не пропускает ВОР и Уровни 2–4.
     *
     * @param  AttachedEstimate  $estimate
     * @param  list<string>  $anomalousRowLocations
     */
    private function validateArithmetic(
        array $estimate,
        ?ExtractionArithmeticPolicy $arithmetic,
        array $anomalousRowLocations = [],
        bool $validateWholeEstimateTotals = true,
    ): void {
        $result = $this->verifyEstimate($estimate, $arithmetic);

        $anomalousLookup = $anomalousRowLocations === [] ? [] : array_flip($anomalousRowLocations);
        $anomalousRowIndexes = [];
        if ($anomalousLookup !== []) {
            foreach ($estimate['rows'] as $row) {
                if (isset($anomalousLookup[$row['source_location']]) && is_int($row['row_index'])) {
                    $anomalousRowIndexes[$row['row_index']] = true;
                }
            }
        }

        $relevantErrors = [];
        foreach ($result->diagnostics as $diag) {
            if ($diag->severity !== 'error') {
                continue;
            }
            if (! $validateWholeEstimateTotals && $diag->level > 1) {
                continue;
            }
            if ($diag->rowIndex !== null && isset($anomalousRowIndexes[$diag->rowIndex])) {
                continue;
            }
            $relevantErrors[] = $diag;
        }

        $relevantRepairTargets = [];
        if ($validateWholeEstimateTotals) {
            $anomalousIndexKeys = array_keys($anomalousRowIndexes);
            foreach ($result->repairTargets as $target) {
                if ($target->anomalousRowIndexes !== []
                    && array_diff($target->anomalousRowIndexes, $anomalousIndexKeys) === []
                    && in_array($target->reason, ['row_arithmetic_mismatch', 'equipment_total_mismatch'], true)) {
                    continue;
                }
                $relevantRepairTargets[] = $target;
            }
        }

        if ($relevantErrors === [] && $relevantRepairTargets === []) {
            return;
        }

        foreach ($relevantErrors as $diag) {
            if ($diag->code === 'row_arithmetic_mismatch' || $diag->code === 'equipment_total_mismatch') {
                throw new \InvalidArgumentException('Сумма позиции не соответствует количеству и цене.');
            }
        }

        foreach ($relevantErrors as $diag) {
            if ($diag->code === 'grand_total_mismatch') {
                throw new \InvalidArgumentException('Итог сметы не соответствует итоговому узлу.');
            }
        }

        $firstError = $relevantErrors[0] ?? null;

        throw new \InvalidArgumentException($firstError !== null ? $firstError->message : 'Нарушена арифметика сметы.');
    }

    /** @param list<AttachedTotal> $totals */
    private function validateTotals(array $totals): void
    {
        $parents = [];
        foreach ($totals as $node) {
            $id = $node['node_id'];
            if (trim($id) === '' || trim($node['label']) === '' || trim($node['source_location']) === '' || array_key_exists($id, $parents)) {
                throw new \InvalidArgumentException('Некорректный узел итогов.');
            }
            $parents[$id] = $node['parent_id'];
            $this->decimal($node['value'], 2);
            $this->decimal($node['rate'] ?? null, 6, maxIntegerDigits: 12);
            $chapter = $node['chapter_number'] ?? null;
            if ($chapter !== null && (! is_int($chapter) || $chapter < 1 || $chapter > 32_767)) {
                throw new \InvalidArgumentException('Некорректный номер главы в итогах.');
            }
        }
        $verified = [];
        foreach (array_keys($parents) as $id) {
            $path = [];
            while ($id !== null && ! isset($verified[$id])) {
                if (isset($path[$id]) || ! array_key_exists($id, $parents)) {
                    throw new \InvalidArgumentException('Дерево итогов содержит цикл или неизвестного родителя.');
                }
                $path[$id] = true;
                $id = $parents[$id];
            }
            $verified += $path;
        }
    }

    /** @param 2|4|6|7 $scale */
    private function decimal(?string $value, int $scale, ?int $maxIntegerDigits = null): void
    {
        if ($value === null) {
            return;
        }
        $maxIntegerDigits ??= $scale === 4 ? 14 : 16;
        // Целая часть строго ограничена под numeric(p, s) в БД; избыточные дробные знаки
        // (например 51.255% для sp_rate_applied или Excel float) округляются при записи в БД.
        $pattern = "/^-?[0-9]{1,{$maxIntegerDigits}}(?:\.[0-9]{1,20})?$/D";
        if (preg_match($pattern, $value) !== 1) {
            throw new \InvalidArgumentException('Число сметы выходит за пределы допустимой точности.');
        }
    }

    /** @param array<string, mixed> $data */
    private function assertStorableStrings(array $data): void
    {
        array_walk_recursive($data, static function (mixed $value): void {
            if (is_string($value) && str_contains($value, "\0")) {
                throw new \InvalidArgumentException('Строка сметы содержит недопустимый символ.');
            }
        });
    }
}
