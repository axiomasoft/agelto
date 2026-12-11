<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisResultProjectionRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\IntentRepository;
use ControLlm\Application\Schema\CanonicalJson;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Services\Procurement\Extraction\Publication\EstimateWriter;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\EstimateParsingSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Level B cross-document content-hash reuse of verified completed analyses.
 *
 * Matches `(representation_hash, recipe_hash, recipe_schema_version)` across procurements/documents:
 * - `ignore`/`retain`: copies screening disposition & projection (`$0` LLM).
 * - `extract` (`published`, all estimates `valid`): materializes canonical estimates via `EstimateWriter`
 *   with `provenance_kind = 'reused_content_hash'` and `reused_from_run_id`, preserving procurement ownership.
 */
final readonly class AnalysisReuseService
{
    public const string PROVENANCE_KIND = 'reused_content_hash';

    public function __construct(
        private AnalysisRepository $analyses,
        private AnalysisResultProjectionRepository $projection,
        private AnalysisPromotionRepository $promotions,
        private EstimateWriter $writer,
        private IntentRepository $intents,
        private ProcessTransaction $transactions,
        private ?ProcurementSiblingDeduplicator $deduplicator = null,
        private ?EstimateParsingSettings $settings = null,
        private ?RunStoreRepository $runs = null,
        private ?AnalysisPlanRepository $plans = null,
    ) {}

    public function isEnabled(): bool
    {
        try {
            $settings = $this->settings ?? app(EstimateParsingSettings::class);

            return $settings->enable_content_hash_reuse;
        } catch (MissingSettings) {
            return true;
        } catch (QueryException $failure) {
            throw new PolicyUnavailableException('Unable to read analysis reuse policy from database.', previous: $failure);
        }
    }

    public function tryReuse(
        PreparedAnalysisCandidate $candidate,
        AnalysisRunSnapshot $targetRun,
        bool $forceFresh = false,
        bool $manual = false,
        ?ProcessUuid $processRunId = null,
        ?int $actorId = null,
    ): bool {
        if ($forceFresh || ! $this->isEnabled()) {
            return false;
        }

        $source = $this->findReusableSourceRun($candidate, $targetRun);
        if ($source === null) {
            return false;
        }

        $disposition = ScreeningDisposition::tryFrom($source->string('screening_disposition'));
        if ($disposition === null) {
            return false;
        }

        $sourceRunId = new ProcessUuid($source->string('id'));
        $sourceDocVersionId = $source->int('document_version_id');
        $inputMode = AnalysisInputMode::tryFrom($source->string('input_mode')) ?? $targetRun->inputMode;
        $sourceManifest = $source->nullableInt('declared_coverage_schema_version') === 2 && $source->nullableString('declared_coverage') !== null
            ? $this->analyses->getRun($sourceRunId)->source
            : null;

        $run = new AnalysisRunSnapshot(
            id: $targetRun->id,
            documentVersionId: $targetRun->documentVersionId,
            representationId: $targetRun->representationId,
            representationHash: $targetRun->representationHash,
            recipe: $targetRun->recipe,
            generation: 1,
            expectedDocumentHeadGeneration: $targetRun->expectedDocumentHeadGeneration,
            expectedAnalysisGeneration: $targetRun->expectedAnalysisGeneration,
            requestedReason: $targetRun->requestedReason,
            source: $sourceManifest,
            runRole: $targetRun->runRole,
            inputMode: $inputMode,
        );

        $screeningMeta = $this->resolveScreeningProjectionInputs($source, $disposition);
        if ($screeningMeta === null) {
            return false;
        }

        $sourceEstimates = [];
        $publicationDigest = null;
        if ($disposition === ScreeningDisposition::Extract) {
            $pubHex = $source->nullableString('pub_digest_hex');
            if ($pubHex === null) {
                return false;
            }
            $publicationDigest = new ContentHash($pubHex);
            $sourceEstimates = $this->loadCanonicalDocumentsForReuse(
                sourceRunId: $sourceRunId->value,
                sourceDocVersionId: $sourceDocVersionId,
                targetRun: $run,
                procurementId: $candidate->procurementId,
                platformId: $candidate->platformId,
            );
            if ($sourceEstimates === []) {
                return false;
            }
        }

        return $this->transactions->run(function () use (
            $candidate,
            $run,
            $source,
            $sourceRunId,
            $disposition,
            $screeningMeta,
            $sourceEstimates,
            $publicationDigest,
            $manual,
            $processRunId,
            $actorId,
        ): bool {
            $started = $this->analyses->startReusedRunLocked(
                documentId: $candidate->documentId,
                run: $run,
                reusedFromRunId: $sourceRunId,
                complexityTier: $source->nullableString('complexity_tier'),
                analysisTrack: $source->nullableString('analysis_track'),
                screeningResultJson: $source->string('screening_result'),
                screeningResultSchemaVersion: $source->int('screening_result_schema_version'),
                screeningDisposition: $disposition->value,
                manual: $manual,
            );

            if (! $started) {
                return false;
            }

            $this->intents->retirePendingLocked(
                StageCode::Screening,
                new SubjectKey(SubjectKind::DocumentVersion, $candidate->documentVersionId),
            );

            $this->projection->screening($run, $screeningMeta['stored'], $screeningMeta['document_type']);

            if ($disposition === ScreeningDisposition::Extract) {
                if ($run->inputMode !== AnalysisInputMode::AttachedDocumentDialogue) {
                    $plansRepo = $this->plans ?? app(AnalysisPlanRepository::class);
                    try {
                        $sourcePlans = $plansRepo->plans($this->analyses->getRun($sourceRunId));
                    } catch (PublicationBlocked) {
                        $sourcePlans = null;
                    }
                    if ($sourcePlans !== null) {
                        $plansRepo->copyPlansLocked($sourcePlans, $run);
                    }
                }

                foreach ($sourceEstimates as $estimate) {
                    $this->writer->writeEstimate($estimate);
                }

                $updated = DB::update(
                    "UPDATE prc_analysis_runs SET publication_status='published', publication_digest=decode(?, 'hex')
                     WHERE id=? AND publication_status='unpublished' AND generation=?",
                    [$publicationDigest->hex, $run->id->value, $run->generation],
                );
                if ($updated !== 1) {
                    throw new \LogicException('Reused analysis publication CAS failed.');
                }

                $this->promotions->activateLocked(
                    $this->analyses->getRun($run->id),
                    $publicationDigest,
                    ProcessUuid::derived('auto-publish:'.$run->id->value),
                    null,
                    $this->promotions->currentSelectionRevisionLocked($candidate->documentVersionId) + 1,
                    null,
                    'auto_initial_publish',
                );

                if ($candidate->procurementId !== null) {
                    ($this->deduplicator ?? new ProcurementSiblingDeduplicator)
                        ->deduplicateEstimatesForProcurementLocked($candidate->procurementId);
                }
            }

            if ($processRunId !== null) {
                ($this->runs ?? app(RunStoreRepository::class))->completeCreatedRunLocked(
                    runId: $processRunId,
                    eventId: ProcessUuid::derived('analysis-reuse-close:'.$processRunId->value),
                    projectionMessageId: ProcessUuid::derived('analysis-reuse-close-project:'.$processRunId->value),
                    actor: $actorId === null ? ActorKind::System : ActorKind::Operator,
                    actorId: $actorId,
                );
            }

            return true;
        });
    }

    private function findReusableSourceRun(PreparedAnalysisCandidate $candidate, AnalysisRunSnapshot $targetRun): ?LedgerRow
    {
        $expectedVerifierVersion = $targetRun->recipe->arithmetic->verifierVersion ?? EstimateArithmeticVerifier::VERSION;

        return LedgerRow::one(
            "SELECT r.*, encode(r.publication_digest, 'hex') AS pub_digest_hex
             FROM prc_analysis_runs r
             WHERE r.recipe_hash = decode(?, 'hex')
               AND r.recipe_schema_version = ?
               AND r.recipe_json->'arithmetic'->>'verifier_version' = ?
               AND r.representation_hash = decode(?, 'hex')
               AND r.document_version_id <> ?
               AND r.screening_result IS NOT NULL
               AND (
                   r.screening_disposition IN ('ignore', 'retain')
                   OR (
                       r.screening_disposition = 'extract'
                       AND r.publication_status = 'published'
                       AND r.publication_digest IS NOT NULL
                       AND EXISTS (
                           SELECT 1 FROM prc_estimates e
                           WHERE e.analysis_run_id = r.id AND e.validation_status = 'valid'
                       )
                       AND NOT EXISTS (
                           SELECT 1 FROM prc_estimates e
                           WHERE e.analysis_run_id = r.id AND e.validation_status <> 'valid'
                       )
                   )
               )
             ORDER BY (r.reused_from_run_id IS NULL) DESC, r.id DESC
             LIMIT 1",
            [
                $targetRun->recipe->hash->hex,
                AnalysisRecipe::CODEC_VERSION,
                $expectedVerifierVersion,
                $candidate->representationHash->hex,
                $candidate->documentVersionId,
            ],
        );
    }

    /**
     * @return array{stored: StoredScreeningResult, document_type: AiDocumentType}|null
     */
    private function resolveScreeningProjectionInputs(LedgerRow $source, ScreeningDisposition $disposition): ?array
    {
        try {
            $rawScreening = json_decode($source->string('screening_result'), associative: true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($rawScreening)) {
                return null;
            }
            $docTypeRaw = $rawScreening['document_type'] ?? null;
            $documentType = is_string($docTypeRaw)
                ? (AiDocumentType::tryFrom($docTypeRaw) ?? AiDocumentType::Unknown)
                : AiDocumentType::Unknown;

            $existingProjection = LedgerRow::one(
                "SELECT result::text AS result_json, document_type
                 FROM prc_ai_analyses
                 WHERE analysis_run_id = ? AND step = 'screening' AND superseded_at IS NULL
                 ORDER BY id DESC LIMIT 1",
                [$source->string('id')],
            );
            if ($existingProjection !== null) {
                $decodedProjection = json_decode($existingProjection->string('result_json'), associative: true, flags: JSON_THROW_ON_ERROR);
                if (is_array($decodedProjection)) {
                    $typedProjection = [];
                    foreach ($decodedProjection as $k => $v) {
                        if (is_string($k)) {
                            $typedProjection[$k] = $v;
                        }
                    }

                    return [
                        'stored' => StoredScreeningResult::fromArray($typedProjection),
                        'document_type' => AiDocumentType::tryFrom($existingProjection->string('document_type')) ?? $documentType,
                    ];
                }
            }

            $confidence = is_numeric($rawScreening['confidence'] ?? null) ? (float) $rawScreening['confidence'] : 1.0;
            $summary = is_string($rawScreening['summary'] ?? null) && $rawScreening['summary'] !== '' ? $rawScreening['summary'] : 'Reused screening result';
            $cardinalityRaw = $rawScreening['estimate_cardinality'] ?? null;
            $cardinality = is_string($cardinalityRaw)
                ? (EstimateCardinality::tryFrom($cardinalityRaw) ?? EstimateCardinality::Unknown)
                : EstimateCardinality::Unknown;
            $tags = is_array($rawScreening['tags'] ?? null) ? array_values(array_filter($rawScreening['tags'], 'is_string')) : [];
            $note = is_string($rawScreening['classification_note'] ?? null) ? $rawScreening['classification_note'] : null;

            $reason = match ($disposition) {
                ScreeningDisposition::Ignore => ScreeningDecisionReason::IgnoreRule,
                ScreeningDisposition::Retain => ScreeningDecisionReason::LowConfidence,
                ScreeningDisposition::Extract => ScreeningDecisionReason::AnalyzerAvailable,
            };

            return [
                'stored' => new StoredScreeningResult(
                    confidence: $confidence,
                    summary: $summary,
                    estimateCardinality: $cardinality,
                    tags: $tags,
                    classificationNote: $note,
                    pageCountEstimate: null,
                    decision: new ScreeningDecision(
                        disposition: $disposition,
                        reason: $reason,
                        extractionDispatched: $disposition === ScreeningDisposition::Extract,
                    ),
                ),
                'document_type' => $documentType,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<CanonicalEstimateDocument>
     */
    private function loadCanonicalDocumentsForReuse(
        string $sourceRunId,
        int $sourceDocVersionId,
        AnalysisRunSnapshot $targetRun,
        ?int $procurementId,
        ?int $platformId,
    ): array {
        $estimateRows = LedgerRow::all(
            'SELECT * FROM prc_estimates WHERE analysis_run_id = ? ORDER BY ordinal ASC',
            [$sourceRunId],
        );
        if ($estimateRows === []) {
            return [];
        }

        $docs = [];
        foreach ($estimateRows as $estRow) {
            $sourceEstimateId = $estRow->int('id');
            $ordinal = $estRow->int('ordinal');
            $provenanceJson = $this->withReusedProvenance(
                $estRow->nullableString('analysis_provenance'),
                $sourceRunId,
                $sourceDocVersionId,
                $targetRun->recipe->arithmetic->verifierVersion ?? EstimateArithmeticVerifier::VERSION,
            );

            $header = [
                'uuid' => ProcessUuid::derived('reused-estimate:'.$targetRun->id->value.':'.$ordinal)->value,
                'analysis_id' => null,
                'analysis_run_id' => $targetRun->id->value,
                'document_version_id' => $targetRun->documentVersionId,
                'procurement_id' => $procurementId,
                'platform_id' => $platformId,
                'ordinal' => $ordinal,
                'estimate_number' => $estRow->nullableString('estimate_number'),
                'currency' => $estRow->nullableString('currency'),
                'base_year' => $estRow->nullableInt('base_year'),
                'price_level' => $estRow->nullableString('price_level'),
                'regulatory_base' => $estRow->nullableString('regulatory_base'),
                'calc_method' => $estRow->nullableString('calc_method'),
                'tax_regime' => $estRow->nullableString('tax_regime'),
                'document_number' => $estRow->nullableString('document_number'),
                'document_date' => $estRow->nullableString('document_date'),
                'period_start' => $estRow->nullableString('period_start'),
                'period_end' => $estRow->nullableString('period_end'),
                'passport' => $estRow->nullableString('passport'),
                'rows_expected' => $estRow->nullableInt('rows_expected'),
                'rows_extracted' => $estRow->nullableInt('rows_extracted'),
                'validation_status' => $estRow->string('validation_status'),
                'validation_notes' => $estRow->nullableString('validation_notes'),
                'source_sheet_name' => $estRow->nullableString('source_sheet_name'),
                'source_row_start' => $estRow->nullableInt('source_row_start'),
                'source_row_end' => $estRow->nullableInt('source_row_end'),
                'source_page_start' => $estRow->nullableInt('source_page_start'),
                'source_page_end' => $estRow->nullableInt('source_page_end'),
                'raw_result_disk' => $estRow->nullableString('raw_result_disk'),
                'raw_result_ref' => $estRow->nullableString('raw_result_ref'),
                'total_amount' => $estRow->nullableString('total_amount'),
                'labor_hours_workers' => $estRow->nullableString('labor_hours_workers'),
                'labor_hours_machinists' => $estRow->nullableString('labor_hours_machinists'),
                'analysis_provenance' => $provenanceJson,
                'analysis_provenance_schema_version' => 1,
            ];

            // Sections & subsections
            $sectionRows = [];
            $subsectionRows = [];
            $sectionIdToPosition = [];
            $rawSections = LedgerRow::all(
                'SELECT * FROM prc_estimate_sections WHERE estimate_id = ? ORDER BY position ASC, id ASC',
                [$sourceEstimateId],
            );
            foreach ($rawSections as $sec) {
                $secId = $sec->int('id');
                $pos = $sec->int('position');
                $parentId = $sec->nullableInt('parent_id');
                $secProv = $this->withReusedProvenance($sec->nullableString('analysis_provenance'), $sourceRunId, $sourceDocVersionId);
                if ($parentId === null) {
                    $sectionRows[] = [
                        'parent_id' => null,
                        'position' => $pos,
                        'title' => $sec->string('title'),
                        'analysis_provenance' => $secProv,
                        'analysis_provenance_schema_version' => 1,
                    ];
                } else {
                    $subsectionRows[] = [
                        'parent_position' => $sectionIdToPosition[$parentId] ?? null,
                        'position' => $pos,
                        'title' => $sec->string('title'),
                        'analysis_provenance' => $secProv,
                        'analysis_provenance_schema_version' => 1,
                    ];
                }
                $sectionIdToPosition[$secId] = $pos;
            }

            // Work types
            $workTypeRows = [];
            $workTypeIdToTitle = [];
            $rawWorkTypes = LedgerRow::all(
                'SELECT * FROM prc_estimate_work_types WHERE estimate_id = ? ORDER BY position ASC, id ASC',
                [$sourceEstimateId],
            );
            foreach ($rawWorkTypes as $wt) {
                $wtId = $wt->int('id');
                $title = $wt->string('title');
                $workTypeIdToTitle[$wtId] = $title;
                $workTypeRows[] = [
                    'position' => $wt->int('position'),
                    'title' => $title,
                ];
            }

            // Items
            $itemRows = [];
            $itemIdToRowIndex = [];
            $rawItems = LedgerRow::all(
                'SELECT * FROM prc_estimate_items WHERE estimate_id = ? ORDER BY row_index ASC, id ASC',
                [$sourceEstimateId],
            );
            foreach ($rawItems as $item) {
                $itemId = $item->int('id');
                $rowIndex = $item->int('row_index');
                $itemIdToRowIndex[$itemId] = $rowIndex;
                $sectionId = $item->nullableInt('section_id');
                $wtId = $item->nullableInt('work_type_id');
                $itemProv = $this->withReusedProvenance($item->nullableString('analysis_provenance'), $sourceRunId, $sourceDocVersionId);

                $itemRows[] = [
                    'row_index' => $rowIndex,
                    'section_position' => $sectionId === null ? null : ($sectionIdToPosition[$sectionId] ?? null),
                    'work_type_name' => $wtId === null ? null : ($workTypeIdToTitle[$wtId] ?? null),
                    'columns' => [
                        'code' => $item->nullableString('code'),
                        'name' => $item->string('name'),
                        'unit' => $item->nullableString('unit'),
                        'unit_base' => $item->nullableString('unit_base'),
                        'unit_multiplier' => $item->nullableString('unit_multiplier'),
                        'quantity' => $item->nullableString('quantity'),
                        'unit_price_base' => $item->nullableString('unit_price_base'),
                        'unit_price_curr' => $item->nullableString('unit_price_curr'),
                        'total_price_base' => $item->nullableString('total_price_base'),
                        'total_price_curr' => $item->nullableString('total_price_curr'),
                        'index_code' => $item->nullableString('index_code'),
                        'index_value' => $item->nullableString('index_value'),
                        'source_position_number' => $item->nullableString('source_position_number'),
                        'attributes' => $item->nullableString('attributes'),
                        'quality' => $item->nullableString('quality'),
                        'analysis_provenance' => $itemProv,
                        'analysis_provenance_schema_version' => 1,
                    ],
                ];
            }

            // Resources
            $resourceRows = [];
            $rawResources = LedgerRow::all(
                'SELECT r.* FROM prc_estimate_resources r
                 JOIN prc_estimate_items i ON i.id = r.item_id
                 WHERE i.estimate_id = ?
                 ORDER BY i.row_index ASC, r.id ASC',
                [$sourceEstimateId],
            );
            foreach ($rawResources as $res) {
                $itemId = $res->int('item_id');
                if (! isset($itemIdToRowIndex[$itemId])) {
                    continue;
                }
                $resProv = $this->withReusedProvenance($res->nullableString('analysis_provenance'), $sourceRunId, $sourceDocVersionId);
                $resourceRows[] = [
                    'row_index' => $itemIdToRowIndex[$itemId],
                    'resource_type' => $res->string('resource_type'),
                    'code' => $res->nullableString('code'),
                    'name' => $res->string('name'),
                    'unit' => $res->nullableString('unit'),
                    'unit_base' => $res->nullableString('unit_base'),
                    'unit_multiplier' => $res->nullableString('unit_multiplier'),
                    'quantity' => $res->nullableString('quantity'),
                    'price_base' => $res->nullableString('price_base'),
                    'price_curr' => $res->nullableString('price_curr'),
                    'index_code' => $res->nullableString('index_code'),
                    'index_value' => $res->nullableString('index_value'),
                    'is_deductible' => $res->bool('is_deductible'),
                    'transport_cost' => $res->nullableString('transport_cost'),
                    'zsr_cost' => $res->nullableString('zsr_cost'),
                    'analysis_provenance' => $resProv,
                    'analysis_provenance_schema_version' => 1,
                ];
            }

            // Totals
            $totalRows = [];
            $rawTotals = LedgerRow::all(
                'SELECT * FROM prc_estimate_totals WHERE estimate_id = ? ORDER BY position ASC, id ASC',
                [$sourceEstimateId],
            );
            foreach ($rawTotals as $tot) {
                $totProv = $this->withReusedProvenance($tot->nullableString('analysis_provenance'), $sourceRunId, $sourceDocVersionId);
                $totalRows[] = [
                    'position' => $tot->int('position'),
                    'label' => $tot->string('label'),
                    'kind' => $tot->nullableString('kind'),
                    'rate' => $tot->nullableString('rate'),
                    'amount' => $tot->nullableString('amount'),
                    'chapter_number' => $tot->nullableInt('chapter_number'),
                    'source_node_id' => $tot->nullableString('source_node_id') ?? ('node_'.$tot->int('id')),
                    'source_parent_node_id' => $tot->nullableString('source_parent_node_id'),
                    'analysis_provenance' => $totProv,
                    'analysis_provenance_schema_version' => 1,
                ];
            }

            $docs[] = new CanonicalEstimateDocument(
                header: $header,
                sections: $sectionRows,
                subsections: $subsectionRows,
                workTypes: $workTypeRows,
                items: $itemRows,
                resources: $resourceRows,
                totals: $totalRows,
                rawResult: $estRow->nullableString('raw_result'),
            );
        }

        return $docs;
    }

    private function withReusedProvenance(?string $existingJson, string $sourceRunId, int $sourceDocVersionId, ?string $verifierVersion = null): string
    {
        $base = [];
        if ($existingJson !== null && $existingJson !== '') {
            try {
                $decoded = json_decode($existingJson, associative: true, flags: JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $base = $decoded;
                }
            } catch (\JsonException) {
            }
        }

        $base['provenance_kind'] = self::PROVENANCE_KIND;
        $base['reused_from_run_id'] = $sourceRunId;
        $base['source_document_version_id'] = $sourceDocVersionId;
        if ($verifierVersion !== null && $verifierVersion !== '') {
            $base['verifier_version'] = $verifierVersion;
        }

        return CanonicalJson::encode($base);
    }
}
