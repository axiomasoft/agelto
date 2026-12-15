<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\RunWorkRelation;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Ai\Execution\CandidateAnalysisRepository;
use App\Repositories\Procurement\Process\Projection\RunReadRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\ExecutionTargetSnapshot;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\DirectAnalysisModels;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Support\Telemetry\TraceId;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use Illuminate\Support\Str;

final readonly class LaunchCandidateAnalysisAction
{
    public function __construct(private AnalysisProviderConnections $profiles, private AnalysisRepository $analyses,
        private AnalysisPlanRepository $plans, private AnalysisRunReadRepository $reader, private WorkStoreRepository $works,
        private RunStoreRepository $runs, private ProcessTransaction $transactions, private ExecutionTargetRepository $targets,
        private ?AttachedDocumentWorkPlanner $attachedPlanner = null,
        private CandidateAnalysisRepository $candidates = new CandidateAnalysisRepository,
        private ?RunReadRepository $runReads = null,
    ) {}

    public function launch(CandidateLaunchCommand $command): string
    {
        $commandId = new ProcessUuid($command->commandId);
        $id = ProcessUuid::derived('candidate-run:'.$commandId->value);
        $reason = 'candidate:'.CanonicalJson::hash([$command->documentVersionId, $command->basisRunId, $command->inputMode->value,
            $command->targetRef, $command->reasoningEffort, $command->actorId]);

        $attached = $command->inputMode === AnalysisInputMode::AttachedDocumentDialogue;
        $contract = $attached ? AttachedEstimateContract::snapshot() : [];

        return $this->transactions->run(function () use ($command, $id, $reason, $attached, $contract): string {
            $versionId = $command->documentVersionId;
            $document = $this->candidates->lockDocument($versionId);
            $version = $this->candidates->lockVersion($versionId);
            $existing = $this->candidates->requestReason($id);
            if ($existing !== null) {
                if ($existing->string('requested_reason') !== $reason) {
                    throw new \InvalidArgumentException('Параметры повторной команды отличаются.');
                }

                return $id->value;
            }
            if ($version === null || $document === null || $document->nullableInt('current_version_id') !== $versionId) {
                throw new \InvalidArgumentException('Для запуска требуется текущая версия документа.');
            }
            if ($this->reader->activeCandidates($versionId)->count() >= config()->integer('llm.max_concurrent_candidates_per_document', 5)) {
                throw new \InvalidArgumentException('Достигнут лимит параллельных разборов.');
            }
            if ($attached) {
                $basisId = new ProcessUuid($command->basisRunId
                    ?? $version->nullableString('published_analysis_run_id')
                    ?? $version->nullableString('current_analysis_run_id')
                    ?? throw new \InvalidArgumentException('Требуется исходный разбор этой версии.'));
                if ($this->candidates->lockPreparedBasis($basisId, $versionId) === null) {
                    throw new \InvalidArgumentException('Требуется исходный разбор этой версии с подготовленным представлением.');
                }
            } else {
                $basisId = new ProcessUuid($command->basisRunId ?? $version->nullableString('published_analysis_run_id')
                    ?? throw new \InvalidArgumentException('Требуется опубликованный исходный разбор этой версии.'));
                if ($this->candidates->lockPublishedBasis($basisId, $versionId) === null) {
                    throw new \InvalidArgumentException('Требуется опубликованный исходный разбор этой версии.');
                }
            }
            $basis = $this->analyses->getRun($basisId);
            $planningBasis = $basis;
            $visited = [$planningBasis->id->value => true];
            while (! $attached && $planningBasis->inputMode === AnalysisInputMode::AttachedDocumentDialogue) {
                $nextId = $planningBasis->basisRunId ?? $this->analyses->reusedFromRunId($planningBasis->id);
                if ($nextId === null || isset($visited[$nextId->value])) {
                    throw new \InvalidArgumentException('Требуется исходный разбор с оконным планом.');
                }
                $visited[$nextId->value] = true;
                $planningBasis = $this->analyses->getRun($nextId);
            }
            $original = $planningBasis->recipe;
            $context = $this->context($command, $attached, $contract);
            $recipe = new AnalysisRecipe($original->preparationHash, $attached ? AttachedEstimateContract::ANALYZER_VERSION : $original->analyzerVersion, $original->tasks,
                $context, $original->coverage, $original->currency, $original->locale,
                $original->screening, $original->arithmetic);
            $run = new AnalysisRunSnapshot(id: $id, documentVersionId: $versionId, representationId: $basis->representationId,
                representationHash: $basis->representationHash, recipe: $recipe, generation: 1, expectedDocumentHeadGeneration: $document->int('head_generation'),
                expectedAnalysisGeneration: $version->int('analysis_generation'), requestedReason: $reason, source: $basis->source,
                runRole: AnalysisRunRole::Candidate, inputMode: $command->inputMode, basisRunId: $basis->id);
            try {
                $basisPlans = $attached ? [] : $this->plans->plans($planningBasis);
            } catch (PublicationBlocked $blocked) {
                // A basis without sealed estimates is an operator input error here, not a publication failure.
                throw new \InvalidArgumentException('Для запуска кандидатного анализа требуется непустой план окон.', previous: $blocked);
            }
            $this->analyses->startCandidateLocked($document->int('id'), $run);
            $plans = $basisPlans === [] ? [] : $this->plans->copyPlansLocked($basisPlans, $run);
            $parent = ($this->runReads ?? new RunReadRepository)->latestPrepareTraceForDocumentVersion($versionId);
            $runConfig = [
                'pipeline' => 'analysis',
                'profile' => $command->targetRef,
                'trace_id' => TraceId::fromUuid($id),
            ];
            if ($parent !== null) {
                $runConfig['source_trace_id'] = $parent['trace_id'];
                $runConfig['parent_work_id'] = $parent['work_id'];
            }
            $this->runs->storeRun($id, RunKind::Manual, 'candidate:'.$command->commandId, null,
                new VersionedPayload(CanonicalJson::encode($runConfig), 1),
                $command->actorId, ProcessUuid::derived('candidate-created:'.$id->value), ProcessUuid::derived('candidate-projection:'.$id->value));
            $platformId = $document->nullableInt('platform_id');
            $platformCode = $platformId === null
                ? null
                : ($this->candidates->platformCode($platformId) ?? (string) $platformId);
            $cohort = $document->nullableInt('procurement_id') === null || $platformCode === null ? 'manual' : 'platform:'.$platformCode;
            if ($attached) {
                $planner = $this->attachedPlanner ?? new AttachedDocumentWorkPlanner;
                $attachedSegmentRanges = $this->attachedSegmentRanges($planner, $basis);
                $attachedInputs = $planner->planForRun($run, segmentRanges: $attachedSegmentRanges);
                foreach ($attachedInputs as $attachedInput) {
                    $owner = $attachedInput->sliceIndex === null
                        ? $id
                        : ProcessUuid::derived($id->value.':slice:'.$attachedInput->sliceIndex);
                    $this->storeWork($run, $attachedInput, $owner, $cohort, $platformId);
                }
            }
            foreach ($plans as $plan) {
                foreach ($plan->windows as $window) {
                    $this->storeWork($run, new ExtractionWindowInput($id, $window->windowKey, $recipe->hash), $window->id, $cohort, $platformId);
                }
            }
            $this->runs->completeCreatedRunLocked($id, ProcessUuid::derived('candidate-close:'.$id->value),
                ProcessUuid::derived('candidate-close-projection:'.$id->value), ActorKind::Operator, $command->actorId);

            return $id->value;
        });
    }

    /** @param array<string,string> $contract */
    private function context(CandidateLaunchCommand $command, bool $attached, array $contract): PinnedLlmContext
    {
        if (str_starts_with($command->targetRef, 'direct:')) {
            if ($attached || $command->reasoningEffort !== null) {
                throw new \InvalidArgumentException('Для модели по API выберите построчный разбор.');
            }

            return DirectAnalysisModels::resolve($command->targetRef);
        }

        $local = ! $attached && $command->reasoningEffort === null && array_key_exists($command->targetRef, $this->profiles->profileOptions());
        if ($local || ! Str::isUuid($command->targetRef)) {
            if ($attached || $command->reasoningEffort !== null) {
                throw new \InvalidArgumentException('Локальный профиль поддерживает оконный режим с настроенным в ENV усилием.');
            }

            return $this->profiles->named($command->targetRef)->context;
        }
        $target = $this->targets->selectable($command->targetRef);
        $snapshot = ExecutionTargetSnapshot::select($target, $command->reasoningEffort, $attached);
        $connection = AgeltoAgentHubConnection::configured($snapshot->connectionId);

        return $snapshot->context($connection->account, $connection->origin, $command->inputMode->value, $contract);
    }

    private function storeWork(AnalysisRunSnapshot $run, WorkInput $input, ProcessUuid $owner, string $cohort, ?int $platformId): void
    {
        $work = new WorkId(ProcessUuid::derived('candidate-work:'.$owner->value));
        $this->works->storeWork(new StoreWorkData($work, $input, $run->expectedAnalysisGeneration, null, $cohort, $platformId, $run->id, 100,
            ProcessUuid::derived('candidate-work-event:'.$owner->value), ProcessUuid::derived('candidate-work-project:'.$owner->value)));
        $this->works->linkRun($run->id, $work, RunWorkRelation::Created, AccountingRole::Required);
    }

    /**
     * @return ?list<array{page_start: int, page_end: int, estimate_ordinal: int}>
     */
    private function attachedSegmentRanges(AttachedDocumentWorkPlanner $planner, AnalysisRunSnapshot $basis): ?array
    {
        $cursor = $basis;
        $visited = [$cursor->id->value => true];
        while ($cursor->inputMode === AnalysisInputMode::AttachedDocumentDialogue && $cursor->basisRunId !== null) {
            if (isset($visited[$cursor->basisRunId->value])) {
                break;
            }
            $visited[$cursor->basisRunId->value] = true;
            $cursor = $this->analyses->getRun($cursor->basisRunId);
        }

        $sourcePageCount = $cursor->source !== null ? $cursor->source->pageCount : null;
        $repRow = $sourcePageCount === null
            ? $this->candidates->pageCount($basis->representationId)
            : null;
        $pageCount = $sourcePageCount ?? ($repRow !== null ? $repRow->nullableInt('page_count') : null) ?? 0;
        if ($pageCount < 1) {
            return null;
        }

        if ($cursor->inputMode !== AnalysisInputMode::AttachedDocumentDialogue) {
            try {
                $plans = $this->plans->plans($cursor);
            } catch (PublicationBlocked) {
                return null;
            }

            return $planner->segmentRangesFromPlans($plans, $pageCount);
        }

        return null;
    }
}
