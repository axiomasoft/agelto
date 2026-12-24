<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Process\Authority\CohortKey;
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
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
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
        private AnalysisRepresentation $representation = new AnalysisRepresentation,
        private CandidateAnalysisRepository $candidates = new CandidateAnalysisRepository,
        private ?RunReadRepository $runReads = null,
        private AnalysisRecipeFactory $recipes = new AnalysisRecipeFactory,
    ) {}

    public function launch(CandidateLaunchCommand $command): string
    {
        $commandId = new ProcessUuid($command->commandId);
        $id = ProcessUuid::derived('candidate-run:'.$commandId->value);
        $reason = 'candidate:'.CanonicalJson::hash([$command->documentVersionId, $command->basisRunId, $command->inputMode->value,
            $command->targetRef, $command->reasoningEffort, $command->actorId]);

        $attached = $command->inputMode === AnalysisInputMode::AttachedDocumentDialogue;

        // Старый полнофайловый базис может не иметь даже страниц. Чтение
        // представления выполняется до блокировки, идентичность проверяем под ней.
        $prepared = null;
        $basisKey = $command->basisRunId ?? $this->candidates->defaultBasis($command->documentVersionId, $attached);
        if ($basisKey !== null && $this->candidates->requestReason($id) === null) {
            $basis = $this->analyses->getRun(new ProcessUuid($basisKey));
            if ($basis->documentVersionId !== $command->documentVersionId) {
                throw new \InvalidArgumentException('Базис другой версии документа.');
            }
            $prepared = $basis->source;
            if ($prepared?->positions === null && ($attached || $prepared !== null || $basis->recipe->supportsLegacyAttachment() || $basis->inputMode === AnalysisInputMode::AttachedDocumentDialogue)) {
                $prepared = $this->representation->source($this->representation->text($basis), $basis->representationHash,
                    $this->representation->coverage($basis), (new AnalysisInputRepository)->extractionMetadata($basis->representationId));
            }
        }

        return $this->transactions->run(function () use ($command, $id, $reason, $attached, $prepared, $basisKey): string {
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
            if ($basisKey !== $basisId->value || ($prepared !== null && $prepared->representationHash != $basis->representationHash)) {
                throw new \InvalidArgumentException('Изменился исходный разбор.');
            }
            $original = $basis->recipe;
            $context = $this->context($command, $attached);
            // У полнофайлового базиса может отсутствовать контракт rows.
            // Переход на позиционный рецепт требует закрепить схему окна.
            $recipe = $prepared !== null && ! $basis->usesPositionPlan()
                ? $this->recipes->make($original->preparationHash, $context, $original->coverage, $original->currency,
                    $original->locale, $original->screening, AnalysisRecipe::POSITION_ANALYZER)
                : new AnalysisRecipe($original->preparationHash, AnalysisRecipe::POSITION_ANALYZER, $original->tasks,
                    $context, $original->coverage, $original->currency, $original->locale, $original->screening, $original->arithmetic);
            $run = new AnalysisRunSnapshot(id: $id, documentVersionId: $versionId, representationId: $basis->representationId,
                representationHash: $basis->representationHash, recipe: $recipe, generation: 1, expectedDocumentHeadGeneration: $document->int('head_generation'),
                expectedAnalysisGeneration: $version->int('analysis_generation'), requestedReason: $reason, source: $prepared,
                runRole: AnalysisRunRole::Candidate, inputMode: $command->inputMode, basisRunId: $basis->id);
            try {
                $basisPlans = $this->plans->plans($basis);
            } catch (PublicationBlocked $blocked) {
                if ($prepared === null || $blocked->reason !== BlockedReason::ExtractionIncomplete) {
                    throw new \InvalidArgumentException('Не удалось восстановить исходный план.', previous: $blocked);
                }
                $basisPlans = [];
            }
            $this->analyses->startCandidateLocked($document->int('id'), $run);
            if ($basisPlans !== [] && ($prepared === null || $basis->source?->positions !== null)) {
                $plans = $this->plans->copyPlansLocked($basisPlans, $run);
            } else {
                $source = $prepared ?? throw new \InvalidArgumentException('Не задан источник окон.');
                $assignments = array_fill(0, $source->pageCount, 1);
                foreach ($basisPlans as $plan) {
                    if ($plan->required instanceof PageRange && $basis->source?->pageCount === $source->pageCount) {
                        for ($page = $plan->required->start; $page < $plan->required->end; $page++) {
                            $assignments[$page] = $plan->estimateOrdinal;
                        }
                    }
                }
                $this->plans->sealDiscoveryLocked($run, new DiscoveryCheckpoint([], $assignments), mappedSheets: $basisPlans === []);
                $plans = $this->plans->plans($run);
            }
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
            $cohort = $document->nullableInt('procurement_id') === null || $platformCode === null ? CohortKey::MANUAL : CohortKey::platform($platformCode);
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

    private function context(CandidateLaunchCommand $command, bool $attached): PinnedLlmContext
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

        return $snapshot->context($connection->account, $connection->origin, $command->inputMode->value);
    }

    private function storeWork(AnalysisRunSnapshot $run, WorkInput $input, ProcessUuid $owner, string $cohort, ?int $platformId): void
    {
        $work = new WorkId(ProcessUuid::derived('candidate-work:'.$owner->value));
        $this->works->storeWork(new StoreWorkData($work, $input, $run->expectedAnalysisGeneration, null, $cohort, $platformId, $run->id, 100,
            ProcessUuid::derived('candidate-work-event:'.$owner->value), ProcessUuid::derived('candidate-work-project:'.$owner->value)));
        $this->works->linkRun($run->id, $work, RunWorkRelation::Created, AccountingRole::Required);
    }
}
