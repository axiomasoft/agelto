<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Ai\Screening\ScreeningCompleted;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\Execution\FailoverScope;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use App\Repositories\Procurement\Intelligence\Regions\RegionDispatch;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Extraction\Provider\AnalysisAssetRecovery;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use App\Services\Procurement\Process\Diagnostics\AnalysisDiagnosticsSandbox;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Screening\ComplexityGuard;
use App\Services\Procurement\Screening\ExtractionRoutePolicy;
use App\Services\Procurement\Screening\ScreeningContract;
use App\Services\Procurement\Screening\ScreeningPolicy;
use App\Services\Procurement\Screening\ScreeningStageCodec;
use App\Services\Procurement\Screening\TechSpecEligibilityPolicy;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** Only WorkFinalizer/checkpoint invokes these writes, under document + version authority. */
final readonly class ScreeningFinalizer implements StageResultRepository
{
    public function __construct(private AnalysisRepository $analyses, private AnalysisRequestRepository $mapping,
        private RequestRepository $ledger, private ScreeningContract $contract, private ScreeningPolicy $policy,
        private AnalysisAssetRecovery $assetRecovery, private AnalysisPlanRepository $plans,
        private AnalysisResultProjectionRepository $projection,
        private ?ComplexityGuard $complexityGuard = null,
        private ?SmartTargetResolver $smartResolver = null,
        private ?AnalysisDiagnosticsSandbox $diagnosticsSandbox = null) {}

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        CallerTransaction::require('Screening progress');
        if (! $input instanceof ScreeningInput || ! $progress instanceof ScreeningProgress) {
            throw new \InvalidArgumentException('Screening progress binding mismatch.');
        }
        $run = $this->analyses->forScreening($input);
        if ($progress->preparedSource !== null) {
            $this->analyses->sealSourceLocked($run, $progress->preparedSource);

            return;
        }
        if ($progress->recoveredAsset !== null) {
            $this->assetRecovery->storeLocked($input, $run, $progress->recoveredAsset);

            return;
        }
        if ($progress->discovery !== null) {
            $progress->discovery->assertPartition($run->source ?? throw new \LogicException('Discovery source missing.'));
        }
        if ($progress->result !== null) {
            $this->contract->restore(
                CanonicalJson::encode($progress->result->toArray()),
                $run->recipe->tasks->task(TaskPurpose::Screening)->schema->hash,
            );
        }
        if ($progress->physicalCallId === null) {
            if ($progress->result !== null && $progress->discovery === null) {
                if ($progress->deterministicNative && $this->isStructuredXmlRepresentation($run->representationId)) {
                    return;
                }
                if ($progress->hybridExcelEscalated
                    && $progress->consumedPurpose === TaskPurpose::ColumnMapper
                    && is_array($progress->hybridEscalationPayload)
                    && ($progress->hybridEscalationPayload['physical_call_id'] ?? null) === null
                    && $this->matchesCommittedScreeningProgress($input, $progress)) {
                    $this->mapping->storeHybridEscalationLocked($run->id, $progress->hybridEscalationPayload);

                    return;
                }
                if (! $progress->hybridExcelCompleted
                    && ! $progress->hybridExcelEscalated
                    && $progress->blocked === null
                    && $this->matchesCommittedScreeningProgress($input, $progress)) {
                    return;
                }
                throw new \LogicException('New screening output requires receipt consumption.');
            }

            return; // Progress-only saves preserve the pinned provider directive in the core envelope.
        }
        $receipt = $progress->receipt ?? throw new \LogicException('Screening operation requires verified raw.');
        $physical = $progress->physicalCallId->value;
        $link = $this->mapping->physicalForInput(physical: $physical, run: $run, input: $input);
        if ($link === null) {
            throw new \LogicException('Screening receipt/input identity mismatch.');
        }
        $expectedContextTarget = $progress->secondOpinionCall ? FailoverScope::ScreeningSecondOpinion->value : $progress->consumedPurpose;
        $expectedLlm = $this->mapping->effectiveContext($run, $link->workId, $expectedContextTarget);
        $expectedInputHash = match (true) {
            $progress->secondOpinionCall => $run->screeningSecondOpinionInputHash()->hex,
            $progress->consumedPurpose === TaskPurpose::ColumnMapper => $run->columnMapperInputHash()->hex,
            $progress->consumedRange !== null => $run->discoveryInputHash($progress->consumedRange)->hex,
            default => $run->screeningInputHash()->hex,
        };
        if ($receipt->call->authorization->physicalCallId !== $physical || $receipt->call->recipeHash !== $run->recipe->hash->hex
            || $receipt->call->context != $expectedLlm || $receipt->call->inputHash !== $expectedInputHash
            || $receipt->call->purpose !== OperationPurpose::Generate || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
            throw new \LogicException('Screening receipt/input identity mismatch.');
        }
        $this->ledger->acceptReceiptLocked($receipt);
        if ($progress->geminiContinuation !== null
            && $progress->geminiContinuation['document_bearing']
            && $progress->blocked === null) {
            $this->mapping->storeInteractionCheckpointLocked(
                runId: $run->id,
                interactionId: $progress->geminiContinuation['interaction_id'],
                account: $progress->geminiContinuation['account'],
                model: $progress->geminiContinuation['model'],
                predecessorId: $progress->geminiContinuation['predecessor_id'],
                scope: $progress->geminiContinuation['scope'],
                documentBearing: true,
                catalogAccountId: $progress->geminiContinuation['catalog_account_id'] ?? null,
                usedTokens: $progress->geminiContinuation['used_tokens'] ?? null,
            );
        }
        $this->mapping->consumeLocked(work: $link->workId, physical: $physical);

        if ($progress->consumedPurpose === TaskPurpose::ColumnMapper) {
            if ($progress->hybridExcelCompleted) {
                $payload = $progress->hybridResultPayload;
                $expectedHash = $progress->hybridOutputHash;
                if (! is_array($payload)
                    || ! is_string($expectedHash)
                    || ! is_string($payload['canonical_json'] ?? null)
                    || ($payload['physical_call_id'] ?? null) !== $physical
                    || ($payload['output_hash'] ?? null) !== $expectedHash
                    || hash('sha256', $payload['canonical_json']) !== $expectedHash) {
                    throw new \LogicException('Hybrid excel result payload must match committed receipt and output hash.');
                }
                $this->mapping->storeHybridExcelResultLocked($run->id, $payload);
            } elseif ($progress->hybridExcelEscalated && is_array($progress->hybridEscalationPayload)) {
                $escalationPayload = $progress->hybridEscalationPayload;
                if (($escalationPayload['physical_call_id'] ?? null) !== $physical) {
                    throw new \LogicException('Hybrid escalation payload must match committed receipt.');
                }
                $this->mapping->storeHybridEscalationLocked($run->id, $escalationPayload);
            }
        } elseif ($progress->result instanceof ScreeningOutputV2 || $progress->result instanceof ScreeningResult) {
            $this->resolveAndStoreColumnMapperContextIfEligible($run, $progress->result);
        }
    }

    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Screening result publication');
        if (! $input instanceof ScreeningInput || ! $result instanceof ScreeningCompleted) {
            throw new \InvalidArgumentException('Screening result binding mismatch.');
        }
        $run = $this->analyses->forScreening($input);
        if ($result->runId != $run->id) {
            throw new \InvalidArgumentException('Screening result belongs to another run.');
        }
        $screening = $this->contract->restore(
            CanonicalJson::encode($result->result->toArray()),
            $run->recipe->tasks->task(TaskPurpose::Screening)->schema->hash,
        );
        $canonical = CanonicalJson::encode($screening->toArray());
        $stageScreening = StageCode::Screening->value;
        $work = LedgerRow::one("SELECT checkpoint::text AS checkpoint,checkpoint_schema_version FROM prc_process_work
            WHERE id=? AND stage='{$stageScreening}' AND document_version_id=? AND state='".WorkState::Running->value."' AND input_hash=decode(?,'hex')", [
            $result->sourceWorkId->value->value, $input->documentVersionId,
            WorkStoreRepository::inputHash((new ProcessPayloadCodec)->encodeInput($input)->json ?? '')->hex]);
        $checkpoint = $work === null ? null : (new ProcessPayloadCodec([new ScreeningStageCodec]))->decodeCheckpoint(
            new VersionedPayload($work->nullableString('checkpoint'), $work->nullableInt('checkpoint_schema_version')));
        $accepted = $checkpoint?->stageProgress;
        if (! $accepted instanceof ScreeningProgress || $accepted->result === null || $accepted->blocked !== null
            || $accepted->deterministicNative !== $result->deterministicNative
            || $accepted->hybridExcelCompleted !== $result->hybridExcel
            || ! $checkpoint->providerRecoveryPlan instanceof NoProviderRecovery || $this->mapping->active($result->sourceWorkId) !== null
            || CanonicalJson::encode($accepted->result->toArray()) !== $canonical) {
            throw new \LogicException('Screening completion must reference its committed accepted progress.');
        }
        [$metrics, $representationSizeBytes] = $this->loadRoutingMetricsWithSize($run->representationId);
        $evaluation = $this->evaluateDecisionForRun($run, $screening, $metrics, $representationSizeBytes);
        $decision = $evaluation['decision'];
        $guard = ($screening instanceof ScreeningOutputV2 || $screening instanceof ScreeningResult)
            ? ($this->complexityGuard ?? new ComplexityGuard)->evaluate(
                $screening,
                $metrics,
                allowNativeTrack: $result->deterministicNative,
                nativeAlreadyCommitted: $result->deterministicNative,
            )
            : null;
        $isTrack1Native = $result->deterministicNative
            && $guard?->analysisTrack === ComplexityGuard::TRACK_1_NATIVE
            && $metrics->representationKind === RepresentationKind::StructuredXml->value;
        $isTrack2aHybrid = $result->hybridExcel
            && in_array($guard?->analysisTrack, [ComplexityGuard::TRACK_2A_HYBRID_EXCEL, ComplexityGuard::TRACK_2A_SMETA_RU_STRUCTURED], true)
            && $metrics->representationKind === RepresentationKind::TextGrid->value;
        $wasHybridEscalated = $accepted->hybridExcelEscalated;

        $effectiveTier = $guard?->complexityTier;
        $effectiveTrack = $guard?->analysisTrack;
        if (in_array($screening->document_type, [AiDocumentType::TechSpec, AiDocumentType::ContractDraft], true)) {
            $effectiveTrack = ComplexityGuard::TRACK_NON_ESTIMATE;
        } elseif ($wasHybridEscalated) {
            $escalation = $this->mapping->hybridEscalation($run->id) ?? $accepted->hybridEscalationPayload;
            $payloadTrack = $escalation['target_track'] ?? null;
            $effectiveTrack = in_array($payloadTrack, [ComplexityGuard::TRACK_2B_EXCEL_LLM, ComplexityGuard::TRACK_3_LLM], true)
                ? $payloadTrack
                : ComplexityGuard::TRACK_3_LLM;
            // Локальные строки сохраняют трек 2b, но ошибки разбора повышают сложность оставшихся окон.
            if ($effectiveTrack !== ComplexityGuard::TRACK_2B_EXCEL_LLM || $effectiveTier === null
                || ($escalation['target_complexity_tier'] ?? null) === ComplexityTier::Medium->value) {
                $effectiveTier = $effectiveTier === ComplexityTier::High ? ComplexityTier::High : ComplexityTier::Medium;
            }
        } elseif (! $isTrack2aHybrid && in_array($effectiveTrack, [ComplexityGuard::TRACK_2A_HYBRID_EXCEL, ComplexityGuard::TRACK_2A_SMETA_RU_STRUCTURED], true)) {
            $effectiveTrack = ComplexityGuard::TRACK_2B_EXCEL_LLM;
        }

        [$regional, $successors] = config()->boolean('intel.ir.enabled') && config()->boolean('intel.ir.region_dispatch')
            ? app(RegionDispatch::class)->schedule($run, $screening->document_type, $decision)
            : [false, []];
        if ($regional && $screening->document_type === AiDocumentType::Estimate) {
            $effectiveTrack = RegionEstimates::VERSION;
        }
        if (! $regional && $decision->disposition === ScreeningDisposition::Extract) {
            $pipeline = $this->policy->pipeline($screening->document_type)
                ?? throw new PublicationBlocked(BlockedReason::InvalidRecipeConfiguration);
            if (! $pipeline->usesWindowPlan()) {
                if ($screening->document_type === AiDocumentType::TechSpec) {
                    $targetRequest = $this->policy->techSpecEligibility()->buildTargetRequest($run, $screening, $metrics);
                    $this->mapping->storeDocumentRoutingInputs($run->documentVersionId, $targetRequest);
                    if ($evaluation['resolved_target'] instanceof ResolvedExecutionTarget) {
                        $this->mapping->storeExtractionContext($run->id, AnalysisContextFactory::fromTarget($evaluation['resolved_target']));
                    } else {
                        $this->resolveAndStoreExtractionContext($run, $targetRequest);
                    }
                }
                $successors[] = new DocumentExtractionInput($run->id, $run->recipe->hash);
            } elseif ($isTrack1Native) {
                $successors[] = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
            } elseif ($isTrack2aHybrid) {
                $storedHybrid = $this->mapping->hybridExcelResult($run->id);
                if ($storedHybrid === null
                    || ! is_string($storedHybrid['canonical_json'] ?? null)
                    || ($accepted->hybridOutputHash !== null && ($storedHybrid['output_hash'] ?? null) !== $accepted->hybridOutputHash)) {
                    throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                }
                if ($run->source?->positions !== null) {
                    // Полностью детерминированный результат уже хранится у ColumnMapper.
                    // Закрепляем владение позициями без создания пустующих заданий.
                    $this->plans->sealDiscoveryLocked($run, new DiscoveryCheckpoint([], array_fill(0, $run->source->pageCount, 1)),
                        mappedSheets: true, deterministic: true);
                }
                $successors[] = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
            } else {
                if ($run->source !== null) {
                    $discovery = $accepted->discovery;
                    if ($wasHybridEscalated && $run->source->positions?->confidence === 'exact'
                        && str_starts_with($run->source->positions->entries[0]->containerKey ?? '', 'sheet:')) {
                        $discovery = new DiscoveryCheckpoint([], array_fill(0, $run->source->pageCount, 1));
                    }
                    $this->plans->sealDiscoveryLocked($run, $discovery ?? throw new PublicationBlocked(BlockedReason::ExtractionIncomplete),
                        mappedSheets: $wasHybridEscalated);
                }
                $windows = LedgerRow::all('SELECT window_key FROM prc_analysis_windows WHERE run_id=? ORDER BY window_key COLLATE "C" LIMIT 4097', [$run->id->value]);
                if ($windows === [] || count($windows) > 4096) {
                    throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                }
                if ($guard !== null) {
                    /** @var ScreeningOutputV2|ScreeningResult $screening */
                    if ($wasHybridEscalated) {
                        $targetRequest = new TargetSelectionRequest(
                            docType: $screening->document_type->value,
                            purpose: TaskPurpose::Rows,
                            tier: $effectiveTier,
                            requiresRawPdfVision: $guard->requiresRawPdfVision,
                            estimatedInputTokens: $metrics->estimatedInputTokens,
                            pageCount: max(1, $metrics->pageCount),
                            isScanned: $guard->requiresRawPdfVision || $metrics->ocrPageRatio >= 0.50,
                            expectedPrefixReuses: max(2, count($windows)),
                            spendScopeKey: DocumentSpendScope::forVersion($run->documentVersionId)->value,
                        );
                    } else {
                        $targetRequest = ($this->complexityGuard ?? new ComplexityGuard)->buildExtractionTargetRequest(
                            $screening,
                            $guard,
                            $metrics,
                            $run->documentVersionId,
                            expectedPrefixReuses: count($windows),
                            effectiveTrack: $effectiveTrack,
                        );
                    }
                    $this->mapping->storeDocumentRoutingInputs($run->documentVersionId, $targetRequest);
                    $this->resolveAndStoreExtractionContext($run, $targetRequest);
                }
                // Режим доставки не меняет уже запечатанные границы сметы.
                foreach ($windows as $window) {
                    $successors[] = new ExtractionWindowInput($run->id, $window->string('window_key'), $run->recipe->hash);
                }
            }
        }
        $schemaVersion = $screening instanceof ScreeningOutputV2 ? 2 : 1;
        $updated = DB::update('UPDATE prc_analysis_runs SET screening_result=?::jsonb,screening_result_schema_version=?,screening_disposition=?,complexity_tier=?,analysis_track=?
            WHERE id=? AND screening_result IS NULL', [
            $canonical,
            $schemaVersion,
            $decision->disposition->value,
            $effectiveTier?->value,
            $effectiveTrack,
            $run->id->value,
        ]);
        if ($updated !== 1) {
            $old = LedgerRow::one('SELECT screening_result::text AS result,screening_disposition FROM prc_analysis_runs WHERE id=?', [$run->id->value]);
            if ($old === null || CanonicalJson::encode(json_decode($old->string('result'), flags: JSON_THROW_ON_ERROR)) !== $canonical
                || $old->string('screening_disposition') !== $decision->disposition->value) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
        }

        $secondOpinion = $accepted->secondOpinionSummary;
        $needsReview = $decision->disposition === ScreeningDisposition::Review
            || in_array($accepted->escalationBranchReason, [
                'second_opinion_unavailable',
                'second_opinion_failed',
                'second_opinion_conflict',
                'second_opinion_still_uncertain',
                'consensus_borderline_estimate',
                'second_opinion_resolved_conflict',
            ], true);
        $branchReason = $needsReview
            ? ($accepted->escalationBranchReason ?? $evaluation['reason_code'] ?? ($decision->disposition === ScreeningDisposition::Review ? 'second_opinion_unavailable' : null))
            : null;
        if ($needsReview && $secondOpinion === null && $decision->disposition === ScreeningDisposition::Review && $evaluation['reason_code'] === null) {
            $secondOpinion = ['status' => 'unavailable', 'reason' => 'no_alternative_target'];
        }
        $isEstimateCandidate = $needsReview && $screening instanceof ScreeningOutputV2
            ? $screening->is_estimate_candidate
            : null;

        if ($needsReview && $metrics->hasLocalEstimateSignals) {
            $isEstimateCandidate = true;
        }

        $classificationNote = TechSpecEligibilityPolicy::appendNote(
            $screening->classification_note,
            $evaluation['note_suffix'],
        );

        $this->projection->screening($run, new StoredScreeningResult(
            confidence: $screening->confidence,
            summary: $screening->summary,
            estimateCardinality: $screening->estimate_cardinality,
            tags: $screening->tags,
            classificationNote: $classificationNote,
            pageCountEstimate: $run->source?->pageCount,
            decision: $decision,
            needsReview: $needsReview ? true : null,
            branchReason: $branchReason,
            secondOpinion: $secondOpinion,
            isEstimateCandidate: $isEstimateCandidate,
        ), $screening->document_type);
        DB::update("UPDATE prc_operation_intents SET state='".IntentState::Terminal->value."' WHERE stage='".StageCode::Screening->value."' AND subject_kind='".SubjectKind::DocumentVersion->value."' AND subject_id=? AND state='".IntentState::Active->value."'",
            [(string) $input->documentVersionId]);
        if ($decision->disposition !== ScreeningDisposition::Extract) {
            ($this->diagnosticsSandbox ?? new AnalysisDiagnosticsSandbox)->scheduleCleanupAfterCommit($run->id->value);
        }

        return $successors;
    }

    /**
     * Единая оценка допуска в `ScreeningFinalizer`, совпадающая с `ScreeningHandler::evaluateDecision()`.
     *
     * @return array{
     *     decision: ScreeningDecision,
     *     reason_code: ?string,
     *     note_suffix: ?string,
     *     resolved_target: ?ResolvedExecutionTarget,
     *     deferred_exhausted: ?AllTargetsExhausted
     * }
     */
    public function evaluateDecision(
        AnalysisRunSnapshot $run,
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $screening,
        ?bool $routeAvailableOverride = null,
    ): array {
        [$metrics, $representationSizeBytes] = $this->loadRoutingMetricsWithSize($run->representationId);

        return $this->evaluateDecisionForRun($run, $screening, $metrics, $representationSizeBytes, $routeAvailableOverride);
    }

    /**
     * @return array{
     *     decision: ScreeningDecision,
     *     reason_code: ?string,
     *     note_suffix: ?string,
     *     resolved_target: ?ResolvedExecutionTarget,
     *     deferred_exhausted: ?AllTargetsExhausted
     * }
     */
    private function evaluateDecisionForRun(
        AnalysisRunSnapshot $run,
        ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $screening,
        PrepareRoutingMetrics $metrics,
        ?int $representationSizeBytes,
        ?bool $routeAvailableOverride = null,
    ): array {
        $owner = LedgerRow::one(
            'SELECT d.id AS document_id, d.procurement_id
             FROM prc_document_versions v
             JOIN prc_documents d ON d.id = v.document_id
             WHERE v.id = ?',
            [$run->documentVersionId],
        );

        return $this->policy->evaluateForRun(
            run: $run,
            result: $screening,
            procurementId: $owner?->nullableInt('procurement_id'),
            documentId: $owner?->nullableInt('document_id'),
            metrics: $metrics,
            representationSizeBytes: $representationSizeBytes,
            smartResolver: $this->smartResolver,
            catalog: new AnalysisCatalogRepository,
            routeAvailableOverride: $routeAvailableOverride,
        );
    }

    private function isStructuredXmlRepresentation(int $representationId): bool
    {
        $row = LedgerRow::one('SELECT kind FROM prc_document_representations WHERE id = ?', [$representationId]);

        return $row?->string('kind') === RepresentationKind::StructuredXml->value;
    }

    /** @return array{0: PrepareRoutingMetrics, 1: ?int} */
    private function loadRoutingMetricsWithSize(int $representationId): array
    {
        $row = LedgerRow::one(
            'SELECT r.kind, r.page_count, r.token_estimate, r.size_bytes, r.meta::text AS meta,
                    r.coverage_manifest::text AS coverage_manifest, v.filename
             FROM prc_document_representations r
             JOIN prc_document_versions v ON v.id = r.document_version_id
             WHERE r.id = ?',
            [$representationId],
        );

        return [
            PrepareRoutingMetrics::fromRepresentationRow($row),
            $row?->nullableInt('size_bytes'),
        ];
    }

    private function loadRoutingMetrics(int $representationId): PrepareRoutingMetrics
    {
        return $this->loadRoutingMetricsWithSize($representationId)[0];
    }

    private function matchesCommittedScreeningProgress(ScreeningInput $input, ScreeningProgress $progress): bool
    {
        if ($progress->result === null) {
            return false;
        }

        $stageScreening = StageCode::Screening->value;
        $work = LedgerRow::one(
            "SELECT checkpoint::text AS checkpoint, checkpoint_schema_version FROM prc_process_work
             WHERE stage='{$stageScreening}' AND document_version_id=? AND state='".WorkState::Running->value."' AND input_hash=decode(?,'hex')
             ORDER BY updated_at DESC LIMIT 1",
            [$input->documentVersionId, WorkStoreRepository::inputHash((new ProcessPayloadCodec)->encodeInput($input)->json ?? '')->hex],
        );
        if ($work === null || $work->nullableString('checkpoint') === null) {
            return false;
        }

        $checkpoint = (new ProcessPayloadCodec([new ScreeningStageCodec]))->decodeCheckpoint(
            new VersionedPayload($work->nullableString('checkpoint'), $work->nullableInt('checkpoint_schema_version')),
        );
        $accepted = $checkpoint?->stageProgress;

        return $accepted instanceof ScreeningProgress
            && $accepted->result !== null
            && $accepted->blocked === null
            && $accepted->discovery === null
            && ! $accepted->hybridExcelCompleted
            && ! $accepted->hybridExcelEscalated
            && CanonicalJson::encode($accepted->result->toArray()) === CanonicalJson::encode($progress->result->toArray());
    }

    private function resolveAndStoreColumnMapperContextIfEligible(
        AnalysisRunSnapshot $run,
        ScreeningOutputV2|ScreeningResult $screening,
    ): void {
        if ($this->mapping->columnMapperContext($run->id) !== null) {
            return;
        }

        $metrics = $this->loadRoutingMetrics($run->representationId);
        $guard = ($this->complexityGuard ?? new ComplexityGuard)->evaluate($screening, $metrics);
        if (! in_array($guard->analysisTrack, [ComplexityGuard::TRACK_2A_HYBRID_EXCEL, ComplexityGuard::TRACK_2A_SMETA_RU_STRUCTURED], true)) {
            return;
        }

        $docType = $screening->document_type->value;
        $priorInputs = $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
        $estimatedInputTokens = $metrics->estimatedInputTokens > 0
            ? $metrics->estimatedInputTokens
            : ($priorInputs['estimated_input_tokens'] ?? 0);
        $mapperRequest = new TargetSelectionRequest(
            docType: $docType,
            purpose: TaskPurpose::ColumnMapper,
            tier: $guard->complexityTier,
            requiresRawPdfVision: false,
            estimatedInputTokens: $estimatedInputTokens,
            pageCount: 1,
            isScanned: false,
            expectedPrefixReuses: 1,
            spendScopeKey: DocumentSpendScope::forVersion($run->documentVersionId)->value,
        );
        $this->mapping->storeDocumentRoutingInputs($run->documentVersionId, $mapperRequest);

        $hasActivePolicy = DB::table('llm_routing_policies')
            ->where('purpose', TaskPurpose::ColumnMapper->value)
            ->whereIn('scope_key', array_values(array_unique([$docType, 'any'])))
            ->whereIn('complexity_tier', array_values(array_unique([$guard->complexityTier->value, 'any'])))
            ->where('is_active', true)
            ->exists();
        if (! $hasActivePolicy) {
            return;
        }

        $container = Container::getInstance();
        $resolver = $this->smartResolver ?? ($container->bound(SmartTargetResolver::class) ? $container->make(SmartTargetResolver::class) : null);
        if ($resolver === null) {
            return;
        }

        $resolved = $resolver->resolve($mapperRequest);
        if ($resolved instanceof ResolvedExecutionTarget) {
            $this->mapping->storeColumnMapperContext($run->id, AnalysisContextFactory::fromTarget($resolved));
        }
    }

    private function resolveAndStoreExtractionContext(AnalysisRunSnapshot $run, TargetSelectionRequest $request): void
    {
        $container = Container::getInstance();
        $hasCatalog = DB::table('llm_routing_policies')->exists()
            || DB::table('llm_models')->exists()
            || DB::table('llm_accounts')->exists();
        $resolver = $this->smartResolver ?? ($container->bound(SmartTargetResolver::class) ? $container->make(SmartTargetResolver::class) : null);
        $resolved = ExtractionRoutePolicy::check($request, $hasCatalog ? $resolver?->resolve($request) : null);
        if ($resolved === null) {
            return;
        }

        $pinned = AnalysisContextFactory::fromTarget($resolved);
        // У старых рецептов, ещё не вышедших из screening, публикация читает
        // режим из контекста. Уже созданные задания сохраняют прежний контекст.
        if (! $run->usesPositionPlan() && $resolved->inputMode === AnalysisInputMode::AttachedDocumentDialogue->value) {
            $pinned = AnalysisContextFactory::withOptions($pinned, ['input_mode' => AnalysisInputMode::WindowedStructured->value]);
        }
        $this->mapping->storeExtractionContext($run->id, $pinned);
    }
}
