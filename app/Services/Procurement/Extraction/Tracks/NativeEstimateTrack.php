<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\ScreeningComplexitySignals;
use App\Dto\Procurement\Prepare\Gsfx\GsfxChapter;
use App\Dto\Procurement\Prepare\Gsfx\GsfxDocument;
use App\Dto\Procurement\Prepare\Gsfx\GsfxPosition;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisTrack;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Exceptions\Procurement\Ai\NativeParseException;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Settings\EstimateParsingSettings;
use App\Support\Numbers\DecimalNormalizer;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Track 1 — Zero-LLM ($0) deterministic estimate extraction for native
 * `structured_xml` representations (GSFX, GGE 3.01/4.02, ARPS 1.10) (04 §3.1).
 *
 * @phpstan-import-type AttachedResult from AttachedEstimateContract
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 * @phpstan-import-type AttachedTotal from AttachedEstimateContract
 * @phpstan-import-type AttachedResource from AttachedEstimateContract
 * @phpstan-import-type AttachedModifier from AttachedEstimateContract
 * @phpstan-import-type AttachedPassport from AttachedEstimateContract
 *
 * @phpstan-type NativeSource array{
 *     parser_tool: string,
 *     schema_family: ?string,
 *     schema_version: ?string,
 *     output_hash: string,
 *     row_attributes?: array<string, array<string, mixed>>
 * }
 */
final readonly class NativeEstimateTrack
{
    private const int MONEY_SCALE = 2;

    private const int COST4_SCALE = 4;

    private const int QUANTITY_SCALE = 6;

    private const int INTERMEDIATE_SCALE = 10;

    public function __construct(
        private AnalysisRepresentation $representation,
        private AttachedEstimateContract $contract = new AttachedEstimateContract,
        private ?EstimateParsingSettings $settings = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
    ) {}

    public function supports(AnalysisRunSnapshot $run): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $row = $this->inputs->kind($run->representationId);

        return $row?->string('kind') === RepresentationKind::StructuredXml->value;
    }

    /**
     * Parses & validates the native `structured_xml` representation without any LLM call
     * and returns a deterministic ScreeningOutputV2 for ScreeningFinalizer.
     *
     * @throws NativeParseException on malformed or unsupported native payloads
     */
    public function buildSyntheticScreening(AnalysisRunSnapshot $run, ?ExecutionContext $context = null): ScreeningOutputV2
    {
        [$tool, $meta, $filename, $json] = $this->loadRepresentation($run, $context);
        $attached = $this->mapToAttachedResult($tool, $json, $meta, $filename);
        $estimate = $attached['estimates'][0];
        $passport = $estimate['passport'] ?? null;

        $subtype = $this->resolveScreeningSubtype($tool, $meta, $passport);
        $itemCount = count(array_filter($estimate['rows'], static fn (array $row): bool => $row['row_type'] === RowType::Item->value));
        $bucket = match (true) {
            $itemCount <= 30 => EstimatedPositionsBucket::Small,
            $itemCount <= 250 => EstimatedPositionsBucket::Medium,
            $itemCount <= 1500 => EstimatedPositionsBucket::Large,
            default => EstimatedPositionsBucket::Huge,
        };

        $calcMethod = $passport['calc_method'] ?? null;
        $hasTwoLevel = $calcMethod === CalcMethod::BaseIndex->value || $calcMethod === CalcMethod::ResourceIndex->value;
        $formVariant = is_string($passport['form_variant'] ?? null)
            ? EstimateFormVariant::tryFrom($passport['form_variant'])
            : null;
        $taxRegime = is_string($passport['tax_regime'] ?? null)
            ? TaxRegime::tryFrom($passport['tax_regime'])
            : null;
        $detectedSignals = array_values(array_unique(array_filter([
            'deterministic_native',
            $tool !== '' ? $tool : null,
            is_string($meta['schema_family'] ?? null) && $meta['schema_family'] !== '' ? $meta['schema_family'] : null,
            $calcMethod,
            $formVariant?->value,
            $taxRegime?->value,
        ], static fn (mixed $v): bool => is_string($v) && $v !== '')));

        return new ScreeningOutputV2(
            document_type: AiDocumentType::Estimate,
            confidence: 1.0,
            summary: $this->buildSummary($tool, $estimate, $itemCount),
            estimate_cardinality: EstimateCardinality::Single,
            tags: array_values(array_unique(array_filter([
                'deterministic_native',
                $tool,
                $subtype->value,
                $meta['schema_family'] ?? null,
            ], static fn (mixed $v): bool => is_string($v) && $v !== ''))),
            complexity_tier: ScreeningComplexityTier::Low,
            complexity_signals: new ScreeningComplexitySignals(
                has_two_level_pricing: $hasTwoLevel,
                has_multi_row_headers: false,
                has_multiple_estimates: false,
                ocr_degraded: false,
                requires_raw_pdf_vision: false,
                estimated_positions_bucket: $bucket,
            ),
            is_estimate_candidate: true,
            detected_signals: $detectedSignals,
            estimate_subtype: $subtype,
            estimate_form_variant: $formVariant,
            tax_regime: $taxRegime,
            recommended_track: AnalysisTrack::Track1Native,
            classification_note: 'Track 1 deterministic_native ($0 LLM cost)',
        );
    }

    /**
     * Parses, maps, and contract-validates the native `structured_xml` representation once ($0 LLM cost).
     *
     * @return array{
     *     attached: AttachedResult,
     *     source: NativeSource
     * }
     */
    public function buildValidatedPayload(AnalysisRunSnapshot $run, ?ExecutionContext $context = null): array
    {
        [$tool, $meta, $filename, $json] = $this->loadRepresentation($run, $context);
        $attached = $this->mapToAttachedResult($tool, $json, $meta, $filename);
        $canonicalJson = CanonicalJson::encode($attached);
        $outputHash = hash('sha256', $canonicalJson);

        /** @var NativeSource $source */
        $source = [
            'parser_tool' => $tool,
            'schema_family' => is_string($meta['schema_family'] ?? null) ? $meta['schema_family'] : null,
            'schema_version' => is_string($meta['schema_version'] ?? null) ? $meta['schema_version'] : null,
            'output_hash' => $outputHash,
        ];
        $rowAttributes = $this->extractRowAttributes($tool, $json);
        if ($rowAttributes !== []) {
            $source['row_attributes'] = $rowAttributes;
        }

        return [
            'attached' => $attached,
            'source' => $source,
        ];
    }

    /**
     * Extracts structured and raw per-row attributes (MarketAnalysis offers, supplier info,
     * VAT price variants, and unrecognized XML fields) keyed by canonical `source_location`
     * so `CanonicalEstimateDocument` persists them in `prc_estimate_items.attributes`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function extractRowAttributes(string $tool, string $json): array
    {
        if ($tool !== 'gge-xml-parser' || trim($json) === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        $payload = $this->toStringMap($decoded);
        $family = is_string($payload['schema_family'] ?? null) ? $payload['schema_family'] : 'gge_unknown';
        $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $attributesByLocation = [];

        foreach ($rawItems as $itemIdx => $rawItem) {
            if (! is_array($rawItem)) {
                continue;
            }
            $item = $this->toStringMap($rawItem);
            $rowAttrs = [];

            if ($family === 'gge_market_analysis') {
                foreach (['supplier_name', 'inn', 'kpp', 'offer_date'] as $metaKey) {
                    if (is_string($item[$metaKey] ?? null) && trim($item[$metaKey]) !== '') {
                        $rowAttrs[$metaKey] = trim($item[$metaKey]);
                    }
                }
                if (is_int($item['winner_offer_index'] ?? null)) {
                    $rowAttrs['winner_offer_index'] = $item['winner_offer_index'];
                }

                $prices = [];
                foreach (['estimate_without_vat', 'offer_without_vat', 'offer_with_vat', 'price_cur', 'price_base'] as $priceKey) {
                    if (isset($item[$priceKey]) && is_scalar($item[$priceKey])) {
                        $rawPrice = trim((string) $item[$priceKey]);
                        if ($rawPrice !== '') {
                            $prices[$priceKey] = $this->normalizeUnitRate($rawPrice) ?? $rawPrice;
                        }
                    }
                }
                if ($prices !== []) {
                    $rowAttrs['prices'] = $prices;
                }

                if (is_array($item['offers'] ?? null) && $item['offers'] !== []) {
                    $rowAttrs['offers'] = array_values($item['offers']);
                }
            }

            if (is_array($item['raw_fields'] ?? null) && $item['raw_fields'] !== []) {
                $rowAttrs['raw_fields'] = $item['raw_fields'];
            }

            if ($rowAttrs !== []) {
                $attributesByLocation["gge:item:{$itemIdx}"] = $rowAttrs;
            }
        }

        return $attributesByLocation;
    }

    /**
     * Builds validated CanonicalEstimateDocument instances directly from the prepared
     * `structured_xml` representation ($0 LLM cost).
     *
     * @return non-empty-list<CanonicalEstimateDocument>
     */
    public function buildCanonicalDocuments(
        AnalysisRunSnapshot $run,
        ?int $procurementId,
        ?int $platformId,
        ?ExecutionContext $context = null,
    ): array {
        $payload = $this->buildValidatedPayload($run, $context);

        return $this->canonicalDocumentsFromPayload(
            run: $run,
            attached: $payload['attached'],
            source: $payload['source'],
            procurementId: $procurementId,
            platformId: $platformId,
        );
    }

    /**
     * @param  AttachedResult  $attached
     * @param  NativeSource  $source
     * @return non-empty-list<CanonicalEstimateDocument>
     */
    public function canonicalDocumentsFromPayload(
        AnalysisRunSnapshot $run,
        array $attached,
        array $source,
        ?int $procurementId,
        ?int $platformId,
    ): array {
        $documents = [];
        foreach ($attached['estimates'] as $estimate) {
            $documents[] = CanonicalEstimateDocument::fromNative(
                run: $run,
                estimate: $estimate,
                source: $source,
                procurement: $procurementId,
                platform: $platformId,
            );
        }

        return $documents;
    }

    /**
     * Maps raw native parser JSON (`gsfx-reader`, `gge-xml-parser`, `arps-110-parser`)
     * into the validated `AttachedResult` v2 structure using strict BCMath.
     *
     * @param  array<string, mixed>  $meta
     * @return AttachedResult
     */
    public function mapToAttachedResult(string $tool, string $json, array $meta = [], ?string $filename = null): array
    {
        if (trim($json) === '') {
            throw new NativeParseException('empty_representation', 'Structured XML representation payload is empty.');
        }

        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $failure) {
            throw new NativeParseException('invalid_native_json', 'Structured XML representation is not valid JSON.', $failure);
        }

        if (! is_array($decoded)) {
            throw new NativeParseException('invalid_native_json', 'Structured XML JSON payload must be an object.');
        }

        $payload = $this->toStringMap($decoded);

        $estimate = match ($tool) {
            'gsfx-reader' => $this->mapGsfx($payload, $meta, $filename),
            'gge-xml-parser' => $this->mapGge($payload, $meta, $filename),
            'arps-110-parser' => $this->mapArps($payload, $meta, $filename),
            default => throw new NativeParseException('unsupported_native_tool', "Unsupported native parser tool: {$tool}."),
        };

        $result = ['estimates' => [$estimate]];

        try {
            return $this->contract->validateStructure(CanonicalJson::encode($result), $this->schema());
        } catch (\Throwable $failure) {
            throw new NativeParseException('contract_validation_failed', 'Native estimate failed canonical contract validation: '.$failure->getMessage(), $failure);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return AttachedEstimate
     */
    private function mapGsfx(array $payload, array $meta, ?string $filename): array
    {
        try {
            $doc = GsfxDocument::from($payload);
        } catch (\Throwable $failure) {
            throw new NativeParseException('invalid_gsfx_payload', 'Cannot hydrate GsfxDocument from JSON.', $failure);
        }

        $workTypeIndex = [];
        foreach ($doc->work_type_groups as $group) {
            foreach ($group->work_types as $wt) {
                if ($wt->id !== null && $wt->id !== '') {
                    $workTypeIndex[$wt->id] = $wt->caption;
                }
            }
        }

        $rows = [];
        $rowIndex = 0;
        $itemCount = 0;
        $laborWorkers = null;
        $laborMachinists = null;
        $computedCurrSum = '0.00';

        $chapterTotals = [];
        $appendChapter = function (GsfxChapter $chapter, string $path, bool $isSubsection, ?int $chapterOrdinal) use (
            &$appendChapter,
            &$rows,
            &$rowIndex,
            &$itemCount,
            &$laborWorkers,
            &$laborMachinists,
            &$computedCurrSum,
            &$chapterTotals,
            $doc,
            $workTypeIndex,
        ): void {
            $trimmedCaption = trim($chapter->caption);
            $hasMonetarySummary = ($chapter->total !== null && trim($chapter->total) !== '')
                || ($chapter->summary_total !== null && trim($chapter->summary_total) !== '')
                || ($chapter->summary_caption !== null && trim($chapter->summary_caption) !== '');

            // Skip completely empty unnamed `<Chapter />` placeholders (common in GSFX ССРСС).
            if ($trimmedCaption === '' && $chapter->positions === [] && $chapter->chapters === [] && ! $hasMonetarySummary) {
                return;
            }

            $rowIndex++;
            $caption = $trimmedCaption !== '' ? $trimmedCaption : 'Раздел';
            $rows[] = $this->makeHeaderRow(
                rowIndex: $rowIndex,
                rowType: $isSubsection ? RowType::SubsectionHeader : RowType::SectionHeader,
                name: $caption,
                sourceLocation: "gsfx:chapter:{$path}",
            );

            foreach ($chapter->positions as $posIdx => $position) {
                $rowIndex++;
                $itemCount++;
                $mapped = $this->mapGsfxPosition(
                    rowIndex: $rowIndex,
                    position: $position,
                    doc: $doc,
                    workTypeIndex: $workTypeIndex,
                    sourceLocation: "gsfx:chapter:{$path}:pos:{$posIdx}",
                    laborWorkers: $laborWorkers,
                    laborMachinists: $laborMachinists,
                );
                if (is_string($mapped['total_price_curr'] ?? null)) {
                    $computedCurrSum = $this->bcAddDecimal($computedCurrSum, $mapped['total_price_curr'], self::MONEY_SCALE);
                }
                $rows[] = $mapped;
            }

            foreach ($chapter->chapters as $subIdx => $subChapter) {
                $appendChapter($subChapter, "{$path}.{$subIdx}", true, $chapterOrdinal);
            }

            if ($chapter->total !== null && trim($chapter->total) !== '') {
                $chapterTotals[] = [
                    'label' => $trimmedCaption !== '' ? 'Итого по главе: '.$trimmedCaption : 'Итого по главе',
                    'kind' => TotalKind::DirectCosts->value,
                    'value' => $this->normalizeScale($chapter->total, self::MONEY_SCALE),
                    'chapter_number' => $chapterOrdinal,
                    'source_location' => "gsfx:chapter:{$path}:total",
                ];
            }
            if ($chapter->summary_total !== null && trim($chapter->summary_total) !== '') {
                $summaryLabel = $chapter->summary_caption !== null && trim($chapter->summary_caption) !== ''
                    ? trim($chapter->summary_caption)
                    : 'Нарастающий итог по главам';
                $chapterTotals[] = [
                    'label' => $summaryLabel,
                    'kind' => $this->classifyTotalKind($summaryLabel)->value,
                    'value' => $this->normalizeScale($chapter->summary_total, self::MONEY_SCALE),
                    'chapter_number' => $chapterOrdinal,
                    'source_location' => "gsfx:chapter:{$path}:summary",
                ];
            }
        };

        foreach ($doc->chapters as $idx => $chapter) {
            $appendChapter($chapter, (string) $idx, false, $idx + 1);
        }

        if ($itemCount === 0) {
            throw new NativeParseException('empty_native_items', 'GSFX document contains no estimate items.');
        }

        [$totals, $taxRegime, $vatRate, $compensationAmount, $grandTotal] = $this->mapGsfxTotals($doc, $computedCurrSum, $chapterTotals);

        $rawDocType = strtolower(trim((string) ($doc->passport->doc_type ?? '')));
        $estimateType = match (true) {
            str_contains($rawDocType, 'conscalc'), str_contains($rawDocType, 'summary') => EstimateType::SummaryEstimate,
            str_contains($rawDocType, 'objcalc'), str_contains($rawDocType, 'object') => EstimateType::ObjectEstimate,
            default => EstimateType::LocalEstimate,
        };

        $passportCalcMethod = match ($doc->passport->calc_method) {
            'Res' => CalcMethod::Resource,
            'Rim' => CalcMethod::ResourceIndex,
            null => CalcMethod::BaseIndex,
            default => CalcMethod::BaseIndex,
        };
        $formVariant = match ($estimateType) {
            EstimateType::SummaryEstimate => EstimateFormVariant::SummaryEstimate301,
            EstimateType::ObjectEstimate => EstimateFormVariant::ObjectEstimate301,
            default => match ($passportCalcMethod) {
                CalcMethod::Resource => EstimateFormVariant::Resource421_10Col,
                CalcMethod::ResourceIndex => EstimateFormVariant::Rim421_12Col,
                CalcMethod::BaseIndex => EstimateFormVariant::Bim421_12Col,
            },
        };

        $software = $doc->passport->program_version !== null && $doc->passport->program_version !== ''
            ? 'Гранд-Смета '.$doc->passport->program_version
            : 'Гранд-Смета';

        return [
            'ordinal' => 1,
            'estimate_number' => $doc->passport->loc_num,
            'currency' => 'RUB',
            'source_sheet_name' => $filename,
            'source_row_start' => 1,
            'source_row_end' => $rowIndex,
            'source_page_start' => null,
            'source_page_end' => null,
            'total_amount' => $grandTotal,
            'passport' => $this->makePassport(
                estimateType: $estimateType,
                formVariant: $formVariant,
                calcMethod: $passportCalcMethod,
                taxRegime: $taxRegime,
                vatRate: $vatRate,
                compensationAmount: $compensationAmount,
                baseYear: $this->extractYear($doc->passport->normative_base),
                priceLevel: $doc->passport->normative_base,
                regulatoryBase: $doc->passport->normative_base,
                objectName: $doc->passport->object_name,
                software: $software,
                laborWorkers: $laborWorkers,
                laborMachinists: $laborMachinists,
                rowsExpected: $itemCount,
            ),
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * @param  array<string, string>  $workTypeIndex
     * @return AttachedRow
     */
    private function mapGsfxPosition(
        int $rowIndex,
        GsfxPosition $position,
        GsfxDocument $doc,
        array $workTypeIndex,
        string $sourceLocation,
        ?string &$laborWorkers,
        ?string &$laborMachinists,
    ): array {
        $resources = [];
        $resourceCurrSum = null;
        $resourceSumScale = 0;

        foreach ($position->resources as $resource) {
            $resType = $this->mapGsfxResourceType($resource->resource_type);
            $resQty = $this->normalizeScale($resource->quantity, self::QUANTITY_SCALE);
            $resPriceBase = $this->normalizeScale($resource->price_base, self::MONEY_SCALE);
            $resPriceCurr = $this->normalizeScale($resource->price_curr, self::MONEY_SCALE);

            if ($resType === ResourceType::Labor && $resQty !== null) {
                if ($resource->resource_type === 'Tzm') {
                    $laborMachinists = $this->bcAddDecimal($laborMachinists ?? '0', $resQty, self::QUANTITY_SCALE);
                } else {
                    $laborWorkers = $this->bcAddDecimal($laborWorkers ?? '0', $resQty, self::QUANTITY_SCALE);
                }
            }

            $rawResQty = DecimalNormalizer::normalize($resource->quantity, allowLeadingDot: true, maxExponent: 50);
            $rawResPriceCurr = DecimalNormalizer::normalize($resource->price_curr, allowLeadingDot: true, maxExponent: 50);
            if ($resource->resource_type !== 'Work' && $rawResQty !== null && $rawResPriceCurr !== null) {
                $mulScale = $this->decimalPlaces($rawResQty) + $this->decimalPlaces($rawResPriceCurr);
                $resourceSumScale = max($resourceSumScale, $mulScale);
                $resourceCurrSum = bcadd(
                    $resourceCurrSum ?? '0',
                    bcmul($rawResQty, $rawResPriceCurr, $mulScale),
                    $resourceSumScale,
                );
            }

            $resIndexValue = null;
            if ($resource->index_code !== null && $doc->index_catalog !== null) {
                $entry = $doc->index_catalog->resources[$resource->index_code] ?? null;
                if ($entry !== null) {
                    $rawIdx = $resource->resource_type === 'Mat' ? $entry->mt : $entry->em;
                    $resIndexValue = $this->normalizeScale($rawIdx, self::QUANTITY_SCALE);
                }
            }

            $resources[] = [
                'resource_type' => $resType->value,
                'code' => $resource->code,
                'name' => trim($resource->name) !== '' ? $resource->name : ($resource->code ?? 'Ресурс'),
                'unit' => $resource->unit,
                'quantity' => $resQty,
                'is_deductible' => false,
                'price_base' => $resPriceBase,
                'price_curr' => $resPriceCurr,
                'index_code' => $resource->index_code,
                'index_value' => $resIndexValue,
                'transport_cost' => null,
                'zsr_cost' => null,
            ];

            if ($resource->tzm2022 !== null) {
                $tzmQty = $this->normalizeScale($resource->tzm2022->quantity, self::QUANTITY_SCALE);
                $tzmPrice = $this->normalizeScale($resource->tzm2022->price, self::MONEY_SCALE);
                $resources[] = [
                    'resource_type' => ResourceType::Labor->value,
                    'code' => null,
                    'name' => trim($resource->name) !== '' ? $resource->name.' (ТЗМ-2022)' : 'Затраты труда машинистов (ТЗМ-2022)',
                    'unit' => 'чел.-ч',
                    'quantity' => $tzmQty,
                    'is_deductible' => false,
                    'price_base' => null,
                    'price_curr' => $tzmPrice,
                    'index_code' => null,
                    'index_value' => null,
                    'transport_cost' => null,
                    'zsr_cost' => null,
                ];
            }
        }

        $totalBase = $this->normalizeScale($position->price_base, self::MONEY_SCALE);
        $totalCurr = $this->normalizeScale($position->price_curr, self::MONEY_SCALE)
            ?? $this->normalizeScale($position->total_curr, self::MONEY_SCALE);
        if ($totalBase === null && $totalCurr === null && $resourceCurrSum !== null) {
            $totalCurr = bcround($resourceCurrSum, self::MONEY_SCALE);
        }

        $posIndexValue = null;
        if ($position->index_code !== null && $doc->index_catalog !== null) {
            $entry = $doc->index_catalog->positions[$position->index_code] ?? null;
            $posIndexValue = $this->normalizeScale($entry?->mt, self::QUANTITY_SCALE);
        }

        $modifiers = [];
        foreach ($position->coefficients as $coef) {
            $coefVal = $this->firstNonNull([
                $this->normalizeScale($coef->value_oz, self::QUANTITY_SCALE),
                $this->normalizeScale($coef->value_em, self::QUANTITY_SCALE),
                $this->normalizeScale($coef->value_zm, self::QUANTITY_SCALE),
                $this->normalizeScale($coef->value_mt, self::QUANTITY_SCALE),
            ]);
            if ($coefVal === null) {
                continue;
            }
            $modifiers[] = [
                'code' => $coef->code,
                'value' => $coefVal,
                'kind' => 'correction',
            ];
        }

        $qty = $this->normalizeScale($position->quantity, self::QUANTITY_SCALE);
        $isDeductible = ($qty !== null && bccomp($qty, '0', self::QUANTITY_SCALE) < 0)
            || ($totalCurr !== null && bccomp($totalCurr, '0', self::MONEY_SCALE) < 0);

        return [
            'row_index' => $rowIndex,
            'row_type' => RowType::Item->value,
            'source_position_number' => $position->number,
            'code' => $position->code,
            'name' => trim($position->name) !== '' ? $position->name : ($position->code ?? 'Позиция'),
            'unit' => $position->unit,
            'quantity' => $qty,
            'is_deductible' => $isDeductible,
            'unit_price_base' => null,
            'unit_price_curr' => null,
            'index_code' => $position->index_code,
            'index_value' => $posIndexValue,
            'total_price_base' => $totalBase,
            'total_price_curr' => $totalCurr,
            'work_type_name' => $position->work_type_id !== null ? ($workTypeIndex[$position->work_type_id] ?? null) : null,
            'vor_formula' => null,
            'vor_project_link' => null,
            'equipment_costs' => null,
            'modifiers' => $modifiers,
            'ks3_amounts' => null,
            'quality' => null,
            'source_location' => $sourceLocation,
            'resources' => $resources,
        ];
    }

    /**
     * @param  list<array{label: string, kind: string, value: ?string, chapter_number: ?int, source_location: string}>  $chapterTotals
     * @return array{0: list<AttachedTotal>, 1: ?TaxRegime, 2: ?string, 3: ?string, 4: ?string}
     */
    private function mapGsfxTotals(GsfxDocument $doc, string $computedCurrSum, array $chapterTotals = []): array
    {
        $totals = [];
        $nodeSeq = 0;
        $taxRegime = null;
        $vatRate = null;
        $compensationAmount = null;
        $hasUsnSignal = false;
        $hasGrandTotal = false;
        $addZatrGrandTotal = null;

        foreach ($chapterTotals as $chTotal) {
            $nodeSeq++;
            $totals[] = [
                'node_id' => 'gsfx-chapter-total-'.$nodeSeq,
                'parent_id' => null,
                'label' => $chTotal['label'],
                'kind' => $chTotal['kind'],
                'rate' => null,
                'value' => $chTotal['value'],
                'chapter_number' => $chTotal['chapter_number'],
                'source_location' => $chTotal['source_location'],
            ];
            if ($chTotal['kind'] === TotalKind::GrandTotal->value && $chTotal['value'] !== null) {
                $hasGrandTotal = true;
                $addZatrGrandTotal ??= $chTotal['value'];
            }
        }

        foreach ($doc->add_zatr_glavas as $glava) {
            $chapterNumber = ($glava->glava !== null && ctype_digit($glava->glava)) ? (int) $glava->glava : null;
            foreach ($glava->items as $itemIdx => $addZatr) {
                $nodeSeq++;
                $isPercent = $addZatr->options !== null && str_contains($addZatr->options, 'Percent');
                $valNorm = $isPercent ? null : $this->normalizeScale($addZatr->value, self::MONEY_SCALE);
                $rateNorm = $isPercent ? $this->normalizeScale($addZatr->value, self::QUANTITY_SCALE) : null;
                $kind = $this->classifyTotalKind($addZatr->caption);

                if ($kind === TotalKind::InputVatCompensation) {
                    $hasUsnSignal = true;
                    $compensationAmount ??= $valNorm;
                }
                if ($kind === TotalKind::Vat) {
                    $detectedRate = $rateNorm ?? $this->extractPercentFromText($addZatr->caption) ?? $this->extractPercentFromText($addZatr->formula);
                    if ($detectedRate !== null) {
                        $vatRate = $this->normalizeScale($detectedRate, self::MONEY_SCALE);
                    }
                }
                if ($kind === TotalKind::GrandTotal) {
                    $hasGrandTotal = true;
                    if ($valNorm !== null) {
                        $addZatrGrandTotal = $valNorm;
                    }
                }

                $totals[] = [
                    'node_id' => 'gsfx-total-'.$nodeSeq,
                    'parent_id' => null,
                    'label' => trim($addZatr->caption) !== '' ? $addZatr->caption : 'Итог',
                    'kind' => $kind->value,
                    'rate' => $rateNorm,
                    'value' => $valNorm,
                    'chapter_number' => $chapterNumber,
                    'source_location' => "gsfx:add_zatr:{$glava->glava}:{$itemIdx}",
                ];
            }
        }

        $taxRegime = $this->inferTaxRegime($vatRate, $hasUsnSignal);

        $passportTotal = $this->normalizeScale($doc->passport->total, self::MONEY_SCALE);
        $hasComputedCurr = $this->bcCmpDecimal($computedCurrSum, '0', self::MONEY_SCALE) !== 0;
        $grandTotal = $passportTotal ?? $addZatrGrandTotal ?? ($hasComputedCurr ? $computedCurrSum : null);

        if (! $hasGrandTotal && $grandTotal !== null) {
            $nodeSeq++;
            $totals[] = [
                'node_id' => 'gsfx-total-'.$nodeSeq,
                'parent_id' => null,
                'label' => $vatRate !== null ? 'Всего по смете' : 'Итого по смете',
                'kind' => ($vatRate !== null ? TotalKind::GrandTotal : TotalKind::SubtotalNoVat)->value,
                'rate' => null,
                'value' => $grandTotal,
                'chapter_number' => null,
                'source_location' => $passportTotal !== null ? 'gsfx:passport:total' : 'gsfx:items:sum',
            ];
        }

        return [$totals, $taxRegime, $vatRate, $compensationAmount, $grandTotal];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return AttachedEstimate
     */
    private function mapGge(array $payload, array $meta, ?string $filename): array
    {
        $family = is_string($payload['schema_family'] ?? null)
            ? $payload['schema_family']
            : (is_string($meta['schema_family'] ?? null) ? $meta['schema_family'] : 'gge_unknown');

        if ($family === 'gge_unknown') {
            throw new NativeParseException('unrecognized_gge_schema', 'Unrecognized GGE schema family.');
        }
        if ($family === 'gge_explanatory_note') {
            throw new NativeParseException('explanatory_note_not_estimate', 'GGE ExplanatoryNote (П13.1) is metadata, not a tabular estimate.');
        }

        [$estimateType, $formVariant, $calcMethod] = match ($family) {
            'gge_bim' => [EstimateType::LocalEstimate, EstimateFormVariant::Bim421_12Col, CalcMethod::BaseIndex],
            'gge_rim' => [EstimateType::LocalEstimate, EstimateFormVariant::Rim421_12Col, CalcMethod::ResourceIndex],
            'gge_vor' => [EstimateType::BillOfQuantities, EstimateFormVariant::Vor301, null],
            'gge_market_analysis' => [EstimateType::MarketAnalysis, EstimateFormVariant::MarketAnalysis402, null],
            'gge_object_estimate' => [EstimateType::ObjectEstimate, EstimateFormVariant::ObjectEstimate301, null],
            'gge_summary_estimate' => [EstimateType::SummaryEstimate, EstimateFormVariant::SummaryEstimate301, null],
            'gge_costs_summary' => [EstimateType::SummaryEstimate, EstimateFormVariant::Other, null],
            default => throw new NativeParseException('unrecognized_gge_schema', "Unsupported GGE schema family: {$family}."),
        };

        $rawSections = is_array($payload['sections'] ?? null) ? $payload['sections'] : [];
        $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        if ($rawItems === []) {
            throw new NativeParseException('empty_native_items', "GGE document ({$family}) contains no items.");
        }

        $rows = [];
        $totals = [];
        $rowIndex = 0;
        $itemCount = 0;
        $nodeSeq = 0;
        $lastSectionKey = null;
        $hasActiveSection = false;
        $resolveSectionIdx = $this->makeSectionIndexResolver($rawSections);
        $laborWorkers = null;
        $laborMachinists = null;
        $sumCurr = '0.00';
        $sumBase = '0.00';
        $sumOverhead = '0.00';
        $sumProfit = '0.00';
        $hasItemPrices = false;
        $isVor = $family === 'gge_vor';
        $isSummaryFamily = in_array($family, ['gge_object_estimate', 'gge_summary_estimate', 'gge_costs_summary'], true);
        $explicitSummaryTotal = null;
        $nonTreeCurrSum = '0.00';

        $hasChildSeq = [];
        /** @var array<int, array{kind: string, own_curr: ?string}> $summaryNodes */
        $summaryNodes = [];
        /** @var array<int, list<int>> $summaryChildren */
        $summaryChildren = [];
        /** @var list<int> $summaryRoots */
        $summaryRoots = [];
        if ($isSummaryFamily) {
            foreach ($rawItems as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $itemKind = is_string($item['kind'] ?? null) ? strtolower($item['kind']) : 'item';
                if (! in_array($itemKind, ['summary', 'chapter', 'objectestimate', 'estimate', 'cost'], true)) {
                    continue;
                }
                $seq = $item['node_seq'] ?? null;
                $depth = $item['depth'] ?? null;
                if (! is_int($seq) || ! array_key_exists('parent_seq', $item) || ! is_int($depth)) {
                    throw new NativeParseException(
                        'legacy_gge_summary_without_hierarchy',
                        "Legacy GGE summary artifact ({$family}) lacks node_seq/parent_seq/depth hierarchy evidence.",
                    );
                }
                $parentSeq = is_int($item['parent_seq'] ?? null) ? $item['parent_seq'] : null;
                $summaryNodes[$seq] = [
                    'kind' => $itemKind,
                    'own_curr' => $isVor ? null : $this->normalizeScale(is_scalar($item['price_cur'] ?? null) ? (string) $item['price_cur'] : null, self::MONEY_SCALE),
                ];
                if ($parentSeq !== null) {
                    $hasChildSeq[$parentSeq] = true;
                    $summaryChildren[$parentSeq][] = $seq;
                } else {
                    $summaryRoots[] = $seq;
                }
            }
            foreach ($rawItems as $item) {
                if (! is_array($item) || ! is_int($item['node_seq'] ?? null)) {
                    continue;
                }
                $parentSeq = is_int($item['parent_seq'] ?? null) ? $item['parent_seq'] : null;
                if ($parentSeq !== null && ! isset($summaryNodes[$parentSeq])) {
                    $summaryRoots[] = $item['node_seq'];
                }
            }
        }

        // Map section_price blocks from parsed sections first
        foreach ($rawSections as $secIdx => $sec) {
            if (! is_array($sec) || ! is_array($sec['section_price'] ?? null)) {
                continue;
            }
            $secLabel = trim($this->scalarString($sec['name'] ?? ($sec['num'] ?? null), 'Раздел '.($secIdx + 1)));
            foreach ($sec['section_price'] as $priceKey => $priceVal) {
                $norm = $this->normalizeScale(is_scalar($priceVal) ? (string) $priceVal : null, self::MONEY_SCALE);
                if ($norm === null) {
                    continue;
                }
                $kind = $this->mapGgeSectionPriceKind((string) $priceKey, $family);
                $secNumStr = $this->scalarString($sec['num'] ?? null);
                $nodeSeq++;
                $totals[] = [
                    'node_id' => 'gge-sec-'.$secIdx.'-'.$nodeSeq,
                    'parent_id' => null,
                    'label' => "{$secLabel}: ".(string) $priceKey,
                    'kind' => $kind->value,
                    'rate' => null,
                    'value' => $norm,
                    'chapter_number' => $secNumStr !== '' && ctype_digit($secNumStr) ? (int) $secNumStr : null,
                    'source_location' => "gge:section:{$secIdx}:{$priceKey}",
                ];
            }
        }

        foreach ($rawItems as $itemIdx => $item) {
            if (! is_array($item)) {
                continue;
            }

            $explicitSecIdx = is_int($item['section_index'] ?? null) ? $item['section_index'] : null;
            $secNum = is_string($item['section_num'] ?? null) ? trim($item['section_num']) : '';
            $secName = is_string($item['section_name'] ?? null) ? trim($item['section_name']) : '';
            $hasSection = $explicitSecIdx !== null || $secNum !== '' || $secName !== '';
            $secKey = $explicitSecIdx !== null ? 'idx:'.$explicitSecIdx : 'lbl:'.$secNum.'|'.$secName;
            if ($hasSection && $secKey !== $lastSectionKey) {
                $rowIndex++;
                $secIdx = $explicitSecIdx ?? $resolveSectionIdx($secNum, $secName);
                $title = trim(($secNum !== '' ? $secNum.'. ' : '').$secName);
                $rows[] = $this->makeHeaderRow(
                    rowIndex: $rowIndex,
                    rowType: RowType::SectionHeader,
                    name: $title !== '' ? $title : 'Раздел',
                    sourceLocation: "gge:section:{$secIdx}",
                );
                $lastSectionKey = $secKey;
                $hasActiveSection = true;
            }

            $itemKind = is_string($item['kind'] ?? null) ? strtolower($item['kind']) : 'item';
            $isContainerKind = in_array($itemKind, ['summary', 'chapter', 'objectestimate', 'estimate'], true);
            $nodeSeqVal = is_int($item['node_seq'] ?? null) ? $item['node_seq'] : null;
            $hasChildren = $isSummaryFamily && $isContainerKind && $nodeSeqVal !== null && isset($hasChildSeq[$nodeSeqVal]);

            if ($isSummaryFamily && $isContainerKind && $hasChildren) {
                $containerCurr = $summaryNodes[$nodeSeqVal]['own_curr'] ?? null;
                if ($itemKind === 'summary') {
                    if ($containerCurr !== null) {
                        $explicitSummaryTotal = $containerCurr;
                    }

                    continue;
                }

                $rowIndex++;
                $containerNum = is_string($item['num'] ?? null) ? trim($item['num']) : '';
                $containerName = is_string($item['name'] ?? null) ? trim($item['name']) : '';
                $containerTitle = trim(($containerNum !== '' && $containerName !== '' ? "{$containerNum}. {$containerName}" : ($containerName !== '' ? $containerName : $containerNum)));
                $rowType = $hasActiveSection ? RowType::SubsectionHeader : RowType::SectionHeader;
                $rows[] = $this->makeHeaderRow(
                    rowIndex: $rowIndex,
                    rowType: $rowType,
                    name: $containerTitle !== '' ? $containerTitle : 'Раздел',
                    sourceLocation: "gge:{$itemKind}:{$itemIdx}",
                );
                if ($rowType === RowType::SectionHeader) {
                    $hasActiveSection = true;
                }

                continue;
            }

            $rowIndex++;
            $itemCount++;
            $mapped = $this->mapGgeItem(
                rowIndex: $rowIndex,
                item: $this->toStringMap($item),
                family: $family,
                isVor: $isVor,
                sourceLocation: "gge:item:{$itemIdx}",
                laborWorkers: $laborWorkers,
                laborMachinists: $laborMachinists,
            );
            $rows[] = $mapped;

            if (is_string($mapped['total_price_curr'] ?? null)) {
                $hasItemPrices = true;
                $sumCurr = $this->bcAddDecimal($sumCurr, $mapped['total_price_curr'], self::MONEY_SCALE);
                if ($nodeSeqVal === null) {
                    $nonTreeCurrSum = $this->bcAddDecimal($nonTreeCurrSum, $mapped['total_price_curr'], self::MONEY_SCALE);
                }
            }
            if (is_string($mapped['total_price_base'] ?? null)) {
                $sumBase = $this->bcAddDecimal($sumBase, $mapped['total_price_base'], self::MONEY_SCALE);
            }
            $oh = $this->normalizeScale(is_scalar($item['overheads_price_cur'] ?? null) ? (string) $item['overheads_price_cur'] : null, self::MONEY_SCALE);
            if ($oh !== null) {
                $sumOverhead = bcadd($sumOverhead, $oh, self::MONEY_SCALE);
            }
            $pr = $this->normalizeScale(is_scalar($item['profits_price_cur'] ?? null) ? (string) $item['profits_price_cur'] : null, self::MONEY_SCALE);
            if ($pr !== null) {
                $sumProfit = bcadd($sumProfit, $pr, self::MONEY_SCALE);
            }
        }

        $reconciledCurr = $hasItemPrices ? $sumCurr : null;
        if (! $isVor && $isSummaryFamily && $summaryRoots !== []) {
            $subtreeCurr = '0.00';
            $hasSubtreeCurr = false;
            $visitedSeqs = [];
            foreach ($summaryRoots as $rootSeq) {
                $subtreeVal = $this->reconcileSummarySubtreeCurr($rootSeq, $summaryNodes, $summaryChildren, $visitedSeqs);
                if ($subtreeVal !== null) {
                    $subtreeCurr = $this->bcAddDecimal($subtreeCurr, $subtreeVal, self::MONEY_SCALE);
                    $hasSubtreeCurr = true;
                }
            }
            if ($hasSubtreeCurr) {
                $reconciledCurr = $this->bcAddDecimal($subtreeCurr, $nonTreeCurrSum, self::MONEY_SCALE);
            }
        }

        if ($itemCount === 0 && $reconciledCurr === null && $explicitSummaryTotal === null) {
            throw new NativeParseException('empty_native_items', "GGE document ({$family}) contains no estimate items.");
        }

        $taxRegime = null;
        $vatRate = null;
        $totalAmount = null;

        if (! $isVor && ($reconciledCurr !== null || $explicitSummaryTotal !== null)) {
            if ($totals === []) {
                if (bccomp($sumOverhead, '0', self::MONEY_SCALE) > 0) {
                    $nodeSeq++;
                    $totals[] = [
                        'node_id' => 'gge-total-'.$nodeSeq,
                        'parent_id' => null,
                        'label' => 'Накладные расходы (НР)',
                        'kind' => TotalKind::Overhead->value,
                        'rate' => null,
                        'value' => $sumOverhead,
                        'chapter_number' => null,
                        'source_location' => 'gge:items:overheads',
                    ];
                }
                if (bccomp($sumProfit, '0', self::MONEY_SCALE) > 0) {
                    $nodeSeq++;
                    $totals[] = [
                        'node_id' => 'gge-total-'.$nodeSeq,
                        'parent_id' => null,
                        'label' => 'Сметная прибыль (СП)',
                        'kind' => TotalKind::Profit->value,
                        'rate' => null,
                        'value' => $sumProfit,
                        'chapter_number' => null,
                        'source_location' => 'gge:items:profits',
                    ];
                }
            }

            // Per 04 §3.1.1: LSR 3.01 XSD does NOT include VAT tags (SubtotalNoVat), whereas SSRSS includes VAT 22% / reserve.
            if ($family === 'gge_summary_estimate') {
                foreach ($rawItems as $idx => $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $label = $this->scalarString($item['name'] ?? null);
                    $kind = $this->classifyTotalKind($label);
                    $val = $this->normalizeScale(is_scalar($item['price_cur'] ?? null) ? (string) $item['price_cur'] : null, self::MONEY_SCALE);
                    if ($kind === TotalKind::Vat) {
                        $detected = $this->extractPercentFromText($label);
                        if ($detected !== null) {
                            $vatRate = $this->normalizeScale($detected, self::MONEY_SCALE);
                        }
                    }
                    if ($val !== null && in_array($kind, [TotalKind::Vat, TotalKind::ContingencyReserve, TotalKind::GrandTotal], true)) {
                        $nodeSeq++;
                        $totals[] = [
                            'node_id' => 'gge-ssrss-'.$nodeSeq,
                            'parent_id' => null,
                            'label' => $label !== '' ? $label : $kind->label(),
                            'kind' => $kind->value,
                            'rate' => $kind === TotalKind::Vat ? $vatRate : null,
                            'value' => $val,
                            'chapter_number' => null,
                            'source_location' => "gge:ssrss:{$idx}",
                        ];
                        if ($kind === TotalKind::GrandTotal) {
                            $totalAmount = $val;
                        }
                    }
                }
                $taxRegime = $this->inferTaxRegime($vatRate, false);
            }

            $totalAmount ??= $explicitSummaryTotal ?? $reconciledCurr;
            $hasGrandOrSubtotal = array_filter($totals, static fn (array $t): bool => in_array($t['kind'], [TotalKind::GrandTotal->value, TotalKind::SubtotalNoVat->value], true)) !== [];
            if (! $hasGrandOrSubtotal) {
                $nodeSeq++;
                $totals[] = [
                    'node_id' => 'gge-total-'.$nodeSeq,
                    'parent_id' => null,
                    'label' => $vatRate !== null ? 'Всего по смете' : 'Итого по позициям',
                    'kind' => ($vatRate !== null ? TotalKind::GrandTotal : TotalKind::SubtotalNoVat)->value,
                    'rate' => null,
                    'value' => $totalAmount,
                    'chapter_number' => null,
                    'source_location' => 'gge:items:sum',
                ];
            }
        }

        $guid = is_string($payload['guid'] ?? null) && $payload['guid'] !== '' ? $payload['guid'] : null;
        $objectName = is_string($payload['object_name'] ?? null) && trim($payload['object_name']) !== ''
            ? trim($payload['object_name'])
            : null;
        $schemaVersion = is_string($payload['schema_version'] ?? null) ? $payload['schema_version'] : null;

        return [
            'ordinal' => 1,
            'estimate_number' => null,
            'currency' => 'RUB',
            'source_sheet_name' => $filename,
            'source_row_start' => 1,
            'source_row_end' => $rowIndex,
            'source_page_start' => null,
            'source_page_end' => null,
            'total_amount' => $totalAmount,
            'passport' => $this->makePassport(
                estimateType: $estimateType,
                formVariant: $formVariant,
                calcMethod: $calcMethod,
                taxRegime: $taxRegime,
                vatRate: $vatRate,
                compensationAmount: null,
                baseYear: null,
                priceLevel: null,
                regulatoryBase: null,
                objectName: $objectName,
                software: 'ГГЭ XML '.($schemaVersion ?? $family),
                laborWorkers: $laborWorkers,
                laborMachinists: $laborMachinists,
                rowsExpected: $itemCount,
                estimateGuid: $guid,
            ),
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return AttachedRow
     */
    private function mapGgeItem(
        int $rowIndex,
        array $item,
        string $family,
        bool $isVor,
        string $sourceLocation,
        ?string &$laborWorkers,
        ?string &$laborMachinists,
    ): array {
        $qty = $this->normalizeScale(is_scalar($item['quantity'] ?? null) ? (string) $item['quantity'] : null, self::QUANTITY_SCALE);
        $rawName = is_string($item['name'] ?? null) ? trim($item['name']) : '';
        $code = is_string($item['code'] ?? null) ? trim($item['code']) : null;
        $name = $rawName !== '' ? $rawName : ($code ?? 'Позиция');

        $laborW = $this->normalizeScale(is_scalar($item['labor_costs'] ?? null) ? (string) $item['labor_costs'] : null, self::QUANTITY_SCALE);
        if ($laborW !== null) {
            $laborWorkers = $this->bcAddDecimal($laborWorkers ?? '0', $laborW, self::QUANTITY_SCALE);
        }
        $laborM = $this->normalizeScale(is_scalar($item['machinist_labor_costs'] ?? null) ? (string) $item['machinist_labor_costs'] : null, self::QUANTITY_SCALE);
        if ($laborM !== null) {
            $laborMachinists = $this->bcAddDecimal($laborMachinists ?? '0', $laborM, self::QUANTITY_SCALE);
        }

        $unitPriceCurr = null;
        $unitPriceBase = null;
        $totalCurr = null;
        $totalBase = null;
        $equipmentCosts = null;

        if (! $isVor) {
            if ($family === 'gge_market_analysis') {
                $rawQtyFull = DecimalNormalizer::normalize(is_scalar($item['quantity'] ?? null) ? (string) $item['quantity'] : null, allowLeadingDot: true, maxExponent: 50);
                $rawCurFull = DecimalNormalizer::normalize(is_scalar($item['price_cur'] ?? null) ? (string) $item['price_cur'] : null, allowLeadingDot: true, maxExponent: 50);
                $rawBaseFull = DecimalNormalizer::normalize(is_scalar($item['price_base'] ?? null) ? (string) $item['price_base'] : null, allowLeadingDot: true, maxExponent: 50);

                if ($rawCurFull !== null && $rawQtyFull !== null) {
                    $unitPriceCurr = $this->normalizeUnitRate($rawCurFull);
                    $mulScale = max(self::INTERMEDIATE_SCALE, $this->decimalPlaces($rawQtyFull) + $this->decimalPlaces($rawCurFull));
                    $totalCurr = bcround(bcmul($rawQtyFull, $rawCurFull, $mulScale), self::MONEY_SCALE);
                    if ($qty !== null && $unitPriceCurr !== null
                        && ! ExtractionSemanticValidator::withinTolerance(ExtractionSemanticValidator::multiply($qty, $unitPriceCurr), $totalCurr, '0.00')) {
                        $unitPriceCurr = null;
                    }
                } elseif ($rawCurFull !== null) {
                    $unitPriceCurr = $this->normalizeUnitRate($rawCurFull);
                }

                if ($rawBaseFull !== null && $rawQtyFull !== null) {
                    $unitPriceBase = $this->normalizeUnitRate($rawBaseFull);
                    $mulScale = max(self::INTERMEDIATE_SCALE, $this->decimalPlaces($rawQtyFull) + $this->decimalPlaces($rawBaseFull));
                    $totalBase = bcround(bcmul($rawQtyFull, $rawBaseFull, $mulScale), self::MONEY_SCALE);
                    if ($qty !== null && $unitPriceBase !== null
                        && ! ExtractionSemanticValidator::withinTolerance(ExtractionSemanticValidator::multiply($qty, $unitPriceBase), $totalBase, '0.00')) {
                        $unitPriceBase = null;
                    }
                } elseif ($rawBaseFull !== null) {
                    $unitPriceBase = $this->normalizeUnitRate($rawBaseFull);
                }

                $transport = $this->normalizeScale(is_scalar($item['transport_cost'] ?? null) ? (string) $item['transport_cost'] : null, self::COST4_SCALE);
                $zsr = $this->normalizeScale(is_scalar($item['zsr_cost'] ?? null) ? (string) $item['zsr_cost'] : null, self::COST4_SCALE);
                if ($transport !== null || $zsr !== null) {
                    $equipmentCosts = ['transport_cost' => $transport, 'zsr_cost' => $zsr];
                }
            } else {
                $totalCurr = $this->normalizeScale(is_scalar($item['price_cur'] ?? null) ? (string) $item['price_cur'] : null, self::MONEY_SCALE);
                $totalBase = $this->normalizeScale(is_scalar($item['price_base'] ?? null) ? (string) $item['price_base'] : null, self::MONEY_SCALE);
            }
        }

        $vorFormula = is_string($item['quantity_formula'] ?? null) && trim($item['quantity_formula']) !== ''
            ? trim($item['quantity_formula'])
            : null;

        $vorProjectLink = null;
        if (is_array($item['links'] ?? null) && $item['links'] !== []) {
            $parts = [];
            foreach ($item['links'] as $link) {
                if (! is_array($link)) {
                    continue;
                }
                $segments = array_filter([
                    is_string($link['file_id'] ?? null) ? $link['file_id'] : null,
                    is_string($link['page_number'] ?? null) ? 'стр. '.$link['page_number'] : null,
                    is_string($link['property_value'] ?? null) ? $link['property_value'] : null,
                ]);
                if ($segments !== []) {
                    $parts[] = implode(' ', $segments);
                }
            }
            if ($parts !== []) {
                $vorProjectLink = implode('; ', $parts);
            }
        }

        $resources = [];
        foreach (is_array($item['resources'] ?? null) ? $item['resources'] : [] as $res) {
            if (! is_array($res)) {
                continue;
            }
            $resMap = $this->toStringMap($res);
            $resName = is_string($resMap['name'] ?? null) ? trim($resMap['name']) : '';
            $resCode = is_string($resMap['code'] ?? null) ? trim($resMap['code']) : null;
            if ($resName === '' && $resCode === null) {
                continue;
            }
            $resources[] = [
                'resource_type' => $this->mapGgeResourceType($resMap)->value,
                'code' => $resCode,
                'name' => $resName !== '' ? $resName : (string) $resCode,
                'unit' => is_string($res['unit'] ?? null) ? $res['unit'] : null,
                'quantity' => $this->normalizeScale(is_scalar($res['quantity'] ?? null) ? (string) $res['quantity'] : null, self::QUANTITY_SCALE),
                'is_deductible' => ($res['is_deductible'] ?? false) === true,
                'price_base' => $isVor ? null : $this->normalizeScale(is_scalar($res['price_base'] ?? null) ? (string) $res['price_base'] : null, self::MONEY_SCALE),
                'price_curr' => $isVor ? null : $this->normalizeScale(is_scalar($res['price_cur'] ?? null) ? (string) $res['price_cur'] : null, self::MONEY_SCALE),
                'index_code' => null,
                'index_value' => null,
                'transport_cost' => $isVor ? null : $this->normalizeScale(is_scalar($res['transport_cost'] ?? null) ? (string) $res['transport_cost'] : null, self::COST4_SCALE),
                'zsr_cost' => $isVor ? null : $this->normalizeScale(is_scalar($res['zsr_cost'] ?? null) ? (string) $res['zsr_cost'] : null, self::COST4_SCALE),
            ];
        }

        return [
            'row_index' => $rowIndex,
            'row_type' => RowType::Item->value,
            'source_position_number' => is_string($item['num'] ?? null) ? $item['num'] : null,
            'code' => $code,
            'name' => $name,
            'unit' => is_string($item['unit'] ?? null) ? $item['unit'] : null,
            'quantity' => $qty,
            'is_deductible' => ($item['is_deductible'] ?? false) === true,
            'unit_price_base' => $unitPriceBase,
            'unit_price_curr' => $unitPriceCurr,
            'index_code' => null,
            'index_value' => null,
            'total_price_base' => $totalBase,
            'total_price_curr' => $totalCurr,
            'work_type_name' => is_string($item['work_type'] ?? null) ? $item['work_type'] : null,
            'vor_formula' => $vorFormula,
            'vor_project_link' => $vorProjectLink,
            'equipment_costs' => $equipmentCosts,
            'modifiers' => [],
            'ks3_amounts' => null,
            'quality' => null,
            'source_location' => $sourceLocation,
            'resources' => $resources,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     * @return AttachedEstimate
     */
    private function mapArps(array $payload, array $meta, ?string $filename): array
    {
        $passport = is_array($payload['passport'] ?? null) ? $payload['passport'] : [];
        $rawSections = is_array($payload['sections'] ?? null) ? $payload['sections'] : [];
        $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        if ($rawItems === []) {
            throw new NativeParseException('empty_native_items', 'ARPS 1.10 document contains no items.');
        }

        $rows = [];
        $rowIndex = 0;
        $itemCount = 0;
        $lastSectionKey = null;
        $resolveSectionIdx = $this->makeSectionIndexResolver($rawSections);
        $laborWorkers = null;
        $laborMachinists = null;
        $sumCurr = '0.00';

        foreach ($rawItems as $itemIdx => $item) {
            if (! is_array($item)) {
                continue;
            }

            $explicitSecIdx = is_int($item['section_index'] ?? null) ? $item['section_index'] : null;
            $secNum = is_string($item['section_num'] ?? null) ? trim($item['section_num']) : '';
            $secName = is_string($item['section_name'] ?? null) ? trim($item['section_name']) : '';
            $hasSection = $explicitSecIdx !== null || $secNum !== '' || $secName !== '';
            $secKey = $explicitSecIdx !== null ? 'idx:'.$explicitSecIdx : 'lbl:'.$secNum.'|'.$secName;
            if ($hasSection && $secKey !== $lastSectionKey) {
                $rowIndex++;
                $secIdx = $explicitSecIdx ?? $resolveSectionIdx($secNum, $secName);
                $title = trim(($secNum !== '' ? $secNum.'. ' : '').$secName);
                $rows[] = $this->makeHeaderRow(
                    rowIndex: $rowIndex,
                    rowType: RowType::SectionHeader,
                    name: $title !== '' ? $title : 'Раздел',
                    sourceLocation: "arps:section:{$secIdx}",
                );
                $lastSectionKey = $secKey;
            }

            $rowIndex++;
            $itemCount++;

            $rawQtyFull = DecimalNormalizer::normalize(is_scalar($item['quantity'] ?? null) ? (string) $item['quantity'] : null, allowLeadingDot: true, maxExponent: 50);
            $qty = $this->normalizeScale($rawQtyFull, self::QUANTITY_SCALE);
            $rawUnitDirectFull = DecimalNormalizer::normalize(is_scalar($item['direct_cost'] ?? null) ? (string) $item['direct_cost'] : null, allowLeadingDot: true, maxExponent: 50);
            $totalDirect = $this->normalizeScale(is_scalar($item['total_direct_cost'] ?? null) ? (string) $item['total_direct_cost'] : null, self::MONEY_SCALE);
            if ($totalDirect === null && $rawQtyFull !== null && $rawUnitDirectFull !== null) {
                $mulScale = max(self::INTERMEDIATE_SCALE, $this->decimalPlaces($rawQtyFull) + $this->decimalPlaces($rawUnitDirectFull));
                $totalDirect = bcround(bcmul($rawQtyFull, $rawUnitDirectFull, $mulScale), self::MONEY_SCALE);
            }
            $unitDirect = $this->normalizeUnitRate($rawUnitDirectFull);

            // Preserve source-derived extended amount and full-precision rate consistent with AttachedEstimateContract.
            if ($qty !== null && $unitDirect !== null && $totalDirect !== null
                && ! ExtractionSemanticValidator::withinTolerance(ExtractionSemanticValidator::multiply($qty, $unitDirect), $totalDirect, '0.00')) {
                $unitDirect = null;
            }

            if ($totalDirect !== null) {
                $sumCurr = bcadd($sumCurr, $totalDirect, self::MONEY_SCALE);
            }

            $lw = $this->normalizeScale(is_scalar($item['labor_workers'] ?? null) ? (string) $item['labor_workers'] : null, self::QUANTITY_SCALE);
            if ($lw !== null && $qty !== null) {
                $laborWorkers = bcadd($laborWorkers ?? '0', bcmul($lw, $qty, self::QUANTITY_SCALE), self::QUANTITY_SCALE);
            }
            $lm = $this->normalizeScale(is_scalar($item['labor_machinists'] ?? null) ? (string) $item['labor_machinists'] : null, self::QUANTITY_SCALE);
            if ($lm !== null && $qty !== null) {
                $laborMachinists = bcadd($laborMachinists ?? '0', bcmul($lm, $qty, self::QUANTITY_SCALE), self::QUANTITY_SCALE);
            }

            $modifiers = [];
            foreach (is_array($item['coefficients'] ?? null) ? $item['coefficients'] : [] as $coef) {
                if (! is_array($coef)) {
                    continue;
                }
                $coefFields = is_array($coef['fields'] ?? null) ? $coef['fields'] : [];
                $coefVal = $this->normalizeScale(is_scalar($coefFields[5] ?? null) ? (string) $coefFields[5] : null, self::QUANTITY_SCALE);
                if ($coefVal === null) {
                    continue;
                }
                $modifiers[] = [
                    'code' => is_string($coef['code'] ?? null) ? $coef['code'] : null,
                    'value' => $coefVal,
                    'kind' => ($coef['amendment_type'] ?? null) === '1' ? 'winter' : 'correction',
                ];
            }

            $resources = [];
            foreach (is_array($item['resources'] ?? null) ? $item['resources'] : [] as $res) {
                if (! is_array($res)) {
                    continue;
                }
                $resName = is_string($res['name'] ?? null) ? trim($res['name']) : '';
                $resCode = is_string($res['code'] ?? null) ? trim($res['code']) : null;
                if ($resName === '' && $resCode === null) {
                    continue;
                }
                $resType = match ($this->scalarString($res['resource_type'] ?? null, '2')) {
                    '0' => ResourceType::Labor,
                    '1' => ResourceType::Machine,
                    default => ResourceType::Material,
                };
                $resQtyRaw = $res['quantity_total'] ?? $res['quantity'] ?? null;
                $resQty = $this->normalizeScale(is_scalar($resQtyRaw) ? (string) $resQtyRaw : null, self::QUANTITY_SCALE);
                $resPriceRaw = $res['unit_price'] ?? $res['direct_cost'] ?? null;
                $resPrice = $this->normalizeScale(is_scalar($resPriceRaw) ? (string) $resPriceRaw : null, self::MONEY_SCALE);

                $resources[] = [
                    'resource_type' => $resType->value,
                    'code' => $resCode,
                    'name' => $resName !== '' ? $resName : (string) $resCode,
                    'unit' => is_string($res['unit'] ?? null) ? $res['unit'] : null,
                    'quantity' => $resQty,
                    'is_deductible' => false,
                    'price_base' => null,
                    'price_curr' => $resPrice,
                    'index_code' => null,
                    'index_value' => null,
                    'transport_cost' => null,
                    'zsr_cost' => null,
                ];
            }

            $rows[] = [
                'row_index' => $rowIndex,
                'row_type' => RowType::Item->value,
                'source_position_number' => is_string($item['line_num'] ?? null) ? $item['line_num'] : null,
                'code' => is_string($item['code'] ?? null) ? $item['code'] : null,
                'name' => is_string($item['name'] ?? null) && trim($item['name']) !== '' ? trim($item['name']) : 'Позиция',
                'unit' => is_string($item['unit'] ?? null) ? $item['unit'] : null,
                'quantity' => $qty,
                'is_deductible' => false,
                'unit_price_base' => null,
                'unit_price_curr' => $unitDirect,
                'index_code' => null,
                'index_value' => null,
                'total_price_base' => null,
                'total_price_curr' => $totalDirect,
                'work_type_name' => null,
                'vor_formula' => null,
                'vor_project_link' => null,
                'equipment_costs' => null,
                'modifiers' => $modifiers,
                'ks3_amounts' => null,
                'quality' => null,
                'source_location' => "arps:item:{$itemIdx}",
                'resources' => $resources,
            ];
        }

        $totals = [];
        $nodeSeq = 0;
        $vatRate = null;
        $hasUsnSignal = false;
        $compensationAmount = null;
        $limitedCosts = is_array($payload['limited_costs'] ?? null) ? $payload['limited_costs'] : [];

        foreach ($limitedCosts as $limIdx => $lim) {
            if (! is_array($lim)) {
                continue;
            }
            $label = is_string($lim['name'] ?? null) ? trim($lim['name']) : '';
            if ($label === '') {
                continue;
            }
            $fields = is_array($lim['fields'] ?? null) ? $lim['fields'] : [];
            $val = $this->firstNonNull([
                $this->normalizeScale(is_scalar($fields[3] ?? null) ? (string) $fields[3] : null, self::MONEY_SCALE),
                $this->normalizeScale(is_scalar($fields[2] ?? null) ? (string) $fields[2] : null, self::MONEY_SCALE),
            ]);
            $kind = $this->classifyTotalKind($label);
            if ($kind === TotalKind::InputVatCompensation) {
                $hasUsnSignal = true;
                $compensationAmount ??= $val;
            }
            if ($kind === TotalKind::Vat) {
                $detected = $this->extractPercentFromText($label);
                if ($detected !== null) {
                    $vatRate = $this->normalizeScale($detected, self::MONEY_SCALE);
                }
            }
            $nodeSeq++;
            $totals[] = [
                'node_id' => 'arps-lim-'.$nodeSeq,
                'parent_id' => null,
                'label' => $label,
                'kind' => $kind->value,
                'rate' => $kind === TotalKind::Vat ? $vatRate : null,
                'value' => $val,
                'chapter_number' => null,
                'source_location' => "arps:limited:{$limIdx}",
            ];
        }

        $passportTotal = $this->normalizeScale(is_scalar($passport['total_cost'] ?? null) ? (string) $passport['total_cost'] : null, self::MONEY_SCALE);
        $grandTotal = $passportTotal ?? (bccomp($sumCurr, '0', self::MONEY_SCALE) !== 0 ? $sumCurr : null);

        if ($grandTotal !== null) {
            $nodeSeq++;
            $totals[] = [
                'node_id' => 'arps-total-'.$nodeSeq,
                'parent_id' => null,
                'label' => $vatRate !== null ? 'Всего по смете' : 'Итого по смете',
                'kind' => ($vatRate !== null ? TotalKind::GrandTotal : TotalKind::SubtotalNoVat)->value,
                'rate' => null,
                'value' => $grandTotal,
                'chapter_number' => null,
                'source_location' => 'arps:passport:total_cost',
            ];
        }

        $period = is_string($passport['period'] ?? null) ? trim($passport['period']) : null;
        $isAct = $period !== null && $period !== '' && $period !== '0';

        $priceLevel = is_string($passport['price_level'] ?? null) ? trim($passport['price_level']) : null;
        $baseYear = $this->extractYear($priceLevel);
        $softwareVersion = is_string($passport['software_version'] ?? null) ? $passport['software_version'] : '';
        $software = is_string($passport['software'] ?? null) && $passport['software'] !== ''
            ? trim($passport['software'].' '.$softwareVersion)
            : 'АРПС 1.10';

        return [
            'ordinal' => 1,
            'estimate_number' => is_string($passport['doc_num'] ?? null) ? $passport['doc_num'] : null,
            'currency' => 'RUB',
            'source_sheet_name' => $filename,
            'source_row_start' => 1,
            'source_row_end' => $rowIndex,
            'source_page_start' => null,
            'source_page_end' => null,
            'total_amount' => $grandTotal,
            'passport' => $this->makePassport(
                estimateType: $isAct ? EstimateType::Act : EstimateType::LocalEstimate,
                formVariant: $isAct ? EstimateFormVariant::Ks2Okud0322005 : EstimateFormVariant::Mds8135_11Col,
                calcMethod: CalcMethod::BaseIndex,
                taxRegime: $this->inferTaxRegime($vatRate, $hasUsnSignal),
                vatRate: $vatRate,
                compensationAmount: $compensationAmount,
                baseYear: $baseYear,
                priceLevel: $priceLevel,
                regulatoryBase: is_string($passport['snb'] ?? null) ? $passport['snb'] : null,
                objectName: is_string($passport['object'] ?? null) ? $passport['object'] : null,
                software: $software,
                laborWorkers: $laborWorkers,
                laborMachinists: $laborMachinists,
                rowsExpected: $itemCount,
                address: is_string($passport['address'] ?? null) ? $passport['address'] : null,
                reference: is_string($passport['basis'] ?? null) ? $passport['basis'] : null,
                contractNumber: is_string($passport['contract'] ?? null) ? $passport['contract'] : null,
                documentNumber: $isAct && is_string($passport['doc_num'] ?? null) ? $passport['doc_num'] : null,
            ),
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * @return AttachedRow
     */
    private function makeHeaderRow(int $rowIndex, RowType $rowType, string $name, string $sourceLocation): array
    {
        return [
            'row_index' => $rowIndex,
            'row_type' => $rowType->value,
            'source_position_number' => null,
            'code' => null,
            'name' => $name,
            'unit' => null,
            'quantity' => null,
            'is_deductible' => false,
            'unit_price_base' => null,
            'unit_price_curr' => null,
            'index_code' => null,
            'index_value' => null,
            'total_price_base' => null,
            'total_price_curr' => null,
            'work_type_name' => null,
            'vor_formula' => null,
            'vor_project_link' => null,
            'equipment_costs' => null,
            'modifiers' => [],
            'ks3_amounts' => null,
            'quality' => null,
            'source_location' => $sourceLocation,
            'resources' => [],
        ];
    }

    /**
     * @return AttachedPassport
     */
    private function makePassport(
        EstimateType $estimateType,
        EstimateFormVariant $formVariant,
        ?CalcMethod $calcMethod,
        ?TaxRegime $taxRegime,
        ?string $vatRate,
        ?string $compensationAmount,
        ?int $baseYear,
        ?string $priceLevel,
        ?string $regulatoryBase,
        ?string $objectName,
        ?string $software,
        ?string $laborWorkers,
        ?string $laborMachinists,
        int $rowsExpected,
        ?string $estimateGuid = null,
        ?string $address = null,
        ?string $reference = null,
        ?string $contractNumber = null,
        ?string $documentNumber = null,
    ): array {
        return [
            'estimate_type' => $estimateType->value,
            'reference' => $reference,
            'target' => null,
            'form_variant' => $formVariant->value,
            'calc_method' => $calcMethod?->value,
            'tax_regime' => $taxRegime?->value,
            'vat_rate' => $vatRate,
            'input_vat_compensation_amount' => $compensationAmount,
            'base_year' => $baseYear,
            'price_level' => $priceLevel,
            'regulatory_base' => $regulatoryBase,
            'regulatory_amendments' => null,
            'frsn_date' => null,
            'index_letter' => null,
            'estimate_guid' => $estimateGuid,
            'object_name' => $objectName,
            'address' => $address,
            'software' => $software,
            'document_number' => $documentNumber,
            'document_date' => null,
            'period_start' => null,
            'period_end' => null,
            'contract_number' => $contractNumber,
            'contract_date' => null,
            'labor_hours_workers' => $laborWorkers,
            'labor_hours_machinists' => $laborMachinists,
            'unit_scale_rub' => 1,
            'rows_expected' => $rowsExpected,
        ];
    }

    private function mapGsfxResourceType(string $rawType): ResourceType
    {
        return match ($rawType) {
            'Mat' => ResourceType::Material,
            'Mch' => ResourceType::Machine,
            'Equipment' => ResourceType::Equipment,
            'Tzr', 'Tzm' => ResourceType::Labor,
            default => ResourceType::Other,
        };
    }

    /**
     * @param  array<string, mixed>  $res
     */
    private function mapGgeResourceType(array $res): ResourceType
    {
        $rawType = strtolower(trim($this->scalarString($res['resource_type'] ?? null, 'resource')));
        if ($rawType === 'material') {
            return ResourceType::Material;
        }
        if ($rawType === 'machine') {
            return ResourceType::Machine;
        }
        if ($rawType === 'equipment') {
            return ResourceType::Equipment;
        }
        if ($rawType === 'worker') {
            return ResourceType::Labor;
        }

        $innerType = mb_strtolower(trim($this->scalarString($res['type'] ?? null)), 'UTF-8');
        $code = trim($this->scalarString($res['code'] ?? null));

        return match (true) {
            str_contains($innerType, 'труд') || str_contains($innerType, 'рабоч') || str_starts_with($code, '1-100-') => ResourceType::Labor,
            str_contains($innerType, 'маш') || str_starts_with($code, '4-100-') => ResourceType::Machine,
            str_contains($innerType, 'обор') => ResourceType::Equipment,
            str_contains($innerType, 'мат') => ResourceType::Material,
            default => ResourceType::Other,
        };
    }

    private function mapGgeSectionPriceKind(string $priceKey, string $family): TotalKind
    {
        return match ($priceKey) {
            'direct' => TotalKind::DirectCosts,
            'workers_salary', 'salary' => TotalKind::Labor,
            'machinist_salary' => TotalKind::MachinistSalary,
            'machines' => TotalKind::Machines,
            'materials' => TotalKind::Materials,
            'equipment', 'equipment_ext' => TotalKind::Equipment,
            'overhead' => TotalKind::Overhead,
            'profit' => TotalKind::Profit,
            'total' => $family === 'gge_summary_estimate' ? TotalKind::GrandTotal : TotalKind::SubtotalNoVat,
            'equipment_transport', 'building', 'mounting', 'restoration', 'commissioning', 'transport' => TotalKind::Additional,
            default => TotalKind::Other,
        };
    }

    private function classifyTotalKind(string $caption): TotalKind
    {
        $lower = mb_strtolower(trim($caption), 'UTF-8');

        return match (true) {
            str_contains($lower, 'с компенсац') || str_contains($lower, 'до выходного ндс') => TotalKind::SubtotalWithCompensation,
            str_contains($lower, 'компенсац') && str_contains($lower, 'ндс') => TotalKind::InputVatCompensation,
            str_contains($lower, 'без ндс') => TotalKind::SubtotalNoVat,
            $this->isCompositeGrandTotalLabel($lower) => TotalKind::GrandTotal,
            str_contains($lower, 'ндс') => TotalKind::Vat,
            str_contains($lower, 'непредвиден') => TotalKind::ContingencyReserve,
            str_contains($lower, 'накладн') => TotalKind::Overhead,
            str_contains($lower, 'сметн') && str_contains($lower, 'прибыл') => TotalKind::Profit,
            str_contains($lower, 'прям') && str_contains($lower, 'затрат') => TotalKind::DirectCosts,
            str_contains($lower, 'машинист') => TotalKind::MachinistSalary,
            str_contains($lower, 'оплата труда') || str_contains($lower, 'фот') => TotalKind::Labor,
            str_contains($lower, 'машин') => TotalKind::Machines,
            str_contains($lower, 'оборудован') => TotalKind::Equipment,
            str_contains($lower, 'материал') => TotalKind::Materials,
            str_contains($lower, 'возврат') => TotalKind::ReturnableInformational,
            str_contains($lower, 'лимит') || str_contains($lower, 'временн') || str_contains($lower, 'зимн') => TotalKind::Limited,
            default => TotalKind::Additional,
        };
    }

    private function isCompositeGrandTotalLabel(string $lower): bool
    {
        if (str_contains($lower, 'всего по смете')
            || str_contains($lower, 'итого по смете')
            || str_contains($lower, 'итог по смете')) {
            return true;
        }

        $hasWithVat = str_contains($lower, 'с ндс')
            || str_contains($lower, 'с учетом ндс')
            || str_contains($lower, 'с учётом ндс');

        return $hasWithVat
            && ! str_contains($lower, 'без ндс')
            && ! str_contains($lower, 'в т.ч')
            && ! str_contains($lower, 'в том числе');
    }

    /**
     * @param  array<array-key, mixed>  $rawSections
     * @return \Closure(string, string): int
     */
    private function makeSectionIndexResolver(array $rawSections): \Closure
    {
        $queues = [];
        foreach ($rawSections as $secIdx => $sec) {
            if (! is_array($sec)) {
                continue;
            }
            $secNum = is_scalar($sec['num'] ?? null) ? trim((string) $sec['num']) : '';
            $secName = is_scalar($sec['name'] ?? null) ? trim((string) $sec['name']) : '';
            $queues[$secNum.'|'.$secName][] = (int) $secIdx;
        }
        $used = [];
        $fallbackNext = 0;

        return static function (string $secNum, string $secName) use (&$queues, &$used, &$fallbackNext): int {
            $key = $secNum.'|'.$secName;
            if (isset($queues[$key]) && $queues[$key] !== []) {
                $idx = array_shift($queues[$key]);
                $used[$idx] = true;

                return $idx;
            }
            while (isset($used[$fallbackNext])) {
                $fallbackNext++;
            }
            $idx = $fallbackNext++;
            $used[$idx] = true;

            return $idx;
        };
    }

    /**
     * Reconciles leaf vs container prices per subtree so an unpriced container's child
     * falls back to that container's price while priced child subtrees take precedence.
     *
     * @param  array<int, array{kind: string, own_curr: ?string}>  $nodes
     * @param  array<int, list<int>>  $children
     * @param  array<int, true>  $visited
     */
    private function reconcileSummarySubtreeCurr(int $seq, array $nodes, array $children, array &$visited): ?string
    {
        if (isset($visited[$seq]) || ! isset($nodes[$seq])) {
            return null;
        }
        $visited[$seq] = true;
        $node = $nodes[$seq];
        $childSeqs = $children[$seq] ?? [];
        if ($childSeqs === []) {
            return $node['own_curr'];
        }

        $childSum = '0.00';
        $hasChildPrice = false;
        foreach ($childSeqs as $childSeq) {
            $childPrice = $this->reconcileSummarySubtreeCurr($childSeq, $nodes, $children, $visited);
            if ($childPrice !== null) {
                $childSum = $this->bcAddDecimal($childSum, $childPrice, self::MONEY_SCALE);
                $hasChildPrice = true;
            }
        }

        return $hasChildPrice ? $childSum : $node['own_curr'];
    }

    private function decimalPlaces(string $normalized): int
    {
        $dotPos = strpos($normalized, '.');

        return $dotPos === false ? 0 : strlen($normalized) - $dotPos - 1;
    }

    /**
     * Preserves unit rates at full source precision up to 6 fractional digits while
     * keeping at least 2 decimal places (e.g. `15000.00`, `1.2345`).
     *
     * @return numeric-string|null
     */
    private function normalizeUnitRate(?string $raw): ?string
    {
        $normalized = DecimalNormalizer::normalize($raw, allowLeadingDot: true, maxExponent: 50);
        if ($normalized === null) {
            return null;
        }

        $rounded6 = bcround($normalized, self::QUANTITY_SCALE);
        $trimmed = rtrim(rtrim($rounded6, '0'), '.');
        if (! str_contains($trimmed, '.')) {
            $formatted = $trimmed.'.00';

            return is_numeric($formatted) ? $formatted : null;
        }
        $fracLen = strlen(substr($trimmed, strpos($trimmed, '.') + 1));
        $formatted = $fracLen < 2 ? $trimmed.str_repeat('0', 2 - $fracLen) : $trimmed;

        return is_numeric($formatted) ? $formatted : null;
    }

    private function inferTaxRegime(?string $vatRate, bool $hasUsnSignal): ?TaxRegime
    {
        if ($vatRate !== null) {
            if ($this->bcCmpDecimal($vatRate, '22', self::MONEY_SCALE) === 0) {
                return TaxRegime::OsnoVat22;
            }
            if ($this->bcCmpDecimal($vatRate, '20', self::MONEY_SCALE) === 0) {
                return TaxRegime::TransitionalVat20;
            }
            if ($this->bcCmpDecimal($vatRate, '10', self::MONEY_SCALE) === 0) {
                return TaxRegime::ReducedVat10;
            }
            if ($this->bcCmpDecimal($vatRate, '5', self::MONEY_SCALE) === 0) {
                return TaxRegime::UsnVat5;
            }
            if ($this->bcCmpDecimal($vatRate, '7', self::MONEY_SCALE) === 0) {
                return TaxRegime::UsnVat7;
            }
            if ($this->bcCmpDecimal($vatRate, '0', self::MONEY_SCALE) === 0) {
                return $hasUsnSignal ? TaxRegime::UsnNoVatCompensation : TaxRegime::VatExemptNoCompensation;
            }
        }

        if ($hasUsnSignal) {
            return TaxRegime::UsnNoVatCompensation;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  AttachedPassport|null  $passport
     */
    private function resolveScreeningSubtype(string $tool, array $meta, ?array $passport): EstimateSubtype
    {
        if ($tool === 'gge-xml-parser') {
            $family = $meta['schema_family'] ?? null;

            return match ($family) {
                'gge_rim' => EstimateSubtype::LsrRim,
                'gge_bim' => EstimateSubtype::LsrBim,
                'gge_vor' => EstimateSubtype::Vor,
                'gge_market_analysis' => EstimateSubtype::MarketAnalysis,
                'gge_object_estimate', 'gge_summary_estimate', 'gge_costs_summary' => EstimateSubtype::OsSsrss,
                default => EstimateSubtype::Other,
            };
        }

        if ($tool === 'arps-110-parser') {
            return ($passport['estimate_type'] ?? null) === EstimateType::Act->value
                ? EstimateSubtype::Ks2
                : EstimateSubtype::LsrBim;
        }

        return match ($passport['calc_method'] ?? null) {
            CalcMethod::Resource->value => EstimateSubtype::LsrResource,
            CalcMethod::ResourceIndex->value => EstimateSubtype::LsrRim,
            default => EstimateSubtype::LsrBim,
        };
    }

    /**
     * @param  AttachedEstimate  $estimate
     */
    private function buildSummary(string $tool, array $estimate, int $itemCount): string
    {
        $num = $estimate['estimate_number'] ?? null;
        $total = $estimate['total_amount'] ?? null;
        $parts = [
            "Нативная смета ({$tool})",
            $num !== null && $num !== '' ? "№ {$num}" : null,
            "позиций: {$itemCount}",
            $total !== null ? "итого: {$total} RUB" : null,
        ];

        return implode(', ', array_filter($parts, static fn (?string $p): bool => $p !== null));
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: ?string, 3: string}
     */
    private function loadRepresentation(AnalysisRunSnapshot $run, ?ExecutionContext $context): array
    {
        $row = $this->inputs->nativeMetadata($run->representationId);

        if ($row === null || $row->string('kind') !== RepresentationKind::StructuredXml->value) {
            throw new NativeParseException('not_structured_xml', 'Representation is not structured_xml.');
        }

        $meta = $this->decodeJsonObject($row->nullableString('meta'));
        $tool = is_string($meta['tool'] ?? null) ? $meta['tool'] : '';
        $json = $this->representation->text(run: $run, context: $context);

        return [$tool, $meta, $row->nullableString('filename'), $json];
    }

    private function schema(): CanonicalSchema
    {
        return AttachedEstimateContract::schema();
    }

    private function isEnabled(): bool
    {
        if ($this->settings !== null) {
            return $this->settings->deterministic_native_enabled;
        }

        try {
            return app(EstimateParsingSettings::class)->deterministic_native_enabled;
        } catch (MissingSettings|QueryException) {
            return true;
        }
    }

    /**
     * @return numeric-string|null
     */
    private function normalizeScale(?string $raw, int $scale): ?string
    {
        $normalized = DecimalNormalizer::normalize($raw, allowLeadingDot: true, maxExponent: 50);
        if ($normalized === null) {
            return null;
        }

        return bcround($normalized, $scale);
    }

    private function extractYear(?string $text): ?int
    {
        if ($text === null || $text === '') {
            return null;
        }

        return preg_match('/\b(19\d{2}|20\d{2})\b/', $text, $matches) === 1 ? (int) $matches[1] : null;
    }

    private function extractPercentFromText(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*%/', $text, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/\*\s*0[.,](\d{1,2})\b/', $text, $matches) === 1) {
            return ltrim($matches[1], '0') !== '' ? (string) ((int) str_pad($matches[1], 2, '0')) : '0';
        }

        return null;
    }

    /**
     * @param  list<?string>  $candidates
     */
    private function firstNonNull(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return [];
            }

            /** @var array<string, mixed> $result */
            $result = [];
            foreach ($decoded as $k => $v) {
                if (is_string($k)) {
                    $result[$k] = $v;
                }
            }

            return $result;
        } catch (\JsonException) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toStringMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    private function scalarString(mixed $value, string $default = ''): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * @return numeric-string
     */
    private function bcAddDecimal(string $left, string $right, int $scale): string
    {
        $a = DecimalNormalizer::normalize($left, allowLeadingDot: true, maxExponent: 50) ?? '0';
        $b = DecimalNormalizer::normalize($right, allowLeadingDot: true, maxExponent: 50) ?? '0';

        return bcadd($a, $b, $scale);
    }

    private function bcCmpDecimal(string $left, string $right, int $scale): int
    {
        $a = DecimalNormalizer::normalize($left, allowLeadingDot: true, maxExponent: 50) ?? '0';
        $b = DecimalNormalizer::normalize($right, allowLeadingDot: true, maxExponent: 50) ?? '0';

        return bccomp($a, $b, $scale);
    }
}
