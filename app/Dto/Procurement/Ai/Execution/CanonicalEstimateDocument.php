<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Ai\Extraction\StitchedEstimate;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Dto\Procurement\Analyzers\Estimate\RowAttributes;
use App\Dto\Procurement\Analyzers\Estimate\RowModifier;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisTrack;
use App\Enums\Procurement\Ai\Execution\RepairDeclineReason;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateTarget;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\ModifierKind;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateAttributes;
use App\Services\Procurement\Analyzers\Estimate\Core\UnitNormalizer;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Verification\AssembledRepairTargets;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use ControLlm\Application\Schema\CanonicalJson;

/**
 * Normalized records retain source positions. The repository assigns database IDs on insert.
 *
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 */
final readonly class CanonicalEstimateDocument
{
    /** Оба пути публикации сохраняют сводные строки КС-3 вместе с обычными позициями. */
    private const array PERSISTED_ROW_TYPES = [RowType::Item->value, RowType::SummaryRow->value];

    /**
     * @param  list<string>  $positionAnchors
     * @param  array<string,mixed>  $header
     * @param  list<array<string,mixed>>  $sections
     * @param  list<array<string,mixed>>  $subsections
     * @param  list<array<string,mixed>>  $workTypes
     * @param  list<array{row_index:int,section_position:int|null,work_type_name:string|null,columns:array<string,mixed>}>  $items
     * @param  list<array{row_index:int, ...<string,mixed>}>  $resources
     * @param  list<array{source_node_id:string,source_parent_node_id:string|null, ...<string,mixed>}>  $totals
     */
    public function __construct(public array $header, public array $sections, public array $subsections, public array $workTypes, public array $items, public array $resources, public array $totals, public ?string $rawResult = null, public ?VerificationResult $verification = null,
        public array $positionAnchors = [], public bool $windowed = false, public bool $requiresCoverageReview = false) {}

    /** Вызывается после сверки всей партии. Подтверждение покрытия не снимает арифметические замечания. */
    public function withCheckedCoverage(?string $confidence): self
    {
        $exact = $confidence === 'exact';
        // Без точного манифеста эти сигналы не блокируют запись, но запрещают автоактивацию.
        // cost_coverage_unverified: суммы позиций в другом уровне цен, денежная сверка полноты невозможна.
        $lossSignal = ! $exact && ($this->verification?->hasCode('numbering_gap') || $this->verification?->hasCode('completeness_mismatch')
            || $this->verification?->hasCode('missing_prices') || $this->verification?->hasCode('cost_coverage_unverified'));
        // A new publication from a legacy representation still lacks coverage evidence.
        $confidence ??= 'unknown';
        $header = $this->header;
        $raw = $header['validation_notes'] ?? null;
        $notes = is_string($raw) ? json_decode($raw, true) : [];
        $notes = is_array($notes) ? $notes : [];
        $notes['coverage_confidence'] = $confidence;
        if ($confidence === 'unknown' || $lossSignal) {
            $notes['needs_review'] = true;
        }
        if ($exact) {
            // До проверки собранного документа attached-ветка всегда помечает покрытие как неизвестное.
            if (($header['validation_status'] ?? null) === 'valid_unverified_coverage') {
                $header['validation_status'] = 'valid';
            }
            unset($notes['coverage_note']);
            if (($notes[0] ?? null) === AttachedEstimateContract::COVERAGE_NOTE) {
                unset($notes[0]);
            }
        } elseif (($header['validation_status'] ?? null) === 'valid') {
            $header['validation_status'] = 'valid_unverified_coverage';
        }
        $header['validation_notes'] = CanonicalJson::encode($notes);

        return new self($header, $this->sections, $this->subsections, $this->workTypes, $this->items, $this->resources, $this->totals,
            $this->rawResult, $this->verification, $this->positionAnchors, $this->windowed, requiresCoverageReview: $lossSignal);
    }

    /**
     * @param  array<string, mixed>  $reviewMetadata
     */
    public static function fromStitched(
        StitchedEstimate $estimate,
        ?int $procurementId,
        ?int $platformId,
        ?string $analysisTrack = null,
        ?int $reaskAttempts = null,
        ?string $reaskReason = null,
        ?VerificationResult $verificationResult = null,
        ?VerificationContext $verificationContext = null,
        array $reviewMetadata = [],
    ): self {
        $run = $estimate->plan->run;
        $chunks = [];
        foreach ([...array_values($estimate->rowChunks), ...array_values($estimate->totalChunks)] as $ids) {
            foreach ($ids as $id) {
                $chunks[$id->value] = $id->value;
            }
        }
        $reconciledSet = array_flip($estimate->reconciledBoundaries);
        $passportInput = $estimate->passport ?? [];
        $calcMethod = is_string($passportInput['calc_method'] ?? null) ? $passportInput['calc_method'] : self::inferCalcMethod($estimate->rows);
        $taxRegime = is_string($passportInput['tax_regime'] ?? null) ? $passportInput['tax_regime'] : self::inferTaxRegime($estimate->totals);
        $formVariant = is_string($passportInput['form_variant'] ?? null) ? $passportInput['form_variant'] : null;
        $estimateNumber = $estimate->estimateNumber ?? (is_string($passportInput['estimate_number'] ?? null) ? $passportInput['estimate_number'] : null);
        $totalAmount = self::resolveStitchedTotalAmount($estimate->totals);

        $sourcePageStart = $sourcePageEnd = null;
        if ($estimate->plan->required instanceof PageRange) {
            $sourcePageStart = $estimate->plan->required->start + 1;
            $sourcePageEnd = $estimate->plan->required->end;
        } else {
            $pages = array_map(static fn (AnchoredEstimateRow $row): int => $row->page_index + 1, $estimate->rows);
            $sourcePageStart = min($pages);
            $sourcePageEnd = max($pages);
        }

        $passportData = array_filter([
            ...$passportInput,
            'form_variant' => $formVariant,
            'calc_method' => $calcMethod,
            'tax_regime' => $taxRegime,
        ], static fn (mixed $value): bool => $value !== null);
        $passportJson = $passportData === [] ? null : CanonicalJson::encode($passportData);

        if ($verificationResult === null) {
            $verifiable = VerifiableEstimate::fromStitched(
                estimate: $estimate,
                passportOverrides: $passportData,
                totalAmount: $totalAmount,
                analysisTrack: $analysisTrack,
            );
            $arithmeticCtx = $verificationContext ?? new VerificationContext(
                overrideLineToleranceRub: $run->recipe->arithmetic?->roundingTolerance,
                overrideCoefficientToleranceRub: $run->recipe->arithmetic?->coefficientTolerance,
            );
            $verificationResult = (new EstimateArithmeticVerifier)->verify($verifiable, $arithmeticCtx);
        }

        [$validationStatus, $validationNotes] = self::resolvePublicationValidation(
            verificationResult: $verificationResult,
            analysisTrack: $analysisTrack,
            reaskAttempts: $reaskAttempts,
            reaskReason: $reaskReason,
            deterministicNative: true,
            includeCoverageNote: false,
            assembled: AssembledRepairTargets::windows($estimate->plan),
            reviewMetadata: $reviewMetadata,
        );

        $header = [
            'uuid' => ProcessUuid::derived('published-estimate:'.$run->id->value.':'.$estimate->plan->estimateOrdinal)->value,
            'analysis_id' => null, 'analysis_run_id' => $run->id->value, 'document_version_id' => $run->documentVersionId,
            'procurement_id' => $procurementId, 'platform_id' => $platformId,
            'ordinal' => $estimate->plan->estimateOrdinal, 'currency' => $estimate->plan->run->recipe->currency,
            'estimate_number' => $estimateNumber,
            'total_amount' => $totalAmount,
            'calc_method' => $calcMethod,
            'tax_regime' => $taxRegime,
            'passport' => $passportJson,
            'source_page_start' => $sourcePageStart,
            'source_page_end' => $sourcePageEnd,
            'rows_expected' => ($estimate->plan->required instanceof RowRange && $run->source === null) || ($estimate->plan->required instanceof PositionRange && $run->source?->positions?->confidence === 'exact')
                ? $estimate->plan->required->end - $estimate->plan->required->start : null,
            'validation_status' => $validationStatus,
            'validation_notes' => $validationNotes,
            ...self::provenance($estimate, array_values($chunks), null),
        ];
        $sectionPosition = $subsectionPosition = null;
        $positionAnchors = [];
        $sectionRows = $subsectionRows = $resources = $itemRows = $workTypeRows = [];
        foreach ($estimate->rows as $anchored) {
            $row = $anchored->row;
            $provenance = self::provenance(
                $estimate,
                array_map(static fn ($id): string => $id->value, $estimate->rowChunks[$anchored->source_anchor]),
                $anchored->source_anchor,
                isset($reconciledSet[$anchored->source_anchor]),
            );
            if ($row->row_type === RowType::SectionHeader) {
                $sectionRows[] = ['parent_id' => null, 'position' => $row->row_index,
                    'title' => $row->name, ...$provenance];
                $sectionPosition = $row->row_index;
                $subsectionPosition = null;

                continue;
            }
            if ($row->row_type === RowType::SubsectionHeader) {
                $subsectionRows[] = ['parent_position' => $sectionPosition,
                    'position' => $row->row_index, 'title' => $row->name, ...$provenance];
                $subsectionPosition = $row->row_index;

                continue;
            }
            if (! in_array($row->row_type->value, self::PERSISTED_ROW_TYPES, true)) {
                continue;
            }

            // Подытоги и сводные строки не подтверждают позиции локальной сметы.
            // Исключение — КС-3, где сами строки справки имеют тип summary_row.
            if ($row->row_type === RowType::Item || ($passportInput['estimate_type'] ?? null) === 'ks3') {
                $positionAnchors[] = $anchored->source_anchor;
            }
            $attributes = EstimateAttributes::itemAttributes($row);
            foreach (['attributes', 'quality'] as $key) {
                if (($attributes[$key] ?? null) !== null) {
                    $attributes[$key] = CanonicalJson::encode($attributes[$key]);
                }
            }
            $itemRows[] = ['columns' => [...$attributes, ...$provenance], 'row_index' => $row->row_index,
                'section_position' => $subsectionPosition ?? $sectionPosition, 'work_type_name' => $row->work_type_name];
            foreach ($row->resources as $resource) {
                $resources[] = ['row_index' => $row->row_index, 'resource_type' => $resource->resource_type->value,
                    'code' => $resource->code, 'name' => $resource->name, 'unit' => $resource->unit,
                    ...UnitNormalizer::normalize($resource->unit), 'quantity' => $resource->quantity,
                    'price_base' => $resource->price_base, 'price_curr' => $resource->price_curr,
                    'index_code' => $resource->index_code, 'index_value' => $resource->index_value,
                    'is_deductible' => $resource->is_deductible,
                    'transport_cost' => $resource->transport_cost, 'zsr_cost' => $resource->zsr_cost, ...$provenance];
            }
            if ($row->work_type_name !== null && $row->work_type_name !== '' && ! isset($workTypeRows[$row->work_type_name])) {
                $workTypeRows[$row->work_type_name] = ['position' => $row->row_index, 'title' => $row->work_type_name];
            }
        }

        $header['rows_extracted'] = count($itemRows);
        $totalRows = [];
        foreach ($estimate->totals as $position => $node) {
            $totalRows[] = ['position' => $position, 'label' => $node->label, 'kind' => $node->kind?->value,
                'rate' => $node->rate, 'amount' => $node->value, 'chapter_number' => $node->chapter_number,
                'source_node_id' => $node->node_id, 'source_parent_node_id' => $node->parent_id,
                ...self::provenance($estimate, array_map(static fn ($id): string => $id->value, $estimate->totalChunks[$node->node_id]), $node->source_anchor)];
        }

        return new self($header, $sectionRows, $subsectionRows, array_values($workTypeRows), $itemRows, $resources, $totalRows, CanonicalJson::encode($estimate->payload()), $verificationResult, $positionAnchors, windowed: true);
    }

    /**
     * @param  AttachedEstimate  $estimate
     * @param  array{source_blob_sha256:string,remote_job_id:string,output_hash:string}  $source
     * @param  array{
     *     slice_receipts?: list<array<string, mixed>>,
     *     row_provenance?: array<int|string, array<int|string, int>>,
     *     total_provenance?: array<int|string, array<int|string, int>>
     * }  $sliceProvenance
     * @param  array<string, mixed>  $reviewMetadata
     */
    public static function fromAttached(
        AnalysisRunSnapshot $run,
        array $estimate,
        array $source,
        ?int $procurement,
        ?int $platform,
        array $sliceProvenance = [],
        ?string $analysisTrack = null,
        ?int $reaskAttempts = null,
        ?string $reaskReason = null,
        ?VerificationResult $verificationResult = null,
        ?VerificationContext $verificationContext = null,
        array $reviewMetadata = [],
    ): self {
        return self::mapEstimateArray(
            run: $run,
            estimate: $estimate,
            source: $source,
            procurement: $procurement,
            platform: $platform,
            deterministicNative: false,
            sliceProvenance: $sliceProvenance,
            analysisTrack: $analysisTrack,
            reaskAttempts: $reaskAttempts,
            reaskReason: $reaskReason,
            verificationResult: $verificationResult,
            verificationContext: $verificationContext,
            reviewMetadata: $reviewMetadata,
        );
    }

    /**
     * @param  AttachedEstimate  $estimate
     * @param  array<string, mixed>  $source
     */
    public static function fromNative(
        AnalysisRunSnapshot $run,
        array $estimate,
        array $source,
        ?int $procurement,
        ?int $platform,
        ?VerificationResult $verificationResult = null,
    ): self {
        return self::mapEstimateArray(
            run: $run,
            estimate: $estimate,
            source: ['provenance_kind' => 'deterministic_native', 'representation_hash' => $run->representationHash->hex, ...$source],
            procurement: $procurement,
            platform: $platform,
            deterministicNative: true,
            analysisTrack: AnalysisTrack::Track1Native->value,
            reaskAttempts: 0,
            reaskReason: null,
            verificationResult: $verificationResult,
        );
    }

    /**
     * @param  AttachedEstimate  $estimate
     * @param  array<string, mixed>  $source
     */
    public static function fromRegion(AnalysisRunSnapshot $run, array $estimate, array $source, ?int $procurement, ?int $platform): self
    {
        $evidence = $source['resource_evidence'] ?? [];
        unset($source['resource_evidence']);
        $document = self::mapEstimateArray($run, $estimate, $source, $procurement, $platform, deterministicNative: false);
        if ($evidence === [] && $document->resources === []) {
            return $document;
        }
        // В таблице ресурсов есть единичные цены. Напечатанные суммы и номер
        // относятся к конкретной строке источника и не увеличивают итог сметы.
        $resources = [];
        foreach ($document->resources as $resource) {
            $raw = $resource['analysis_provenance'] ?? null;
            $provenance = is_string($raw) ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR) : null;
            $address = is_array($provenance) ? ($provenance['source_address'] ?? null) : null;
            if (! is_array($provenance) || ! is_string($address) || ! is_array($evidence) || ! is_array($evidence[$address] ?? null)) {
                throw new \InvalidArgumentException('Missing region resource source.');
            }
            $resource['analysis_provenance'] = CanonicalJson::encode($provenance + $evidence[$address]);
            unset($evidence[$address]);
            $resources[] = $resource;
        }
        if ($evidence !== []) {
            throw new \InvalidArgumentException('Unbound region resource source.');
        }

        return new self($document->header, $document->sections, $document->subsections, $document->workTypes,
            $document->items, $resources, $document->totals, $document->rawResult, $document->verification, $document->positionAnchors);
    }

    /**
     * @param  AttachedEstimate  $estimate
     * @param  array<string, mixed>  $source
     */
    public static function fromHybridExcel(AnalysisRunSnapshot $run, array $estimate, array $source, ?int $procurement, ?int $platform): self
    {
        return self::mapEstimateArray(
            run: $run,
            estimate: $estimate,
            source: ['provenance_kind' => 'hybrid_excel_mapper', 'representation_hash' => $run->representationHash->hex, ...$source],
            procurement: $procurement,
            platform: $platform,
            deterministicNative: true,
        );
    }

    /**
     * @param  AttachedEstimate  $estimate
     * @param  array<string, mixed>  $source
     * @param  array{
     *     slice_receipts?: list<array<string, mixed>>,
     *     row_provenance?: array<int|string, array<int|string, int>>,
     *     total_provenance?: array<int|string, array<int|string, int>>
     * }  $sliceProvenance
     * @param  array<string, mixed>  $reviewMetadata
     */
    private static function mapEstimateArray(
        AnalysisRunSnapshot $run,
        array $estimate,
        array $source,
        ?int $procurement,
        ?int $platform,
        bool $deterministicNative,
        array $sliceProvenance = [],
        ?string $analysisTrack = null,
        ?int $reaskAttempts = null,
        ?string $reaskReason = null,
        ?VerificationResult $verificationResult = null,
        ?VerificationContext $verificationContext = null,
        array $reviewMetadata = [],
    ): self {
        /** @var array<string, string> $resourceSourceLocations */
        $resourceSourceLocations = [];
        if (is_array($source['resource_source_locations'] ?? null)) {
            foreach ($source['resource_source_locations'] as $key => $location) {
                if (is_string($key) && is_string($location) && $location !== '') {
                    $resourceSourceLocations[$key] = $location;
                }
            }
        }
        unset($source['resource_source_locations']);
        /** @var array<string, array{reason: string, sheet?: string, row?: int}> $rowDiagnosticsByLocation */
        $rowDiagnosticsByLocation = [];
        if (is_array($source['row_diagnostics'] ?? null)) {
            foreach ($source['row_diagnostics'] as $diag) {
                if (is_array($diag)
                    && is_string($diag['source_location'] ?? null)
                    && $diag['source_location'] !== ''
                    && is_string($diag['reason'] ?? null)
                    && $diag['reason'] !== '') {
                    $rowDiagnosticsByLocation[$diag['source_location']] = [
                        'reason' => $diag['reason'],
                        ...(is_string($diag['sheet'] ?? null) ? ['sheet' => $diag['sheet']] : []),
                        ...(is_int($diag['row'] ?? null) ? ['row' => $diag['row']] : []),
                    ];
                }
            }
        }
        unset($source['row_diagnostics']);
        /** @var array<string, array<string, mixed>> $extraRowAttributesByLocation */
        $extraRowAttributesByLocation = [];
        if (is_array($source['row_attributes'] ?? null)) {
            foreach ($source['row_attributes'] as $location => $attrs) {
                if (is_string($location) && $location !== '' && is_array($attrs) && $attrs !== []) {
                    $cleanAttrs = [];
                    foreach ($attrs as $k => $v) {
                        if (is_string($k) && $k !== '') {
                            $cleanAttrs[$k] = $v;
                        }
                    }
                    if ($cleanAttrs !== []) {
                        $extraRowAttributesByLocation[$location] = $cleanAttrs;
                    }
                }
            }
        }
        unset($source['row_attributes']);

        /** @var array<int, array<string, mixed>> $sliceReceipts */
        $sliceReceipts = [];
        foreach ($sliceProvenance['slice_receipts'] ?? [] as $entry) {
            if (is_int($entry['slice_index'] ?? null)) {
                $sliceReceipts[$entry['slice_index']] = $entry;
            }
        }
        if (! is_int($estimate['ordinal'])) {
            throw new \InvalidArgumentException('An estimate ordinal must be an integer.');
        }
        $estimateOrdinalKey = (string) $estimate['ordinal'];
        $rowSliceMap = $sliceProvenance['row_provenance'][$estimateOrdinalKey] ?? [];
        $totalSliceMap = $sliceProvenance['total_provenance'][$estimateOrdinalKey] ?? [];

        $provenance = static function (?string $location, ?int $sliceIndex = null) use ($run, $source, $sliceReceipts): array {
            $effectiveSource = $source;
            if (isset($source['source_addresses']) && is_array($source['source_addresses'])) {
                $effectiveSource['source_address'] = $source['source_addresses'][$location ?? ''] ?? null;
                unset($effectiveSource['source_addresses']);
            }
            if ($sliceIndex !== null && isset($sliceReceipts[$sliceIndex])) {
                $sliceReceipt = $sliceReceipts[$sliceIndex];
                $effectiveSource = [
                    ...$source,
                    'slice_index' => $sliceIndex,
                    'physical_call_id' => $sliceReceipt['physical_call_id'] ?? null,
                    'remote_job_id' => $sliceReceipt['remote_job_id'] ?? ($source['remote_job_id'] ?? null),
                    'output_hash' => $sliceReceipt['output_hash'] ?? ($source['output_hash'] ?? null),
                ];
            } elseif ($sliceReceipts !== [] && $location === null) {
                $effectiveSource['slice_receipts'] = array_values($sliceReceipts);
            }

            return [
                'analysis_provenance' => CanonicalJson::encode([
                    'analysis_run_id' => $run->id->value, 'document_version_id' => $run->documentVersionId,
                    'recipe_hash' => $run->recipe->hash->hex, ...$effectiveSource, 'source_location' => $location,
                ]),
                'analysis_provenance_schema_version' => 2,
            ];
        };
        $positionAnchors = [];
        $sections = $subsections = $workTypeRows = $items = $resources = $totals = [];
        $section = $subsection = null;
        foreach ($estimate['rows'] as $row) {
            $index = $row['row_index'];
            if (! is_int($index)) {
                throw new \InvalidArgumentException('Canonical attached row index must be an integer.');
            }
            $rowSliceIndex = $rowSliceMap[$index] ?? $rowSliceMap[(string) $index] ?? null;
            $evidence = $provenance($row['source_location'], $rowSliceIndex);
            if ($row['row_type'] === 'section_header') {
                $sections[] = ['parent_id' => null, 'position' => $index, 'title' => $row['name'], ...$evidence];
                $section = $index;
                $subsection = null;

                continue;
            }
            if ($row['row_type'] === 'subsection_header') {
                $subsections[] = ['parent_position' => $section, 'position' => $index, 'title' => $row['name'], ...$evidence];
                $subsection = $index;

                continue;
            }
            if (! in_array($row['row_type'], self::PERSISTED_ROW_TYPES, true)) {
                continue;
            }
            if ($row['row_type'] === RowType::Item->value || ($estimate['passport']['estimate_type'] ?? null) === 'ks3') {
                $positionAnchors[] = $row['source_location'];
            }
            $equipment = $row['equipment_costs'] ?? null;
            $ks3 = $row['ks3_amounts'] ?? null;
            $modifiers = array_map(
                static fn (array $modifier): RowModifier => new RowModifier(
                    name: $modifier['code'] ?? $modifier['value'],
                    kind: $modifier['kind'] !== null ? ModifierKind::tryFrom($modifier['kind']) : null,
                    code: $modifier['code'],
                    value: $modifier['value'],
                ),
                $row['modifiers'] ?? [],
            );
            $attributesArray = EstimateAttributes::rowAttributes(new RowAttributes(
                modifiers: $modifiers,
                amount_since_start: $ks3['since_start'] ?? null,
                amount_since_year_start: $ks3['since_year_start'] ?? null,
                amount_reporting_period: $ks3['reporting_period'] ?? null,
                is_deductible: $row['is_deductible'] ?? false,
                vor_formula: EstimateAttributes::resolveVorFormula($row['vor_formula'] ?? null, $row['quantity_formula'] ?? null),
                vor_project_link: $row['vor_project_link'] ?? null,
                equipment_transport_cost: $equipment['transport_cost'] ?? null,
                equipment_zsr_cost: $equipment['zsr_cost'] ?? null,
            ));
            if (isset($extraRowAttributesByLocation[$row['source_location']])) {
                $attributesArray = array_merge($attributesArray ?? [], $extraRowAttributesByLocation[$row['source_location']]);
            }
            $workTypeName = isset($row['work_type_name']) && trim($row['work_type_name']) !== '' ? $row['work_type_name'] : null;
            if ($workTypeName !== null && ! isset($workTypeRows[$workTypeName])) {
                $workTypeRows[$workTypeName] = ['position' => $index, 'title' => $workTypeName];
            }
            $qualityPayload = [];
            if (isset($row['quality'])) {
                $qualityPayload['model'] = $row['quality'];
            }
            if (isset($rowDiagnosticsByLocation[$row['source_location']])) {
                $diag = $rowDiagnosticsByLocation[$row['source_location']];
                $qualityPayload['validator'] = [
                    'reasons' => [$diag['reason']],
                    'notes' => [
                        sprintf(
                            'Track 2a deterministic row diagnostic (%s) at %s',
                            $diag['reason'],
                            $row['source_location'],
                        ),
                    ],
                ];
            }
            $items[] = ['row_index' => $index, 'section_position' => $subsection ?? $section, 'work_type_name' => $workTypeName, 'columns' => [
                'name' => $row['name'], 'code' => $row['code'] ?? null, 'unit' => $row['unit'] ?? null,
                ...UnitNormalizer::normalize($row['unit'] ?? null),
                'quantity' => $row['quantity'] ?? null,
                'unit_price_base' => $row['unit_price_base'] ?? null, 'unit_price_curr' => $row['unit_price_curr'] ?? null,
                'total_price_base' => $row['total_price_base'] ?? null, 'total_price_curr' => $row['total_price_curr'] ?? null,
                'index_code' => $row['index_code'] ?? null, 'index_value' => $row['index_value'] ?? null,
                'source_position_number' => $row['source_position_number'] ?? null,
                'attributes' => $attributesArray === null ? null : CanonicalJson::encode($attributesArray),
                'quality' => $qualityPayload === [] ? null : CanonicalJson::encode($qualityPayload),
                ...$evidence,
            ]];
            foreach ($row['resources'] ?? [] as $resIdx => $resource) {
                $resourceType = ResourceType::tryFrom($resource['resource_type'])
                    ?? throw new \InvalidArgumentException('Unsupported resource_type: '.$resource['resource_type']);
                $resKey = $estimate['ordinal'].':'.$index.':'.$resIdx;
                $resLocation = $resourceSourceLocations[$resKey] ?? $row['source_location'];
                $resources[] = ['row_index' => $index, 'resource_type' => $resourceType->value,
                    'name' => $resource['name'], 'code' => $resource['code'] ?? null, 'unit' => $resource['unit'] ?? null,
                    ...UnitNormalizer::normalize($resource['unit'] ?? null),
                    'quantity' => $resource['quantity'] ?? null,
                    'price_base' => $resource['price_base'] ?? null, 'price_curr' => $resource['price_curr'] ?? null,
                    'index_code' => $resource['index_code'] ?? null, 'index_value' => $resource['index_value'] ?? null,
                    'is_deductible' => $resource['is_deductible'] ?? false,
                    'transport_cost' => $resource['transport_cost'] ?? null, 'zsr_cost' => $resource['zsr_cost'] ?? null, ...$provenance($resLocation, $rowSliceIndex)];
            }
        }
        foreach ($estimate['totals'] as $position => $node) {
            $rawKind = $node['kind'] ?? null;
            $kind = $rawKind !== null ? (TotalKind::tryFrom($rawKind)
                ?? throw new \InvalidArgumentException('Unsupported total kind: '.$rawKind))->value : null;
            $totalSliceIndex = $totalSliceMap[$node['node_id']] ?? null;
            $totals[] = ['position' => $position, 'label' => $node['label'], 'kind' => $kind,
                'rate' => $node['rate'] ?? null, 'amount' => $node['value'], 'chapter_number' => $node['chapter_number'] ?? null,
                'source_node_id' => $node['node_id'], 'source_parent_node_id' => $node['parent_id'], ...$provenance($node['source_location'], $totalSliceIndex)];
        }
        $passport = $estimate['passport'] ?? null;
        $passportJson = null;
        if ($passport !== null) {
            $rawTarget = $passport['target'] ?? null;
            $target = $rawTarget !== null ? (EstimateTarget::tryFrom($rawTarget)
                ?? throw new \InvalidArgumentException('Unsupported estimate target: '.$rawTarget))->value : null;
            $passportJson = CanonicalJson::encode(array_filter([
                'type' => $passport['estimate_type'],
                'reference' => $passport['reference'] ?? null,
                'target' => $target,
                'form_variant' => $passport['form_variant'],
                'calc_method' => $passport['calc_method'],
                'tax_regime' => $passport['tax_regime'],
                'vat_rate' => $passport['vat_rate'],
                'input_vat_compensation_amount' => $passport['input_vat_compensation_amount'],
                'base_year' => $passport['base_year'],
                'price_level' => $passport['price_level'],
                'regulatory_base' => $passport['regulatory_base'],
                'regulatory_amendments' => $passport['regulatory_amendments'],
                'frsn_date' => $passport['frsn_date'],
                'index_letter' => $passport['index_letter'],
                'estimate_guid' => $passport['estimate_guid'],
                'object_name' => $passport['object_name'],
                'address' => $passport['address'],
                'generator' => $passport['software'],
                'document_number' => $passport['document_number'],
                'document_date' => $passport['document_date'],
                'period_start' => $passport['period_start'],
                'period_end' => $passport['period_end'],
                'contract_number' => $passport['contract_number'],
                'contract_date' => $passport['contract_date'],
                'labor_hours_workers' => $passport['labor_hours_workers'],
                'labor_hours_machinists' => $passport['labor_hours_machinists'],
                'unit_scale_rub' => $passport['unit_scale_rub'],
                'rows_expected' => $passport['rows_expected'],
            ], static fn (mixed $value): bool => $value !== null));
        }
        if ($verificationResult === null) {
            $arithmeticCtx = $verificationContext ?? new VerificationContext(
                overrideLineToleranceRub: $run->recipe->arithmetic?->roundingTolerance,
                overrideCoefficientToleranceRub: $run->recipe->arithmetic?->coefficientTolerance,
            );
            $verificationResult = (new EstimateArithmeticVerifier)->verifyAttached(
                $estimate,
                $arithmeticCtx,
                $analysisTrack ?? ($deterministicNative ? AnalysisTrack::Track1Native->value : null),
            );
        }

        [$validationStatus, $validationNotes] = self::resolvePublicationValidation(
            verificationResult: $verificationResult,
            analysisTrack: $analysisTrack ?? ($deterministicNative ? AnalysisTrack::Track1Native->value : null),
            reaskAttempts: $reaskAttempts,
            reaskReason: $reaskReason,
            deterministicNative: $deterministicNative,
            includeCoverageNote: ! $deterministicNative,
            assembled: AssembledRepairTargets::slices($sliceReceipts, $estimate['ordinal']),
            reviewMetadata: $reviewMetadata,
        );

        $header = [
            'uuid' => ProcessUuid::derived('published-estimate:'.$run->id->value.':'.$estimate['ordinal'])->value,
            'analysis_id' => null, 'analysis_run_id' => $run->id->value, 'document_version_id' => $run->documentVersionId,
            'procurement_id' => $procurement, 'platform_id' => $platform,
            'ordinal' => $estimate['ordinal'], 'currency' => $estimate['currency'],
            'estimate_number' => $estimate['estimate_number'] ?? null, 'total_amount' => $estimate['total_amount'] ?? null,
            'base_year' => $passport['base_year'] ?? null,
            'price_level' => $passport['price_level'] ?? null,
            'regulatory_base' => $passport['regulatory_base'] ?? null,
            'calc_method' => $passport['calc_method'] ?? null,
            'tax_regime' => $passport['tax_regime'] ?? null,
            'labor_hours_workers' => $passport['labor_hours_workers'] ?? null,
            'labor_hours_machinists' => $passport['labor_hours_machinists'] ?? null,
            'document_number' => $passport['document_number'] ?? null,
            'document_date' => $passport['document_date'] ?? null,
            'period_start' => $passport['period_start'] ?? null,
            'period_end' => $passport['period_end'] ?? null,
            'passport' => $passportJson,
            'source_sheet_name' => $estimate['source_sheet_name'] ?? null,
            'source_row_start' => $estimate['source_row_start'] ?? null, 'source_row_end' => $estimate['source_row_end'] ?? null,
            'source_page_start' => $estimate['source_page_start'] ?? null, 'source_page_end' => $estimate['source_page_end'] ?? null,
            'rows_expected' => $deterministicNative ? ($passport['rows_expected'] ?? count($items)) : null,
            'rows_extracted' => count($items),
            'validation_status' => $validationStatus,
            'validation_notes' => $validationNotes,
            ...$provenance($estimate['rows'][0]['source_location'] ?? $estimate['totals'][0]['source_location'] ?? null),
        ];

        return new self($header, $sections, $subsections, array_values($workTypeRows), $items, $resources, $totals, CanonicalJson::encode($estimate), $verificationResult, $positionAnchors);
    }

    /**
     * Evaluates terminal ReaskPolicy outcome for publication (never discarding unresolved estimates).
     *
     * @param  array<string, mixed>  $reviewMetadata
     * @return array{0: string, 1: string|null}
     */
    private static function resolvePublicationValidation(
        VerificationResult $verificationResult,
        ?string $analysisTrack,
        ?int $reaskAttempts,
        ?string $reaskReason,
        bool $deterministicNative,
        bool $includeCoverageNote,
        ?AssembledRepairTargets $assembled,
        array $reviewMetadata = [],
    ): array {
        $hasDiscrepancy = $verificationResult->hasMonetaryDiscrepancy();
        $isNonAdditiveKs3 = ($verificationResult->metadata['non_additive_with_estimates'] ?? false) === true;

        if ($hasDiscrepancy) {
            $effectiveAttempts = $reaskAttempts ?? 0;
            $decision = (new ReaskPolicy)->decide(
                $verificationResult,
                new ReaskBudgetContext(
                    reaskCount: $effectiveAttempts,
                    primaryCostUsd: null,
                    reaskEstimatedCostUsd: null,
                    analysisTrack: $analysisTrack,
                ),
            );
            $status = ($decision->terminalStatus ?? EstimateValidationStatus::ArithmeticDiscrepancyFlagged)->value;
            $notes = $decision->structuredValidationNotes ?? $verificationResult->structuredValidationNotes(
                reaskReason: $reaskReason ?? $decision->reason,
                reaskAttempts: $effectiveAttempts,
            );
            if ($assembled !== null && $verificationResult->repairTargets !== []) {
                $fragments = $assembled->fragments($verificationResult->repairTargets);
                $notes['repair_target_fragments'] = $fragments;
                $notes['verifier_version'] = EstimateArithmeticVerifier::VERSION;
                // Publication owns the assembled estimate, not the closed extraction
                // leases. Never authorize a different fragment under the last lease.
                if ($effectiveAttempts === 0 && $decision->reason === RepairDeclineReason::BudgetPricingUnavailable->value
                    && ($reaskReason === null || $reaskReason === 'reask_target_outside_range')) {
                    $reaskReason = in_array([], $fragments, true)
                        ? 'repair_target_unresolved'
                        : 'repair_requires_separate_work';
                }
            }
            if ($reaskReason !== null) {
                $notes['reask_reason'] = $reaskReason;
            }
            $notes['reask_attempts'] = $effectiveAttempts;
            $notes['status'] = $status;
            if ($includeCoverageNote) {
                $notes['coverage_note'] = AttachedEstimateContract::COVERAGE_NOTE;
            }
            $notes = array_merge($notes, $reviewMetadata);

            return [$status, CanonicalJson::encode($notes)];
        }

        if ($verificationResult->status !== EstimateValidationStatus::Valid) {
            $notes = $verificationResult->structuredValidationNotes($reaskReason, $reaskAttempts);
            if ($includeCoverageNote) {
                $notes['coverage_note'] = AttachedEstimateContract::COVERAGE_NOTE;
            }
            $notes = array_merge($notes, $reviewMetadata);

            return [$verificationResult->status->value, CanonicalJson::encode($notes)];
        }

        $status = $deterministicNative ? 'valid' : 'valid_unverified_coverage';
        if ($verificationResult->diagnostics !== [] || $isNonAdditiveKs3 || $reaskAttempts > 0 || $reaskReason !== null || $reviewMetadata !== []) {
            $notes = $verificationResult->structuredValidationNotes($reaskReason, $reaskAttempts);
            if ($includeCoverageNote) {
                $notes['coverage_note'] = AttachedEstimateContract::COVERAGE_NOTE;
            }
            $notes = array_merge($notes, $reviewMetadata);

            return [$status, CanonicalJson::encode($notes)];
        }

        return [
            $status,
            $includeCoverageNote ? CanonicalJson::encode([AttachedEstimateContract::COVERAGE_NOTE]) : null,
        ];
    }

    /**
     * @param  list<string>  $chunks
     * @return array{analysis_provenance:string,analysis_provenance_schema_version:int}
     */
    private static function provenance(StitchedEstimate $estimate, array $chunks, ?string $anchor, bool $reconciledBoundary = false): array
    {
        $payload = [
            'analysis_run_id' => $estimate->plan->run->id->value,
            'document_version_id' => $estimate->plan->run->documentVersionId,
            'recipe_hash' => $estimate->plan->run->recipe->hash->hex,
            'representation_hash' => $estimate->plan->run->representationHash->hex,
            'chunk_ids' => $chunks,
            'source_anchor' => $anchor,
        ];
        if ($reconciledBoundary) {
            $payload['reconciled_boundary'] = true;
        }

        return ['analysis_provenance' => CanonicalJson::encode($payload), 'analysis_provenance_schema_version' => 1];
    }

    /** @param list<FlatTotalNode> $totals */
    private static function resolveStitchedTotalAmount(array $totals): ?string
    {
        $candidates = [null, null, null];
        foreach ($totals as $node) {
            if ($node->value === null || $node->kind === TotalKind::ReturnableInformational) {
                continue;
            }
            if ($node->chapter_number !== null) {
                continue;
            }
            $label = mb_strtolower(trim($node->label));
            if (preg_match('/\b(раздел\w*|подраздел\w*|глав\w*|позиц\w*|материал\w*|оборудован\w*|прямые\s+затраты|накладн\w*|сметн\w*\s+прибыл\w*)\b/u', $label) === 1) {
                continue;
            }

            $isGrandLabel = in_array($label, [
                'всего по смете',
                'всего по акту',
                'всего с ндс',
                'итого с ндс',
                'всего по сводному сметному расчету',
                'всего по объектной смете',
            ], true);
            $isEstimateSubtotalLabel = in_array($label, [
                'итого по смете',
                'итого по акту',
                'итого без ндс',
                'всего без ндс',
                'итого по сводному сметному расчету',
                'итого по объектной смете',
            ], true);

            if ($node->kind === TotalKind::GrandTotal || ($isGrandLabel && ($node->kind === null || $node->kind === TotalKind::Total))) {
                $candidates[0] ??= $node->value;
            } elseif ($node->parent_id === null
                && $node->kind === TotalKind::SubtotalWithCompensation
                && ($isGrandLabel || $isEstimateSubtotalLabel || str_contains($label, 'смет') || str_contains($label, 'акт'))) {
                $candidates[1] ??= $node->value;
            } elseif ($node->parent_id === null
                && $isEstimateSubtotalLabel
                && in_array($node->kind, [null, TotalKind::Total, TotalKind::SubtotalNoVat], true)) {
                $candidates[2] ??= $node->value;
            }
        }

        return $candidates[0] ?? $candidates[1] ?? $candidates[2];
    }

    /** @param list<AnchoredEstimateRow> $rows */
    private static function inferCalcMethod(array $rows): ?string
    {
        $hasBase = false;
        $hasIndex = false;
        $hasResources = false;
        foreach ($rows as $anchored) {
            $row = $anchored->row;
            if ($row->unit_price_base !== null || $row->total_price_base !== null) {
                $hasBase = true;
            }
            if ($row->index_value !== null || $row->index_code !== null) {
                $hasIndex = true;
            }
            if ($row->resources !== []) {
                $hasResources = true;
            }
        }

        if ($hasBase && $hasResources) {
            return CalcMethod::ResourceIndex->value;
        }
        if ($hasBase || $hasIndex) {
            return CalcMethod::BaseIndex->value;
        }
        if ($hasResources) {
            return CalcMethod::Resource->value;
        }

        return null;
    }

    /** @param list<FlatTotalNode> $totals */
    private static function inferTaxRegime(array $totals): ?string
    {
        $hasCompensation = false;
        $vatRate = null;
        foreach ($totals as $node) {
            if ($node->kind === TotalKind::InputVatCompensation) {
                $hasCompensation = true;
            }
            if ($node->kind === TotalKind::Vat && $node->rate !== null && is_numeric($node->rate)) {
                $vatRate = $node->rate;
            }
        }

        if ($vatRate !== null) {
            if (bccomp($vatRate, '5', 2) === 0) {
                return TaxRegime::UsnVat5->value;
            }
            if (bccomp($vatRate, '7', 2) === 0) {
                return TaxRegime::UsnVat7->value;
            }
            if (bccomp($vatRate, '22', 2) === 0) {
                return TaxRegime::OsnoVat22->value;
            }
            if (bccomp($vatRate, '20', 2) === 0) {
                return TaxRegime::TransitionalVat20->value;
            }
            if (bccomp($vatRate, '10', 2) === 0) {
                return TaxRegime::ReducedVat10->value;
            }
        }

        return $hasCompensation ? TaxRegime::UsnNoVatCompensation->value : null;
    }
}
