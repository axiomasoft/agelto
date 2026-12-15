<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\RunWorkRelation;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Ai\AnalysisReuseConflict;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Process\Projection\RunReadRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Work\IntentRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Document\AutomaticDownloadPolicy;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Services\Procurement\Extraction\AnalysisReuseService;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\EstimateParsingSettings;
use App\Settings\PipelineConcurrencySettings;
use App\Support\Telemetry\TraceId;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** Independent prepared backlog. No acquisition/source-health predicate, admission or provider call. */
final readonly class AnalysisFeeder implements ReconcileCategory
{
    private const int MAX_ANALYSES = 50;

    private const int MAX_PAGES = 200;

    public function __construct(
        private AnalysisTargetSelector $selector,
        private AnalysisRecipeFactory $recipes,
        private AnalysisRepository $analyses,
        private DocumentWorkRepository $documents,
        private IntentRepository $intents,
        private WorkStoreRepository $works,
        private RunStoreRepository $runs,
        private ProcessTransaction $transactions,
        private AnalysisFeederBackoff $backoff,
        private ?AnalysisReuseService $reuse = null,
        private ?ProcurementSiblingDeduplicator $deduplicator = null,
        private ?RunReadRepository $runReads = null,
    ) {}

    public function name(): string
    {
        return 'analysis_planning';
    }

    public function reconcile(?\Closure $heartbeat = null): int
    {
        $this->backoff->flushSummaryIfDue();
        if ($this->backoff->paused() || ! $this->autoAnalysisEnabled()) {
            return 0;
        }

        $deduplicator = $this->deduplicator ?? app(ProcurementSiblingDeduplicator::class);
        $deduplicator->restoreStaleSuppressions($heartbeat);

        $reuse = $this->reuse ?? app(AnalysisReuseService::class);
        $created = 0;
        // Если заголовок изменился между страницами, версия может переместиться за курсор.
        $seen = [];
        DaemonStopRequested::checkpoint($heartbeat);
        foreach ($this->analyses->preparedPages(self::MAX_PAGES) as $page) {
            $procurements = [];
            foreach ($page as $candidate) {
                if ($candidate->procurementId !== null) {
                    $procurements[] = $candidate->procurementId;
                }
            }
            $duplicates = $procurements === [] ? [] : array_flip($deduplicator->deduplicatePreparedForProcurements($procurements));

            foreach ($page as $candidate) {
                if (isset($duplicates[$candidate->documentId]) || isset($seen[$candidate->documentVersionId])) {
                    continue;
                }

                $seen[$candidate->documentVersionId] = true;
                DaemonStopRequested::checkpoint($heartbeat);
                if ($this->planPrepared($candidate, $reuse)) {
                    if (++$created === self::MAX_ANALYSES) {
                        break 2;
                    }
                } elseif ($this->backoff->paused()) {
                    return $created;
                }
            }
            DaemonStopRequested::checkpoint($heartbeat);
        }

        DaemonStopRequested::checkpoint($heartbeat);

        return $created + $this->requestInitialSources();
    }

    private function planPrepared(PreparedAnalysisCandidate $candidate, AnalysisReuseService $reuse): bool
    {
        try {
            $context = $this->selector->selectForDocument($candidate);
            $hasFile = Storage::disk($candidate->fileDisk)->fileExists($candidate->fileKey);
        } catch (FilesystemException $failure) {
            ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);

            return false;
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() === 'llm_all_routes_exhausted') {
                $this->backoff->exhausted($denied);
            } else {
                ProcessLog::deliveryWarning('analysis_feeder_skipped', [
                    'document_version_id' => $candidate->documentVersionId,
                    'reason' => 'route_denied',
                ], $denied);
            }

            return false;
        }

        if (! $hasFile) {
            if (app(AutomaticDownloadPolicy::class)->enabled()) {
                $this->transactions->run(fn (): bool => $this->documents->ensureAnalysisDownloadLocked(
                    $candidate->documentId,
                    ProcessUuid::derived('analysis-download-recovery:'.$candidate->documentVersionId),
                    $candidate->documentHeadGeneration,
                ));
            }

            return false;
        }

        $run = $this->planRun(candidate: $candidate, context: $context);
        try {
            if ($reuse->tryReuse($candidate, $run)) {
                return true;
            }
        } catch (AnalysisReuseConflict) {
            // Блокировка источника при проверке не должна приводить к платному запуску.
            return false;
        } catch (PolicyUnavailableException $failure) {
            ProcessLog::deliveryWarning('analysis_feeder_policy_unavailable', [
                'document_version_id' => $candidate->documentVersionId,
                'reason' => 'reuse_policy_unavailable',
            ], $failure);

            return false;
        }

        return $this->activate($candidate, $run);
    }

    private function requestInitialSources(): int
    {
        $limit = app(AutomaticDownloadPolicy::class)->initialDemandLimit();
        if (! $this->documents->hasInitialDemandCapacity($limit)) {
            return 0;
        }

        try {
            // No version exists yet. Check the minimum screening route without creating a call
            // or recording fabricated metrics. Actual routing still uses the prepared document.
            $this->selector->selectForLocalInput(new LocalAnalysisInput(RepresentationKind::Text, 1, 0, '{}'));
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() === 'llm_all_routes_exhausted') {
                $this->backoff->exhausted($denied);
            }

            return 0;
        }

        return $this->documents->grantInitialDownloads($limit);
    }

    private function autoAnalysisEnabled(): bool
    {
        try {
            return app(PipelineConcurrencySettings::class)->auto_analysis_enabled;
        } catch (MissingSettings) {
            return false;
        } catch (QueryException $failure) {
            ProcessLog::deliveryWarning('analysis_feeder_policy_unavailable', [
                'setting' => 'auto_analysis_enabled',
                'reason' => 'settings_unavailable',
            ], $failure);

            return false;
        }
    }

    public function launchPrepared(int $versionId, PinnedLlmContext $context, int $actorId, ProcessUuid $requestId, bool $forceFresh = false): void
    {
        $candidate = $this->analyses->preparedCandidate($versionId)
            ?? throw new \InvalidArgumentException('Текущая версия ещё не подготовлена или анализ уже запланирован.');

        $this->launchPreparedCandidate($candidate, $context, $actorId, $requestId, $forceFresh);
    }

    /** Ручная заявка уже прочитала представление. Перед записью повторно проверяются версия и поколение. */
    public function launchPreparedCandidate(
        PreparedAnalysisCandidate $candidate,
        PinnedLlmContext $context,
        int $actorId,
        ProcessUuid $requestId,
        bool $forceFresh,
    ): void {
        $run = $this->planRun(candidate: $candidate, context: $context, reason: 'manual_document_analysis');
        if (! $forceFresh && ($this->reuse ?? app(AnalysisReuseService::class))->tryReuse(
            candidate: $candidate,
            targetRun: $run,
            forceFresh: false,
            manual: true,
            processRunId: $requestId,
            actorId: $actorId,
        )) {
            return;
        }
        if (! $this->activate(candidate: $candidate, run: $run, actorId: $actorId, requestId: $requestId)) {
            throw new \InvalidArgumentException('Версия документа изменилась или анализ уже запланирован.');
        }
    }

    private function planRun(PreparedAnalysisCandidate $candidate, PinnedLlmContext $context, string $reason = 'prepared_backlog'): AnalysisRunSnapshot
    {
        $rawInputMode = $context->options['input_mode'] ?? null;
        $attached = is_string($rawInputMode)
            && $rawInputMode === AnalysisInputMode::AttachedDocumentDialogue->value
            && $context->provider === 'agenthub';
        $inputMode = $attached
            ? AnalysisInputMode::AttachedDocumentDialogue
            : AnalysisInputMode::WindowedStructured;

        if ($attached && (
            ! is_string($context->options['attached_schema'] ?? null)
            || ! is_string($context->options['attached_system'] ?? null)
            || ! is_string($context->options['attached_user'] ?? null)
        )) {
            $context = AnalysisContextFactory::withOptions($context, AttachedEstimateContract::snapshot());
        }

        $windowPages = $this->extractionWindowPages();
        $analyzerVersion = $context->provider === 'openai' && $windowPages < 8
            ? AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER
            : 'estimate-pages/1';
        $recipe = $this->recipes->make(
            preparation: $candidate->preparationHash,
            context: $context,
            coverage: new CoverageStrategy(windowSpan: $windowPages, overlap: 1),
            analyzerVersion: $attached ? AttachedEstimateContract::ANALYZER_VERSION : $analyzerVersion,
        );

        return new AnalysisRunSnapshot(
            id: ProcessUuid::derived('analysis:'.$candidate->documentVersionId.':'.$recipe->hash->hex.':'.$candidate->representationHash->hex),
            documentVersionId: $candidate->documentVersionId,
            representationId: $candidate->representationId,
            representationHash: $candidate->representationHash,
            recipe: $recipe,
            generation: 1,
            expectedDocumentHeadGeneration: $candidate->documentHeadGeneration,
            expectedAnalysisGeneration: $candidate->analysisGeneration + 1,
            requestedReason: $reason,
            inputMode: $inputMode,
        );
    }

    private function extractionWindowPages(): int
    {
        try {
            return max(3, min(8, app(EstimateParsingSettings::class)->api_window_pages));
        } catch (MissingSettings) {
            return 8;
        } catch (QueryException $failure) {
            throw new PolicyUnavailableException('Unable to read extraction window pages from database.', previous: $failure);
        }
    }

    private function activate(PreparedAnalysisCandidate $candidate, AnalysisRunSnapshot $run, ?int $actorId = null, ?ProcessUuid $requestId = null): bool
    {
        $inputs = $run->inputMode === AnalysisInputMode::AttachedDocumentDialogue
            ? (new AttachedDocumentWorkPlanner)->planForRun($run)
            : [new ScreeningInput(
                documentVersionId: $run->documentVersionId,
                representationHash: $run->representationHash,
                screeningRecipeHash: $run->recipe->hash,
            )];

        return $this->transactions->run(function () use ($candidate, $run, $inputs, $actorId, $requestId): bool {
            if (! $this->analyses->startPreparedRunLocked(documentId: $candidate->documentId, run: $run, manual: $requestId !== null)) {
                return false;
            }
            $this->publishInitialWorks(candidate: $candidate, run: $run, inputs: $inputs, actorId: $actorId, requestId: $requestId);

            return true;
        });
    }

    /**
     * The analysis run, intent (for screening), work(s), journal and discovery closure commit together.
     *
     * @param  non-empty-list<ScreeningInput|DocumentExtractionInput>  $inputs
     */
    private function publishInitialWorks(
        PreparedAnalysisCandidate $candidate,
        AnalysisRunSnapshot $run,
        array $inputs,
        ?int $actorId,
        ?ProcessUuid $requestId,
    ): void {
        $primaryInput = $inputs[0];
        $primaryKey = (new WorkIdentity($primaryInput))->key();
        $subject = new SubjectKey(kind: SubjectKind::DocumentVersion, id: $run->documentVersionId);
        // Staging intents never acquired a handler or performed a provider effect.
        $this->intents->retirePendingLocked(stage: StageCode::Screening, subject: $subject);

        $intentId = null;
        if ($primaryInput instanceof ScreeningInput) {
            $intentId = ProcessUuid::derived('analysis-intent:'.$primaryKey->hex);
            $this->works->storeIntent(
                id: $intentId,
                intentKey: $primaryKey,
                stage: StageCode::Screening,
                subject: $subject,
                semanticPolicyHash: $run->recipe->hash,
                accessPolicyHash: $run->representationHash,
                cycleSeq: 1,
                expectedHeadGeneration: $run->expectedDocumentHeadGeneration,
                state: IntentState::Active,
            );
        }

        $processRunId = $requestId ?? ProcessUuid::derived('analysis-process:'.$primaryKey->hex);
        if ($requestId === null) {
            $parent = ($this->runReads ?? new RunReadRepository)->latestPrepareTraceForDocumentVersion($run->documentVersionId);
            $runConfig = [
                'pipeline' => 'analysis',
                'recipe_hash' => $run->recipe->hash->hex,
                'trace_id' => $parent !== null ? $parent['trace_id'] : TraceId::fromUuid($processRunId),
            ];
            if ($parent !== null) {
                $runConfig['parent_work_id'] = $parent['work_id'];
            }
            $this->runs->storeRun(
                id: $processRunId,
                kind: $actorId === null ? RunKind::Profile : RunKind::Manual,
                triggerKey: 'analysis:'.$primaryKey->hex,
                profileId: null,
                configuration: new VersionedPayload(
                    json: CanonicalJson::encode($runConfig),
                    schemaVersion: 1,
                ),
                requestedBy: $actorId,
                eventId: ProcessUuid::derived('analysis-run-event:'.$primaryKey->hex),
                projectionMessageId: ProcessUuid::derived('analysis-run-project:'.$primaryKey->hex),
            );
        }

        $platformCode = $candidate->platformId === null
            ? null
            : ($candidate->platformCode ?? (string) $candidate->platformId);

        foreach ($inputs as $index => $input) {
            $itemKey = $index === 0 ? $primaryKey : (new WorkIdentity($input))->key();
            $workId = new WorkId(ProcessUuid::derived('analysis-work:'.$itemKey->hex));
            $this->works->storeWork(new StoreWorkData(
                id: $workId,
                input: $input,
                inputRevision: $run->expectedAnalysisGeneration,
                intentId: $index === 0 ? $intentId : null,
                cohortKey: $candidate->procurementId === null || $platformCode === null ? 'manual' : 'platform:'.$platformCode,
                platformId: $candidate->platformId,
                originRunId: $processRunId,
                priority: $candidate->priority,
                eventId: ProcessUuid::derived('analysis-work-event:'.$itemKey->hex),
                projectionMessageId: ProcessUuid::derived('analysis-work-project:'.$itemKey->hex),
            ));
            $this->works->linkRun(
                runId: $processRunId,
                workId: $workId,
                relation: RunWorkRelation::Created,
                role: AccountingRole::Required,
            );
        }

        $this->runs->completeCreatedRunLocked(
            runId: $processRunId,
            eventId: ProcessUuid::derived('analysis-close:'.$primaryKey->hex),
            projectionMessageId: ProcessUuid::derived('analysis-close-project:'.$primaryKey->hex),
            actor: $actorId === null ? ActorKind::System : ActorKind::Operator,
            actorId: $actorId,
        );
    }
}
