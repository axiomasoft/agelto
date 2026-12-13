<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction;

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
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Exceptions\Procurement\Ai\AnalysisReuseConflict;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisResultProjectionRepository;
use App\Repositories\Procurement\Ai\Reuse\AnalysisReuseRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\IntentRepository;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Services\Procurement\Extraction\Publication\EstimateWriter;
use App\Services\Procurement\Extraction\Publication\ReusedEstimateLinks;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\EstimateParsingSettings;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Level B cross-document content-hash reuse of verified completed analyses.
 *
 * Matches original bytes, representation and analysis recipe across procurements/documents.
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
        private AnalysisReuseRepository $reuse = new AnalysisReuseRepository,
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

        $source = $this->reuse->findSource(
            $targetRun,
            $targetRun->recipe->arithmetic->verifierVersion ?? EstimateArithmeticVerifier::VERSION,
        );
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
        $sourceEstimateIds = [];
        $publicationDigest = null;
        if ($disposition === ScreeningDisposition::Extract) {
            $pubHex = $source->nullableString('pub_digest_hex');
            if ($pubHex === null) {
                return false;
            }
            $publicationDigest = new ContentHash($pubHex);
            $estimateRows = $this->reuse->estimates($sourceRunId->value);
            $sourceEstimateIds = array_map(static fn (LedgerRow $row): int => $row->int('id'), $estimateRows);
            try {
                $sourceEstimates = $this->loadCanonicalDocumentsForReuse(
                    estimateRows: $estimateRows,
                    sourceRunId: $sourceRunId->value,
                    sourceDocVersionId: $sourceDocVersionId,
                    targetRun: $run,
                    procurementId: $candidate->procurementId,
                    platformId: $candidate->platformId,
                );
            } catch (\JsonException) {
                // Нельзя подменять повреждённое происхождение пустым объектом.
                return false;
            }
            if ($sourceEstimates === []) {
                return false;
            }
        }

        return $this->transactions->run(function () use (
            $candidate,
            $run,
            $source,
            $sourceRunId,
            $sourceDocVersionId,
            $sourceEstimateIds,
            $disposition,
            $screeningMeta,
            $sourceEstimates,
            $publicationDigest,
            $manual,
            $processRunId,
            $actorId,
        ): bool {
            if ($publicationDigest !== null && ! $this->reuse->confirmsSource(
                $sourceRunId, $sourceDocVersionId, $publicationDigest, $sourceEstimateIds,
            )) {
                return false;
            }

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

            if ($publicationDigest !== null) {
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

                $this->reuse->publishLocked($run, $publicationDigest);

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

            // Последняя операция в транзакции. При конфликте откатываем также активацию,
            // проекции и закрытие ручной заявки, включая вложенную точку сохранения.
            if (! $this->reuse->confirmsSource(
                $sourceRunId, $sourceDocVersionId, $publicationDigest, $sourceEstimateIds, beforeCommit: true,
            )) {
                throw new AnalysisReuseConflict;
            }

            return true;
        });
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

            $existingProjection = $this->reuse->screeningProjection($source->string('id'));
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
     * @param  list<LedgerRow>  $estimateRows
     * @return list<CanonicalEstimateDocument>
     */
    private function loadCanonicalDocumentsForReuse(
        array $estimateRows,
        string $sourceRunId,
        int $sourceDocVersionId,
        AnalysisRunSnapshot $targetRun,
        ?int $procurementId,
        ?int $platformId,
    ): array {
        $docs = [];
        foreach ($estimateRows as $estRow) {
            // У версии документа и прогона независимые внешние ключи. Статус мог
            // измениться после отбора донора, поэтому проверяем и копируем одну строку.
            if ($estRow->int('document_version_id') !== $sourceDocVersionId
                || $estRow->string('validation_status') !== EstimateValidationStatus::Valid->value) {
                return [];
            }
            $sourceEstimateId = $estRow->int('id');
            $ordinal = $estRow->int('ordinal');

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
                ...$this->reusedProvenance(
                    $estRow,
                    $sourceRunId,
                    $sourceDocVersionId,
                    $targetRun->recipe->arithmetic->verifierVersion ?? EstimateArithmeticVerifier::VERSION,
                ),
            ];

            // Сбой любой связи отменяет перенос всего набора до записи первого документа.
            $rawSections = $this->reuse->sections($sourceEstimateId);
            $sectionIdToPosition = ReusedEstimateLinks::sectionPositions($rawSections);
            $rawTotals = $this->reuse->totals($sourceEstimateId);
            $totalNodes = ReusedEstimateLinks::totalNodes($rawTotals);
            if ($sectionIdToPosition === null || $totalNodes === null) {
                return [];
            }

            $sectionRows = [];
            $subsectionRows = [];
            foreach ($rawSections as $sec) {
                $parentId = $sec->nullableInt('parent_id');
                $section = [
                    'position' => $sec->int('position'),
                    'title' => $sec->string('title'),
                    ...$this->reusedProvenance($sec, $sourceRunId, $sourceDocVersionId),
                ];
                if ($parentId === null) {
                    $sectionRows[] = ['parent_id' => null, ...$section];
                } else {
                    $subsectionRows[] = ['parent_position' => $sectionIdToPosition[$parentId], ...$section];
                }
            }

            // Work types
            $workTypeRows = [];
            $workTypeIdToTitle = [];
            $rawWorkTypes = $this->reuse->workTypes($sourceEstimateId);
            foreach ($rawWorkTypes as $wt) {
                $wtId = $wt->int('id');
                $title = $wt->string('title');
                // EstimateWriter связывает позиции с плоским списком видов работ по названию.
                if ($title === '' || isset($workTypeRows[$title]) || $wt->nullableInt('parent_id') !== null) {
                    return [];
                }
                $rates = [];
                foreach (['overhead_rate', 'overhead_rate_curr', 'profit_rate', 'profit_rate_curr'] as $column) {
                    $rate = $wt->nullableString($column);
                    // PostgreSQL допускает NaN в numeric, пакетная запись требует десятичную строку.
                    if ($rate !== null && ! is_numeric($rate)) {
                        return [];
                    }
                    $rates[$column] = $rate;
                }
                $workTypeIdToTitle[$wtId] = $title;
                $workTypeRows[$title] = [
                    'position' => $wt->int('position'),
                    'title' => $title,
                    'overhead_code' => $wt->nullableString('overhead_code'),
                    'profit_code' => $wt->nullableString('profit_code'),
                    ...$rates,
                ];
            }

            // Items
            $itemRows = [];
            $itemIdToRowIndex = [];
            $rawItems = $this->reuse->items($sourceEstimateId);
            foreach ($rawItems as $item) {
                $itemId = $item->int('id');
                $rowIndex = $item->int('row_index');
                $itemIdToRowIndex[$itemId] = $rowIndex;
                $sectionId = $item->nullableInt('section_id');
                $wtId = $item->nullableInt('work_type_id');
                if (($sectionId !== null && ! isset($sectionIdToPosition[$sectionId]))
                    || ($wtId !== null && ! isset($workTypeIdToTitle[$wtId]))) {
                    return [];
                }
                $itemRows[] = [
                    'row_index' => $rowIndex,
                    'section_position' => $sectionId === null ? null : $sectionIdToPosition[$sectionId],
                    'work_type_name' => $wtId === null ? null : $workTypeIdToTitle[$wtId],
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
                        ...$this->reusedProvenance($item, $sourceRunId, $sourceDocVersionId),
                    ],
                ];
            }

            // Resources
            $resourceRows = [];
            $rawResources = $this->reuse->resources($sourceEstimateId);
            foreach ($rawResources as $res) {
                $itemId = $res->int('item_id');
                if (! isset($itemIdToRowIndex[$itemId])) {
                    return [];
                }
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
                    ...$this->reusedProvenance($res, $sourceRunId, $sourceDocVersionId),
                ];
            }

            // Totals
            $totalRows = [];
            foreach ($rawTotals as $tot) {
                $totalRows[] = [
                    'position' => $tot->int('position'),
                    'label' => $tot->string('label'),
                    'kind' => $tot->nullableString('kind'),
                    'rate' => $tot->nullableString('rate'),
                    'amount' => $tot->nullableString('amount'),
                    'chapter_number' => $tot->nullableInt('chapter_number'),
                    ...$totalNodes[$tot->int('id')],
                    ...$this->reusedProvenance($tot, $sourceRunId, $sourceDocVersionId),
                ];
            }

            $docs[] = new CanonicalEstimateDocument(
                header: $header,
                sections: $sectionRows,
                subsections: $subsectionRows,
                workTypes: array_values($workTypeRows),
                items: $itemRows,
                resources: $resourceRows,
                totals: $totalRows,
                rawResult: $estRow->nullableString('raw_result'),
            );
        }

        return $docs;
    }

    /** @return array{analysis_provenance:string,analysis_provenance_schema_version:int} */
    private function reusedProvenance(LedgerRow $source, string $sourceRunId, int $sourceDocVersionId, ?string $verifierVersion = null): array
    {
        $existingJson = $source->nullableString('analysis_provenance');
        $base = $existingJson === null ? [] : get_object_vars(CanonicalJson::decodeObject($existingJson));

        $base['provenance_kind'] = self::PROVENANCE_KIND;
        $base['reused_from_run_id'] = $sourceRunId;
        $base['source_document_version_id'] = $sourceDocVersionId;
        if ($verifierVersion !== null && $verifierVersion !== '') {
            $base['verifier_version'] = $verifierVersion;
        }

        return [
            'analysis_provenance' => CanonicalJson::encode($base),
            'analysis_provenance_schema_version' => $source->nullableInt('analysis_provenance_schema_version') ?? 1,
        ];
    }
}
