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
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\Execution\CandidateAnalysisRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Work\IntentRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Document\AutomaticDownloadPolicy;
use App\Services\Procurement\Document\DocumentPriorityScorer;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Services\Procurement\Extraction\AnalysisReuseService;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\EstimateParsingSettings;
use App\Settings\PipelineConcurrencySettings;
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
        private ?DocumentPriorityScorer $priorityScorer = null,
        private CandidateAnalysisRepository $candidates = new CandidateAnalysisRepository,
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
        $deduplicator->restoreStaleSuppressions();

        $scorer = $this->priorityScorer ?? app(DocumentPriorityScorer::class);
        $reuse = $this->reuse ?? app(AnalysisReuseService::class);
        $created = 0;
        /** @var list<int> $skippedVersionIds */
        $skippedVersionIds = [];
        $pageLimit = 50;
        $maxPages = 200;

        for ($page = 0; $page < $maxPages && $created < $pageLimit; $page++) {
            $heartbeat?->__invoke();
            $backlog = $this->analyses->preparedBacklog($skippedVersionIds, $pageLimit);
            if ($backlog === []) {
                break;
            }
            $fetchedCount = count($backlog);

            $dedupedDocIds = [];
            $procurementIds = [];
            foreach ($backlog as $candidate) {
                if ($candidate->procurementId !== null) {
                    $procurementIds[] = $candidate->procurementId;
                }
            }
            if ($procurementIds !== []) {
                $dedupedDocIds = $deduplicator->deduplicatePreparedForProcurements($procurementIds);
                if ($dedupedDocIds !== []) {
                    $dedupSet = array_flip($dedupedDocIds);
                    $backlog = array_values(array_filter(
                        $backlog,
                        static fn (PreparedAnalysisCandidate $candidate): bool => ! isset($dedupSet[$candidate->documentId]),
                    ));
                }
            }

            $scored = [];
            foreach ($backlog as $candidate) {
                $scored[] = ['candidate' => $candidate, 'priority' => $scorer->scoreCandidate($candidate)];
            }
            usort($scored, static fn (array $a, array $b): int => ($a['priority'] <=> $b['priority'])
                ?: ($a['candidate']->documentVersionId <=> $b['candidate']->documentVersionId));

            $skippedBefore = count($skippedVersionIds);
            foreach ($scored as ['candidate' => $candidate, 'priority' => $priority]) {
                $heartbeat?->__invoke();
                try {
                    $context = $this->selector->selectForDocument($candidate);
                    $hasFile = Storage::disk($candidate->fileDisk)->fileExists($candidate->fileKey);
                } catch (FilesystemException $failure) {
                    ProcessLog::dependencyUnavailable(Dependency::Storage, $failure);
                    $skippedVersionIds[] = $candidate->documentVersionId;

                    continue;
                } catch (OperationDenied $denied) {
                    if ($denied->getMessage() === 'llm_all_routes_exhausted') {
                        $this->backoff->exhausted($denied);
                        if ($this->backoff->paused()) {
                            return $created;
                        }
                        $skippedVersionIds[] = $candidate->documentVersionId;

                        continue;
                    }
                    ProcessLog::deliveryWarning('analysis_feeder_skipped', [
                        'document_version_id' => $candidate->documentVersionId,
                        'reason' => $denied->getMessage(),
                    ]);
                    $skippedVersionIds[] = $candidate->documentVersionId;

                    continue;
                }
                if (! $hasFile) {
                    if (app(AutomaticDownloadPolicy::class)->enabled()) {
                        $this->transactions->run(fn (): bool => $this->documents->ensureAnalysisDownloadLocked(
                            $candidate->documentId,
                            ProcessUuid::derived('analysis-download-recovery:'.$candidate->documentVersionId),
                            $candidate->documentHeadGeneration,
                        ));
                    }
                    $skippedVersionIds[] = $candidate->documentVersionId;

                    continue;
                }
                $run = $this->planRun(candidate: $candidate, context: $context);
                try {
                    if ($reuse->tryReuse($candidate, $run)) {
                        $created++;

                        continue;
                    }
                } catch (PolicyUnavailableException $failure) {
                    ProcessLog::deliveryWarning('analysis_feeder_policy_unavailable', [
                        'document_version_id' => $candidate->documentVersionId,
                        'reason' => $failure->getMessage(),
                    ]);
                    $skippedVersionIds[] = $candidate->documentVersionId;

                    continue;
                }
                $activated = $this->activate(candidate: $candidate, run: $run, priority: $priority);
                if ($activated === 0) {
                    $skippedVersionIds[] = $candidate->documentVersionId;

                    continue;
                }
                $created += $activated;
            }

            if ($fetchedCount < $pageLimit || (count($skippedVersionIds) === $skippedBefore && $dedupedDocIds === [])) {
                break;
            }
        }

        $heartbeat?->__invoke();

        return $created + $this->requestInitialSources();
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
                'reason' => $failure->getMessage(),
            ]);

            return false;
        }
    }

    public function launchPrepared(int $versionId, PinnedLlmContext $context, int $actorId, ProcessUuid $requestId, bool $forceFresh = false): void
    {
        $candidate = $this->analyses->preparedCandidate($versionId)
            ?? throw new \InvalidArgumentException('Текущая версия ещё не подготовлена или анализ уже запланирован.');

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
        $priority = ($this->priorityScorer ?? app(DocumentPriorityScorer::class))->scoreCandidate($candidate);
        if ($this->activate(candidate: $candidate, run: $run, actorId: $actorId, requestId: $requestId, priority: $priority) === 0) {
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
        } catch (MissingSettings|QueryException) {
            return 8;
        }
    }

    private function activate(PreparedAnalysisCandidate $candidate, AnalysisRunSnapshot $run, ?int $actorId = null, ?ProcessUuid $requestId = null, int $priority = 100): int
    {
        $inputs = $run->inputMode === AnalysisInputMode::AttachedDocumentDialogue
            ? (new AttachedDocumentWorkPlanner)->planForRun($run)
            : [new ScreeningInput(
                documentVersionId: $run->documentVersionId,
                representationHash: $run->representationHash,
                screeningRecipeHash: $run->recipe->hash,
            )];

        return $this->transactions->run(function () use ($candidate, $run, $inputs, $actorId, $requestId, $priority): int {
            if (! $this->analyses->startPreparedRunLocked(documentId: $candidate->documentId, run: $run, manual: $requestId !== null)) {
                return 0;
            }
            $this->publishInitialWorks(candidate: $candidate, run: $run, inputs: $inputs, actorId: $actorId, requestId: $requestId, priority: $priority);

            return 1;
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
        int $priority = 100,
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
            $this->runs->storeRun(
                id: $processRunId,
                kind: $actorId === null ? RunKind::Profile : RunKind::Manual,
                triggerKey: 'analysis:'.$primaryKey->hex,
                profileId: null,
                configuration: new VersionedPayload(
                    json: CanonicalJson::encode(['pipeline' => 'analysis', 'recipe_hash' => $run->recipe->hash->hex]),
                    schemaVersion: 1,
                ),
                requestedBy: $actorId,
                eventId: ProcessUuid::derived('analysis-run-event:'.$primaryKey->hex),
                projectionMessageId: ProcessUuid::derived('analysis-run-project:'.$primaryKey->hex),
            );
        }

        $platformCode = $candidate->platformId === null
            ? null
            : ($this->candidates->platformCode($candidate->platformId) ?? (string) $candidate->platformId);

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
                priority: $priority,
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
