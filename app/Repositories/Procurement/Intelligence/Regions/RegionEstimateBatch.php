<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Regions;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Tracks\Native\NativeLayout;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use ControLlm\Application\Schema\CanonicalJson;

/**
 * Вычисление вне транзакции. В транзакции скрининга и публикации только чтение
 * проверенных строк из core. Смена квитанции делает старую партию недоступной.
 *
 * @phpstan-import-type Table from RegionEstimates
 *
 * @phpstan-type Batch array{digest:string,tables:list<Table>}
 */
final readonly class RegionEstimateBatch
{
    public function __construct(private PipelineRunStateRepository $states, private AnalysisInputRepository $inputs) {}

    public function prepare(int $version, DocumentIrEnvelope $ir, string $digest): void
    {
        $tables = (new RegionEstimates)->parse($ir);
        if ($tables !== []) {
            $this->states->putDocumentVersionState($version, RegionEstimates::VERSION,
                CanonicalJson::encode(compact('digest', 'tables')), ttlDays: null);
        }
    }

    /** Сверить с хешем скрининга, даже если производную партию не восстановили из дампа. */
    public function missingForReplay(AnalysisRunSnapshot $run, DocumentIrEnvelope $ir): ?string
    {
        $digest = hash('sha256', $ir->toCanonicalJson());
        $tables = (new RegionEstimates)->parse($ir);
        $cached = CanonicalJson::encode(compact('digest', 'tables'));
        $hash = hash('sha256', $cached);
        if ($tables === [] || LedgerRow::one(<<<'SQL'
            SELECT 1 FROM prc_analysis_run_states WHERE analysis_run_id=? AND namespace=?
                AND state_key='' AND locked AND expires_at IS NULL AND payload->>'hash'=?
            SQL, [$run->id->value, RegionEstimates::VERSION, $hash]) === null) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        if ($this->states->getDocumentVersionState($run->documentVersionId, RegionEstimates::VERSION) !== null) {
            $available = $this->available($run);
            if ($available === null || CanonicalJson::hash($available) !== $hash) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }

            return null;
        }

        return $cached;
    }

    /** Вызывать перед публикацией вне транзакции core. */
    public function verifySource(AnalysisRunSnapshot $run): void
    {
        $owner = LedgerRow::one("SELECT d.procurement_id,encode(v.content_hash,'hex') AS sha
            FROM prc_document_versions v JOIN prc_documents d ON d.id=v.document_id
            WHERE v.id=? AND v.content_hash IS NOT NULL AND d.removed_at IS NULL AND d.current_version_id=v.id",
            [$run->documentVersionId]);
        if ($owner === null || app(IntelTakedownRepository::class)->isTakedownActive($owner->nullableInt('procurement_id'), $run->documentVersionId)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $ir = app(DocumentIrProof::class)->verifiedEnvelope($run->documentVersionId, $owner->string('sha'), $run->representationHash->hex);
        $batch = $this->available($run);
        if ($ir === null || $batch === null || hash('sha256', $ir->toCanonicalJson()) !== $batch['digest']
            || CanonicalJson::hash((new RegionEstimates)->parse($ir)) !== CanonicalJson::hash($batch['tables'])) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
    }

    /** @return Batch|null */
    public function available(AnalysisRunSnapshot $run): ?array
    {
        $row = LedgerRow::one("SELECT b.payload::text AS batch FROM prc_document_versions v
            JOIN prc_document_version_runtime_states b ON b.document_version_id=v.id AND b.namespace=?
            JOIN prc_document_version_runtime_states s ON s.document_version_id=v.id AND s.namespace=?
            JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id AND d.removed_at IS NULL
            WHERE v.id=? AND v.current_analysis_run_id=? AND v.analysis_generation=?
              AND d.head_generation=? AND s.expires_at IS NULL AND b.expires_at IS NULL
              AND s.payload->>'version'=v.id::text
              AND s.payload->>'prepared'=? AND s.payload->>'source'=encode(v.content_hash,'hex')
              AND s.payload->>'digest'=b.payload->>'digest'
              AND s.payload @> '{\"exact\":true,\"structure_checked\":true}'::jsonb",
            [RegionEstimates::VERSION, DocumentIrProof::KEY, $run->documentVersionId,
                ($run->basisRunId ?? $run->id)->value, $run->expectedAnalysisGeneration, $run->expectedDocumentHeadGeneration,
                $run->representationHash->hex]);
        if ($row === null) {
            return null;
        }
        /** @var Batch $batch */
        $batch = json_decode($row->string('batch'), true, flags: JSON_THROW_ON_ERROR);
        $meta = $this->inputs->extractionMetadata($run->representationId);
        $manifest = $run->source->positions ?? PositionManifest::fromMeta($meta, $run->representationHash->hex);
        if (isset($meta['position_manifest']) && $manifest === null) {
            return null;
        }
        if ($manifest?->confidence === 'exact') {
            $anchors = [];
            foreach ($batch['tables'] as $table) {
                foreach ($table['rows'] as $item) {
                    $anchors[] = self::anchor($item['address']);
                }
            }
            if (count($anchors) !== count($manifest->entries) || $manifest->missing($anchors) !== []) {
                return null;
            }
        }

        return $batch;
    }

    private static function anchor(string $address): string
    {
        // PDF-манифест нумерует только непустые строки, как buildFlowParts.
        if (preg_match('~^(page:\d+)/block:(\d+)$~D', $address, $parts)) {
            return $parts[1].':line:'.$parts[2];
        }

        return preg_replace('/^(sheet:\d+)!A(\d+):[A-Z]+\2$/D', '$1:row:$2', $address) ?? $address;
    }

    /** @param Batch $batch */
    public function pin(AnalysisRunSnapshot $run, array $batch): void
    {
        $this->states->insertRunStateIfAbsent($run->id->value, RegionEstimates::VERSION,
            CanonicalJson::encode(['hash' => CanonicalJson::hash($batch)]), ttlDays: null);
    }

    /** @return non-empty-list<CanonicalEstimateDocument> */
    public function documents(AnalysisRunSnapshot $run, ?int $procurement, ?int $platform): array
    {
        $batch = $this->available($run);
        $pin = $this->states->getRunState($run->id->value, RegionEstimates::VERSION);
        $proof = $pin === null ? null : json_decode($pin, true);
        if ($batch === null || ! is_array($proof) || CanonicalJson::hash($batch) !== ($proof['hash'] ?? null)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $regions = LedgerRow::all("SELECT r.id,r.addresses::text AS addresses FROM prc_region_runs b
            JOIN prc_analysis_regions r ON r.id=b.region_id
            WHERE b.analysis_run_id=? AND r.ir_hash=? AND r.planner=? AND r.analyzer='estimate'
            ORDER BY r.id", [$run->id->value, $batch['digest'], RegionPlanner::VERSION]);
        $estimates = $sources = [];
        foreach ($regions as $i => $region) {
            $addresses = json_decode($region->string('addresses'), true, flags: JSON_THROW_ON_ERROR);
            $index = array_search($addresses, array_column($batch['tables'], 'addresses'), true);
            if ($index === false || ! isset($batch['tables'][$index])) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $table = $batch['tables'][$index];
            $rows = $locations = $totals = $owners = $resourceLocations = $evidence = [];
            $sum = '0';
            $indexed = isset($table['rows'][0]['base_price']);
            foreach ($table['rows'] as $j => $item) {
                $anchor = self::anchor($item['address']);
                if (isset($locations[$anchor]) || ($indexed && ! isset($item['base_price'], $item['base_amount'], $item['index'], $item['code']))) {
                    throw new PublicationBlocked(BlockedReason::ChunkConflict);
                }
                $locations[$anchor] = $item['address'];
                $owners[$item['address']] = $j;
                $rows[] = [
                    ...NativeLayout::makeHeaderRow($j + 1, RowType::Item, $item['name'], $anchor),
                    'source_position_number' => $item['number'], 'unit' => $item['unit'], 'code' => $item['code'] ?? null,
                    'unit_price_base' => $item['base_price'] ?? null, 'total_price_base' => $item['base_amount'] ?? null,
                    'index_value' => $item['index'] ?? null,
                    'quantity' => $item['quantity'], 'unit_price_curr' => $item['price'] ?? null, 'total_price_curr' => $item['amount'],
                ];
                $sum = bcadd($sum, $item['amount'], 2);
            }
            foreach ($table['resources'] ?? [] as $resource) {
                $owner = $owners[$resource['owner']] ?? throw new PublicationBlocked(BlockedReason::ChunkConflict);
                $anchor = self::anchor($resource['address']);
                if (! $indexed || ! isset($rows[$owner]) || isset($locations[$anchor])) {
                    throw new PublicationBlocked(BlockedReason::ChunkConflict);
                }
                $locations[$anchor] = $resource['address'];
                $key = ($i + 1).':'.($owner + 1).':'.count($rows[$owner]['resources'] ?? []);
                $resourceLocations[$key] = $anchor;
                $evidence[$resource['address']] = ['owner_address' => $resource['owner'], 'source_position_number' => $resource['number'],
                    'total_price_base' => $resource['base_amount'], 'total_price_curr' => $resource['amount']];
                $rows[$owner]['resources'][] = ['resource_type' => ResourceType::Other->value, 'code' => $resource['code'],
                    'name' => $resource['name'], 'unit' => $resource['unit'], 'quantity' => $resource['quantity'], 'is_deductible' => false,
                    'price_base' => $resource['base_price'], 'price_curr' => null, 'index_code' => null, 'index_value' => $resource['index'],
                    'transport_cost' => null, 'zsr_cost' => null];
            }
            if (isset($table['total_address'])) {
                $location = $table['total_address'];
                $locations[$location] = $location;
                $totals[] = ['node_id' => 'region-total', 'parent_id' => null, 'label' => 'Итого по смете', 'value' => $sum,
                    'kind' => TotalKind::GrandTotal->value, 'rate' => null, 'chapter_number' => null, 'source_location' => $location];
            }
            $passport = NativeLayout::makePassport(EstimateType::LocalEstimate,
                $indexed ? EstimateFormVariant::Bim421_12Col : EstimateFormVariant::Other,
                $indexed ? CalcMethod::BaseIndex : null, null,
                null, null, null, null, null, null, null, null, null, count($rows));
            $passport['rows_expected'] = null;
            $estimates[] = ['ordinal' => $i + 1, 'estimate_number' => null, 'currency' => $run->recipe->currency,
                'source_sheet_name' => null, 'source_row_start' => null, 'source_row_end' => null,
                'source_page_start' => null, 'source_page_end' => null, 'total_amount' => $sum,
                'passport' => $passport, 'rows' => $rows, 'totals' => $totals];
            $sources[] = ['region_id' => $region->int('id'), 'ir_hash' => $batch['digest'], 'source_addresses' => $locations,
                'resource_source_locations' => $resourceLocations, 'resource_evidence' => $evidence,
                'representation_hash' => $run->representationHash->hex, 'provenance_kind' => RegionEstimates::VERSION];
        }
        if ($regions === [] || ($run->runRole === AnalysisRunRole::Default && count($regions) !== count($batch['tables']))) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        try {
            $payload = (new AttachedEstimateContract)->validateLocalPayload(['estimates' => $estimates],
                AttachedEstimateContract::schema(), $run->recipe->arithmetic);
        } catch (\InvalidArgumentException $e) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete, $e);
        }
        $documents = [];
        foreach ($payload['estimates'] as $i => $estimate) {
            $documents[] = CanonicalEstimateDocument::fromRegion($run, $estimate, $sources[$i] ?? throw new PublicationBlocked(BlockedReason::ChunkConflict),
                $procurement, $platform);
        }

        return $documents;
    }
}
