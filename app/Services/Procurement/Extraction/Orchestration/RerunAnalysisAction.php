<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\ReanalysisSource;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\RunWorkRelation;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Models\Procurement\Ai\Analysis;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Process\Projection\RunReadRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Work\IntentRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Support\Telemetry\TraceId;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Str;

/** Explicit new analysis intent; accepted results and financial history are never reset. */
final readonly class RerunAnalysisAction
{
    public function __construct(
        private AnalysisTargetSelector $selector,
        private AnalysisRecipeFactory $recipes,
        private AnalysisRepository $analyses,
        private WorkStoreRepository $works,
        private RunStoreRepository $runs,
        private ProcessTransaction $transactions,
        private ?IntentRepository $intents = null,
        private ?RunReadRepository $runReads = null,
    ) {}

    /**
     * Reruns on the target the routing policies choose now, like a fresh automatic analysis.
     * Callers that already pinned a context pass it to runFromRun() instead.
     */
    public function run(Analysis $analysis, ?ProcessUuid $commandId = null, ?int $actorId = null): WorkId
    {
        $previousRunId = new ProcessUuid(
            $analysis->analysis_run_id ?? throw new \InvalidArgumentException('An accepted canonical run is required.'),
        );

        return $this->runFromRun(
            $previousRunId,
            context: $this->routedContextForVersion($analysis->document_version_id),
            commandId: $commandId,
            actorId: $actorId,
        );
    }

    /**
     * Target chosen by the routing policies (AnalysisTargetSelector) for a version that may
     * already have an analysis run. Shared by the analysis view rerun, the fixture rerun,
     * the pipeline retry and the CLI default.
     *
     * @throws \InvalidArgumentException when the version has no prepared representation
     * @throws OperationDenied when every route is exhausted
     */
    public function routedContextForVersion(int $documentVersionId): PinnedLlmContext
    {
        $candidate = $this->analyses->rerunCandidate($documentVersionId)
            ?? throw new \InvalidArgumentException('Для повторного анализа нужно подготовленное представление документа.');

        return $this->selector->selectForDocument($candidate);
    }

    /** Same routing for a prepared text without a stored representation (CLI dry-run). */
    public function routedContextForLocalInput(LocalAnalysisInput $input): PinnedLlmContext
    {
        return $this->selector->selectForLocalInput($input);
    }

    public function runFromRun(
        ProcessUuid $previousRunId,
        PinnedLlmContext $context,
        ?ProcessUuid $commandId = null,
        ?int $actorId = null,
        bool $requestQueued = false,
    ): WorkId {
        $previousRun = $this->analyses->getRun($previousRunId);
        $currentRep = $this->analyses->currentPreparedRepresentation($previousRun->documentVersionId);
        $representationId = $currentRep['representation_id'] ?? $previousRun->representationId;
        $representationHash = $currentRep['representation_hash'] ?? $previousRun->representationHash;
        $preparationHash = $currentRep['preparation_hash'] ?? $previousRun->recipe->preparationHash;

        $commandId ??= new ProcessUuid((string) Str::uuid());
        $runId = ProcessUuid::derived('analysis-command:'.$commandId->value);
        $workId = new WorkId(ProcessUuid::derived('analysis-command-work:'.$commandId->value));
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

        $analyzerVersion = match (true) {
            $attached => AttachedEstimateContract::ANALYZER_VERSION,
            $previousRun->recipe->analyzerVersion === AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER => AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER,
            default => 'estimate-pages/1',
        };
        $recipe = $this->recipes->make(
            preparation: $preparationHash,
            context: $context,
            coverage: $previousRun->recipe->coverage,
            analyzerVersion: $analyzerVersion,
        );

        return $this->transactions->run(function () use ($previousRun, $representationId, $representationHash, $commandId, $runId, $workId, $recipe, $attached, $inputMode, $actorId, $requestQueued): WorkId {
            $source = $this->analyses->rerunSourceLocked(previousRun: $previousRun, commandRunId: $runId);
            if ($source === null) {
                return $workId;
            }
            $run = new AnalysisRunSnapshot(
                id: $runId,
                documentVersionId: $previousRun->documentVersionId,
                representationId: $representationId,
                representationHash: $representationHash,
                recipe: $recipe,
                generation: 1,
                expectedDocumentHeadGeneration: $source->documentHeadGeneration,
                expectedAnalysisGeneration: $source->nextAnalysisGeneration,
                requestedReason: 'manual_reanalysis:'.$commandId->value,
                supersedesRunId: $previousRun->id,
                inputMode: $inputMode,
            );
            $this->analyses->storeRunLocked($run);

            $inputs = $attached
                ? (new AttachedDocumentWorkPlanner)->planForRun($run)
                : [new ScreeningInput(
                    documentVersionId: $previousRun->documentVersionId,
                    representationHash: $representationHash,
                    screeningRecipeHash: $recipe->hash,
                )];

            return $this->publishRerunWorks(
                run: $run,
                source: $source,
                inputs: $inputs,
                commandId: $commandId,
                actorId: $actorId,
                requestQueued: $requestQueued,
            );
        });
    }

    /**
     * Publish the new manual intent/work(s) and close its process run in the caller's transaction.
     *
     * @param  non-empty-list<ScreeningInput|DocumentExtractionInput>  $inputs
     */
    private function publishRerunWorks(
        AnalysisRunSnapshot $run,
        ReanalysisSource $source,
        array $inputs,
        ProcessUuid $commandId,
        ?int $actorId,
        bool $requestQueued,
    ): WorkId {
        $primaryInput = $inputs[0];
        $primaryWorkId = new WorkId(ProcessUuid::derived('analysis-command-work:'.$commandId->value));
        $subject = new SubjectKey(kind: SubjectKind::DocumentVersion, id: $run->documentVersionId);
        ($this->intents ?? app(IntentRepository::class))->retirePendingLocked(stage: StageCode::Screening, subject: $subject);

        $intentId = null;
        if ($primaryInput instanceof ScreeningInput) {
            $intentId = ProcessUuid::derived('analysis-command-intent:'.$commandId->value);
            $primaryIdentity = $source->previousScreeningWorkId !== null
                ? new WorkIdentity(
                    input: $primaryInput,
                    manualRetryIntentId: $intentId,
                    retryOfWorkId: $source->previousScreeningWorkId,
                )
                : new WorkIdentity(input: $primaryInput);
            $this->works->storeIntent(
                id: $intentId,
                intentKey: $primaryIdentity->key(),
                stage: StageCode::Screening,
                subject: $subject,
                semanticPolicyHash: $run->recipe->hash,
                accessPolicyHash: $run->representationHash,
                cycleSeq: $run->expectedAnalysisGeneration,
                expectedHeadGeneration: $run->expectedDocumentHeadGeneration,
                state: IntentState::Active,
            );
        } else {
            $primaryIdentity = new WorkIdentity(input: $primaryInput);
        }

        if (! $requestQueued) {
            $parent = ($this->runReads ?? new RunReadRepository)->latestPrepareTraceForDocumentVersion($run->documentVersionId);
            $runConfig = [
                'pipeline' => 'analysis',
                'manual_reanalysis' => true,
                'trace_id' => TraceId::fromUuid($run->id),
            ];
            if ($parent !== null) {
                $runConfig['source_trace_id'] = $parent['trace_id'];
                $runConfig['parent_work_id'] = $parent['work_id'];
            }
            $this->runs->storeRun(
                id: $run->id,
                kind: RunKind::Manual,
                triggerKey: 'analysis-command:'.$commandId->value,
                profileId: null,
                configuration: new VersionedPayload(json: CanonicalJson::encode($runConfig), schemaVersion: 1),
                requestedBy: $actorId,
                eventId: ProcessUuid::derived('analysis-command-event:'.$commandId->value),
                projectionMessageId: ProcessUuid::derived('analysis-command-project:'.$commandId->value),
            );
        }

        foreach ($inputs as $index => $input) {
            $itemWorkId = $index === 0
                ? $primaryWorkId
                : new WorkId(ProcessUuid::derived('analysis-command-work:'.$commandId->value.':slice:'.$index));
            $itemIdentity = $index === 0 ? $primaryIdentity : new WorkIdentity(input: $input);
            $suffix = $index === 0 ? '' : ':slice:'.$index;
            $this->works->storeWork(new StoreWorkData(
                id: $itemWorkId,
                input: $input,
                inputRevision: $run->expectedAnalysisGeneration,
                intentId: $index === 0 ? $intentId : null,
                cohortKey: $source->cohortKey,
                platformId: $source->platformId,
                originRunId: $run->id,
                priority: 100,
                eventId: ProcessUuid::derived('analysis-command-work-event:'.$commandId->value.$suffix),
                projectionMessageId: ProcessUuid::derived('analysis-command-work-project:'.$commandId->value.$suffix),
                identity: $itemIdentity,
            ));
            $this->works->linkRun(
                runId: $run->id,
                workId: $itemWorkId,
                relation: RunWorkRelation::Created,
                role: AccountingRole::Required,
            );
        }

        $this->runs->completeCreatedRunLocked(
            runId: $run->id,
            eventId: ProcessUuid::derived('analysis-command-close:'.$commandId->value),
            projectionMessageId: ProcessUuid::derived('analysis-command-close-project:'.$commandId->value),
            actor: ActorKind::Operator,
            actorId: $actorId,
        );

        return $primaryWorkId;
    }
}
