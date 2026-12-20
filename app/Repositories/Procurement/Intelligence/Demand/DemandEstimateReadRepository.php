<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Demand;

use App\Dto\Procurement\Intelligence\Demand\DemandEstimateItemRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandEstimateRecord;
use App\Dto\Procurement\Intelligence\Demand\DemandEstimateResourceRecord;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Demand\EstimateSourceFormat;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Support\Numbers\DecimalNormalizer;
use AzGuard\Filament\Authorization\FilamentGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Пакетное read-only чтение смет, позиций, ресурсов, видов работ, документов,
 * представлений и прогонов анализа для построения ведомости потребности (05.1).
 *
 * Все запросы к БД сосредоточены здесь (соблюдение `scripts/check-domain-boundaries.php`),
 * выполняются константным числом batch-запросов без N+1 даже на 20+ сметах и 500+ строках.
 * Формат источника и уровень сметы выводятся из реальных колонок БД (в `prc_estimates` нет
 * колонок `source_format` и `estimate_level`).
 */
final readonly class DemandEstimateReadRepository
{
    public const string UNKNOWN_CURRENCY = 'UNKNOWN';

    private const int RESOURCE_CHUNK_SIZE = 5000;

    /**
     * Загружает текущие основные сметы закупки с полным деревом позиций и ресурсов без N+1.
     *
     * @param  Builder<Estimate>|null  $estimateScope  Серверная область видимости смет (если null — используется AzGuard `EstimateResource`).
     * @param  Builder<Document>|null  $documentScope  Серверная область видимости документов для заголовков (если null — проверяется `DocumentPermission::View`).
     * @return list<DemandEstimateRecord>
     */
    public function loadForProcurement(
        int $procurementId,
        ?Builder $estimateScope = null,
        ?Builder $documentScope = null,
        ?User $actor = null,
    ): array {
        if ($procurementId < 1) {
            return [];
        }

        if ($estimateScope === null) {
            if (! EstimateResource::canViewAny()) {
                return [];
            }

            $estimateScope = EstimateResource::ownerVisibilityQuery();
        }

        /** @var Collection<int, Estimate> $estimates */
        $estimates = (clone $estimateScope)
            ->publicPlatform()
            ->primary()
            ->where('prc_estimates.procurement_id', $procurementId)
            ->whereHas('documentVersion.document', static function (Builder $documents) use ($procurementId): void {
                $documents->whereNull('removed_at')
                    ->whereColumn('prc_documents.current_version_id', 'prc_document_versions.id')
                    ->whereRaw(
                        'NOT EXISTS (SELECT 1 FROM prc_procurement_documents pd WHERE pd.procurement_id = ? AND pd.document_id = prc_documents.id AND pd.removed_at IS NOT NULL)',
                        [$procurementId],
                    );
            })
            ->orderBy('prc_estimates.id')
            ->get([
                'prc_estimates.id',
                'prc_estimates.procurement_id',
                'prc_estimates.document_version_id',
                'prc_estimates.analysis_run_id',
                'prc_estimates.ordinal',
                'prc_estimates.estimate_number',
                'prc_estimates.total_amount',
                'prc_estimates.currency',
                'prc_estimates.validation_status',
                'prc_estimates.duplicate_of_estimate_id',
                'prc_estimates.rows_extracted',
                'prc_estimates.passport',
                'prc_estimates.analysis_provenance',
            ]);

        if ($estimates->isEmpty()) {
            return [];
        }

        $estimateIds = [];
        $versionIds = [];
        $runIds = [];
        $missingTotalIds = [];

        foreach ($estimates as $estimate) {
            $estimateId = $this->requireInt($estimate->getKey(), 'prc_estimates.id');
            $estimateIds[] = $estimateId;
            $versionIds[$estimate->document_version_id] = $estimate->document_version_id;

            if (is_string($estimate->analysis_run_id) && $estimate->analysis_run_id !== '') {
                $runIds[$estimate->analysis_run_id] = $estimate->analysis_run_id;
            }

            if ($this->normalizeDecimal($estimate->total_amount) === null) {
                $missingTotalIds[] = $estimateId;
            }
        }

        $versionMeta = $this->loadVersionDocumentMeta(array_values($versionIds));
        $documentIds = [];
        foreach ($versionMeta as $meta) {
            $documentIds[$meta['document_id']] = $meta['document_id'];
        }

        $visibleTitles = $this->loadVisibleDocumentTitles(array_values($documentIds), $documentScope, $actor);
        $representationsByVersion = $this->loadBestRepresentations(array_values($versionIds));
        $runsById = $this->loadAnalysisRuns(array_values($runIds));
        $rootFallbacks = $this->loadSingleRootTotals($missingTotalIds);
        $sectionsByEstimate = $this->loadSections($estimateIds);
        $workTypesByEstimate = $this->loadWorkTypes($estimateIds);
        $itemsByEstimate = $this->loadItemsWithResources($estimateIds, $sectionsByEstimate, $workTypesByEstimate);

        $records = [];
        foreach ($estimates as $estimate) {
            $estimateId = $this->requireInt($estimate->getKey(), 'prc_estimates.id');
            $versionId = $estimate->document_version_id;
            $docMeta = $versionMeta[$versionId] ?? null;
            $docId = $docMeta !== null ? $docMeta['document_id'] : null;
            $docExtension = $docMeta !== null ? $docMeta['extension'] : null;
            $docTitle = $docId !== null ? ($visibleTitles[$docId] ?? null) : null;

            $repr = $representationsByVersion[$versionId] ?? null;
            $run = is_string($estimate->analysis_run_id) ? ($runsById[$estimate->analysis_run_id] ?? null) : null;

            $passport = $this->decodeJson($estimate->getAttribute('passport'));
            $provenance = $this->decodeJson($estimate->getAttribute('analysis_provenance'));
            $screeningResult = $run !== null ? $run['screening_result'] : [];
            $analysisTrack = $run !== null ? $run['analysis_track'] : null;

            $passportType = $this->nullableString($passport['type'] ?? $passport['estimate_type'] ?? null);
            $formVariant = $this->nullableString($passport['form_variant'] ?? null);
            $screeningSubtype = $this->nullableString($screeningResult['estimate_subtype'] ?? null);
            $provenanceSubtype = $this->nullableString($provenance['estimate_subtype'] ?? null);
            $nonAdditive = ($passport['non_additive_with_estimates'] ?? false) === true
                || ($provenance['non_additive_with_estimates'] ?? false) === true
                || ($screeningResult['non_additive_with_estimates'] ?? false) === true;

            $estimateLevel = EstimateLevel::resolve(
                passportType: $passportType,
                formVariant: $formVariant,
                screeningSubtype: $screeningSubtype,
                provenanceSubtype: $provenanceSubtype,
                nonAdditiveWithEstimates: $nonAdditive,
            );

            $sourceFormat = EstimateSourceFormat::resolve(
                documentExtension: $docExtension,
                representationKind: $repr !== null ? $repr['kind'] : null,
                ocrPageRatio: $repr !== null ? $repr['ocr_page_ratio'] : null,
                analysisTrack: $analysisTrack,
            );

            $totalAmount = $this->normalizeDecimal($estimate->total_amount) ?? ($rootFallbacks[$estimateId] ?? null);
            $rawCurrency = is_string($estimate->currency) ? strtoupper(trim($estimate->currency)) : '';
            $currency = $rawCurrency !== '' ? $rawCurrency : self::UNKNOWN_CURRENCY;

            $estimateNumber = $this->nullableString($estimate->estimate_number);
            $title = $estimateNumber !== null && $estimateNumber !== ''
                ? "Смета №{$estimateNumber}"
                : "Смета №{$estimate->ordinal}";

            $records[] = new DemandEstimateRecord(
                id: $estimateId,
                procurementId: $procurementId,
                documentId: $docId,
                documentVersionId: $versionId,
                documentTitle: $docTitle,
                documentExtension: $docExtension,
                estimateNumber: $estimateNumber,
                title: $title,
                totalAmount: $totalAmount,
                currency: $currency,
                validationStatus: $estimate->validation_status,
                duplicateOfEstimateId: $this->nullableInt($estimate->getAttribute('duplicate_of_estimate_id')),
                estimateLevel: $estimateLevel,
                sourceFormat: $sourceFormat,
                representationKind: $repr !== null ? $repr['kind'] : null,
                ocrPageRatio: $repr !== null ? $repr['ocr_page_ratio'] : null,
                analysisTrack: $analysisTrack,
                rowsExtracted: max(0, (int) ($estimate->rows_extracted ?? 0)),
                passport: $passport,
                analysisProvenance: $provenance,
                screeningResult: $screeningResult,
                items: $itemsByEstimate[$estimateId] ?? [],
            );
        }

        return $records;
    }

    /**
     * @param  list<int>  $versionIds
     * @return array<int, array{document_id: int, extension: ?string}>
     */
    private function loadVersionDocumentMeta(array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $rows = DB::table('prc_document_versions as v')
            ->join('prc_documents as d', 'd.id', '=', 'v.document_id')
            ->whereIn('v.id', $versionIds)
            ->get(['v.id as version_id', 'd.id as document_id', 'd.extension']);

        $result = [];
        foreach ($rows as $row) {
            $versionId = $this->requireInt($row->version_id, 'prc_document_versions.id');
            $result[$versionId] = [
                'document_id' => $this->requireInt($row->document_id, 'prc_documents.id'),
                'extension' => $this->nullableString($row->extension),
            ];
        }

        return $result;
    }

    /**
     * Возвращает заголовки документов строго при наличии `DocumentPermission::View` (или явного `$documentScope`).
     *
     * @param  list<int>  $documentIds
     * @param  Builder<Document>|null  $documentScope
     * @return array<int, string>
     */
    private function loadVisibleDocumentTitles(array $documentIds, ?Builder $documentScope, ?User $actor): array
    {
        if ($documentIds === []) {
            return [];
        }

        if ($documentScope !== null) {
            $query = (clone $documentScope)
                ->procurementCatalog()
                ->whereNull('removed_at')
                ->whereIn('id', $documentIds);
        } else {
            $user = $actor ?? Auth::user();
            if (! $user instanceof User || ! $user->hasPermission(DocumentPermission::View) || ! DocumentResource::canViewAny()) {
                return [];
            }

            $query = FilamentGate::visible(
                DocumentResource::class,
                Document::query()
                    ->procurementCatalog()
                    ->whereNull('removed_at')
                    ->whereIn('id', $documentIds),
            );
        }

        /** @var Collection<int, Document> $documents */
        $documents = $query->get(['id', 'title']);

        $titles = [];
        foreach ($documents as $document) {
            $titles[$this->requireInt($document->getKey(), 'prc_documents.id')] = (string) $document->title;
        }

        return $titles;
    }

    /**
     * @param  list<int>  $versionIds
     * @return array<int, array{kind: string, ocr_page_ratio: ?float}>
     */
    private function loadBestRepresentations(array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $rows = DB::table('prc_document_representations')
            ->whereIn('document_version_id', $versionIds)
            ->orderByDesc('id')
            ->get(['id', 'document_version_id', 'kind', 'range_key', 'meta']);

        /** @var array<int, array{rank: int, id: int, kind: string, ocr_page_ratio: ?float}> $best */
        $best = [];
        foreach ($rows as $row) {
            $versionId = $this->requireInt($row->document_version_id, 'prc_document_representations.document_version_id');
            $id = $this->requireInt($row->id, 'prc_document_representations.id');
            $kind = $this->nullableString($row->kind) ?? '';
            $rangeKey = $this->nullableString($row->range_key) ?? '';
            $rank = $this->representationRank($kind, $rangeKey);

            if (isset($best[$versionId]) && ($best[$versionId]['rank'] < $rank || ($best[$versionId]['rank'] === $rank && $best[$versionId]['id'] > $id))) {
                continue;
            }

            $meta = $this->decodeJson($row->meta);
            $ocrRatio = $this->extractOcrPageRatio($meta);

            $best[$versionId] = [
                'rank' => $rank,
                'id' => $id,
                'kind' => $kind,
                'ocr_page_ratio' => $ocrRatio,
            ];
        }

        $result = [];
        foreach ($best as $versionId => $entry) {
            $result[$versionId] = [
                'kind' => $entry['kind'],
                'ocr_page_ratio' => $entry['ocr_page_ratio'],
            ];
        }

        return $result;
    }

    /**
     * @param  list<string>  $runIds
     * @return array<string, array{screening_result: array<string, mixed>, analysis_track: ?string}>
     */
    private function loadAnalysisRuns(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }

        $rows = DB::table('prc_analysis_runs')
            ->whereIn('id', $runIds)
            ->get(['id', 'screening_result', 'analysis_track']);

        $result = [];
        foreach ($rows as $row) {
            $id = $this->nullableString($row->id);
            if ($id === null) {
                continue;
            }

            $result[$id] = [
                'screening_result' => $this->decodeJson($row->screening_result),
                'analysis_track' => $this->nullableString($row->analysis_track),
            ];
        }

        return $result;
    }

    /**
     * @param  list<int>  $missingTotalIds
     * @return array<int, numeric-string>
     */
    private function loadSingleRootTotals(array $missingTotalIds): array
    {
        if ($missingTotalIds === []) {
            return [];
        }

        $rows = DB::table('prc_estimate_totals')
            ->whereIn('estimate_id', $missingTotalIds)
            ->whereNull('parent_id')
            ->groupBy('estimate_id')
            ->selectRaw('estimate_id, CASE WHEN count(*) = 1 THEN min(amount) END AS amount')
            ->get();

        $fallbacks = [];
        foreach ($rows as $row) {
            $normalized = $this->normalizeDecimal($row->amount);
            if ($normalized !== null && is_numeric($row->estimate_id)) {
                $fallbacks[(int) $row->estimate_id] = $normalized;
            }
        }

        return $fallbacks;
    }

    /**
     * @param  list<int>  $estimateIds
     * @return array<int, array<int, string>>
     */
    private function loadSections(array $estimateIds): array
    {
        $rows = DB::table('prc_estimate_sections')
            ->whereIn('estimate_id', $estimateIds)
            ->get(['id', 'estimate_id', 'title']);

        $result = [];
        foreach ($rows as $row) {
            $estimateId = $this->requireInt($row->estimate_id, 'prc_estimate_sections.estimate_id');
            $sectionId = $this->requireInt($row->id, 'prc_estimate_sections.id');
            $result[$estimateId][$sectionId] = $this->requireString($row->title);
        }

        return $result;
    }

    /**
     * @param  list<int>  $estimateIds
     * @return array<int, array<int, string>>
     */
    private function loadWorkTypes(array $estimateIds): array
    {
        $rows = DB::table('prc_estimate_work_types')
            ->whereIn('estimate_id', $estimateIds)
            ->get(['id', 'estimate_id', 'title']);

        $result = [];
        foreach ($rows as $row) {
            $estimateId = $this->requireInt($row->estimate_id, 'prc_estimate_work_types.estimate_id');
            $workTypeId = $this->requireInt($row->id, 'prc_estimate_work_types.id');
            $result[$estimateId][$workTypeId] = $this->requireString($row->title);
        }

        return $result;
    }

    /**
     * @param  list<int>  $estimateIds
     * @param  array<int, array<int, string>>  $sectionsByEstimate
     * @param  array<int, array<int, string>>  $workTypesByEstimate
     * @return array<int, list<DemandEstimateItemRecord>>
     */
    private function loadItemsWithResources(
        array $estimateIds,
        array $sectionsByEstimate,
        array $workTypesByEstimate,
    ): array {
        $itemRows = DB::table('prc_estimate_items')
            ->whereIn('estimate_id', $estimateIds)
            ->orderBy('estimate_id')
            ->orderBy('row_index')
            ->orderBy('id')
            ->get([
                'id',
                'estimate_id',
                'section_id',
                'work_type_id',
                'row_index',
                'source_position_number',
                'code',
                'name',
                'unit',
                'unit_base',
                'unit_multiplier',
                'quantity',
                'unit_price_base',
                'unit_price_curr',
                'total_price_base',
                'total_price_curr',
                'attributes',
                'quality',
                'analysis_provenance',
            ]);

        if ($itemRows->isEmpty()) {
            return [];
        }

        $itemIds = [];
        foreach ($itemRows as $row) {
            $itemIds[] = $this->requireInt($row->id, 'prc_estimate_items.id');
        }

        $resourcesByItem = $this->loadResources($itemIds);

        $byEstimate = [];
        foreach ($itemRows as $row) {
            $itemId = $this->requireInt($row->id, 'prc_estimate_items.id');
            $estimateId = $this->requireInt($row->estimate_id, 'prc_estimate_items.estimate_id');
            $sectionId = $this->nullableInt($row->section_id);
            $workTypeId = $this->nullableInt($row->work_type_id);

            $byEstimate[$estimateId][] = new DemandEstimateItemRecord(
                id: $itemId,
                estimateId: $estimateId,
                sectionId: $sectionId,
                sectionTitle: $sectionId !== null ? ($sectionsByEstimate[$estimateId][$sectionId] ?? null) : null,
                workTypeId: $workTypeId,
                workTypeTitle: $workTypeId !== null ? ($workTypesByEstimate[$estimateId][$workTypeId] ?? null) : null,
                rowIndex: $this->requireInt($row->row_index, 'prc_estimate_items.row_index'),
                sourcePositionNumber: $this->nullableString($row->source_position_number),
                code: $this->nullableString($row->code),
                name: $this->requireString($row->name),
                unit: $this->nullableString($row->unit),
                unitBase: $this->nullableString($row->unit_base),
                unitMultiplier: $this->nullableScalarString($row->unit_multiplier),
                quantity: $this->nullableScalarString($row->quantity),
                unitPriceBase: $this->nullableScalarString($row->unit_price_base),
                unitPriceCurr: $this->nullableScalarString($row->unit_price_curr),
                totalPriceBase: $this->nullableScalarString($row->total_price_base),
                totalPriceCurr: $this->nullableScalarString($row->total_price_curr),
                attributes: $this->decodeJson($row->attributes),
                quality: $this->decodeJson($row->quality),
                analysisProvenance: $this->decodeJson($row->analysis_provenance),
                resources: $resourcesByItem[$itemId] ?? [],
            );
        }

        return $byEstimate;
    }

    /**
     * @param  list<int>  $itemIds
     * @return array<int, list<DemandEstimateResourceRecord>>
     */
    private function loadResources(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        $byItem = [];
        foreach (array_chunk($itemIds, self::RESOURCE_CHUNK_SIZE) as $chunk) {
            $rows = DB::table('prc_estimate_resources')
                ->whereIn('item_id', $chunk)
                ->orderBy('item_id')
                ->orderBy('id')
                ->get([
                    'id',
                    'item_id',
                    'resource_type',
                    'is_deductible',
                    'code',
                    'name',
                    'unit',
                    'unit_base',
                    'unit_multiplier',
                    'quantity',
                    'price_base',
                    'price_curr',
                    'transport_cost',
                    'zsr_cost',
                    'analysis_provenance',
                ]);

            foreach ($rows as $row) {
                $itemId = $this->requireInt($row->item_id, 'prc_estimate_resources.item_id');
                $rawType = $this->nullableString($row->resource_type) ?? ResourceType::Other->value;
                $resourceType = ResourceType::tryFrom($rawType) ?? ResourceType::Other;

                $byItem[$itemId][] = new DemandEstimateResourceRecord(
                    id: $this->requireInt($row->id, 'prc_estimate_resources.id'),
                    itemId: $itemId,
                    resourceType: $resourceType,
                    isDeductible: (bool) $row->is_deductible,
                    code: $this->nullableString($row->code),
                    name: $this->requireString($row->name),
                    unit: $this->nullableString($row->unit),
                    unitBase: $this->nullableString($row->unit_base),
                    unitMultiplier: $this->nullableScalarString($row->unit_multiplier),
                    quantity: $this->nullableScalarString($row->quantity),
                    priceBase: $this->nullableScalarString($row->price_base),
                    priceCurr: $this->nullableScalarString($row->price_curr),
                    transportCost: $this->nullableScalarString($row->transport_cost),
                    zsrCost: $this->nullableScalarString($row->zsr_cost),
                    analysisProvenance: $this->decodeJson($row->analysis_provenance),
                );
            }
        }

        return $byItem;
    }

    private function representationRank(string $kind, string $rangeKey): int
    {
        $rangePenalty = $rangeKey === 'complete' ? 0 : 10;

        $kindRank = match ($kind) {
            RepresentationKind::StructuredXml->value => 1,
            RepresentationKind::TextGrid->value => 2,
            RepresentationKind::Text->value => 3,
            default => 4,
        };

        return $rangePenalty + $kindRank;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function extractOcrPageRatio(array $meta): ?float
    {
        $ratio = $meta['ocr_page_ratio'] ?? null;
        if (is_int($ratio) || is_float($ratio)) {
            return (float) $ratio;
        }
        if (is_string($ratio) && is_numeric($ratio)) {
            return (float) $ratio;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $this->stringKeyedArray($value);
        }

        if ($value instanceof Collection) {
            return $this->stringKeyedArray($value->all());
        }

        if (is_string($value) && $value !== '') {
            try {
                $decoded = json_decode($value, associative: true, flags: JSON_THROW_ON_ERROR);

                return is_array($decoded) ? $this->stringKeyedArray($decoded) : [];
            } catch (\JsonException) {
                return [];
            }
        }

        return [];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $values): array
    {
        $result = [];
        foreach ($values as $key => $item) {
            $result[(string) $key] = $item;
        }

        return $result;
    }

    /**
     * @return numeric-string|null
     */
    private function normalizeDecimal(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        return DecimalNormalizer::normalize((string) $value);
    }

    private function requireInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new \UnexpectedValueException("Expected integer for {$field}.");
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return $value;
    }

    private function nullableScalarString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    private function requireString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }
}
