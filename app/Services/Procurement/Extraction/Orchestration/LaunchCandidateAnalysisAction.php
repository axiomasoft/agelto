<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Llm\AgentHub\ExecutionTargetSnapshot;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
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
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Str;

final readonly class LaunchCandidateAnalysisAction
{
    public function __construct(private AnalysisProviderConnections $profiles, private AnalysisRepository $analyses,
        private AnalysisPlanRepository $plans, private AnalysisRunReadRepository $reader, private WorkStoreRepository $works,
        private RunStoreRepository $runs, private ProcessTransaction $transactions, private ExecutionTargetRepository $targets,
        private ?AttachedDocumentWorkPlanner $attachedPlanner = null) {}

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
            $document = LedgerRow::one('SELECT d.id,d.head_generation,d.current_version_id,d.platform_id,d.procurement_id FROM prc_documents d
                JOIN prc_document_versions v ON v.document_id=d.id WHERE v.id=? FOR UPDATE OF d', [$versionId]);
            $version = LedgerRow::one('SELECT analysis_generation,published_analysis_run_id FROM prc_document_versions WHERE id=? FOR UPDATE', [$versionId]);
            $existing = LedgerRow::one('SELECT requested_reason FROM prc_analysis_runs WHERE id=?', [$id->value]);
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
            $basisId = new ProcessUuid($command->basisRunId ?? $version->nullableString('published_analysis_run_id')
                ?? throw new \InvalidArgumentException('Требуется опубликованный исходный разбор этой версии.'));
            if (LedgerRow::one("SELECT id FROM prc_analysis_runs WHERE id=? AND document_version_id=?
                AND publication_status='published' FOR UPDATE", [$basisId->value, $versionId]) === null) {
                throw new \InvalidArgumentException('Требуется опубликованный исходный разбор этой версии.');
            }
            $basis = $this->analyses->getRun($basisId);
            $planningBasis = $basis;
            while (! $attached && $planningBasis->inputMode === AnalysisInputMode::AttachedDocumentDialogue) {
                $planningBasis = $this->analyses->getRun($planningBasis->basisRunId
                    ?? throw new \InvalidArgumentException('Требуется исходный разбор с оконным планом.'));
            }
            $original = $planningBasis->recipe;
            $context = $this->context($command, $attached, $contract);
            $recipe = new AnalysisRecipe($original->preparationHash, $attached ? 'attached-estimate/1' : $original->analyzerVersion, $original->tasks,
                $context, $original->coverage, $original->currency, $original->locale,
                $original->screening, $original->arithmetic);
            $run = new AnalysisRunSnapshot(id: $id, documentVersionId: $versionId, representationId: $basis->representationId,
                representationHash: $basis->representationHash, recipe: $recipe, generation: 1, expectedDocumentHeadGeneration: $document->int('head_generation'),
                expectedAnalysisGeneration: $version->int('analysis_generation'), requestedReason: $reason, source: $basis->source,
                runRole: AnalysisRunRole::Candidate, inputMode: $command->inputMode, basisRunId: $basis->id);
            $basisPlans = $attached ? [] : $this->plans->plans($planningBasis);
            if (! $attached && $basisPlans === []) {
                throw new \InvalidArgumentException('Для запуска кандидатного анализа требуется непустой план окон.');
            }
            $this->analyses->startCandidateLocked($document->int('id'), $run);
            $plans = $attached ? [] : $this->copyPlans($basisPlans, $run);
            $this->runs->storeRun($id, RunKind::Manual, 'candidate:'.$command->commandId, null,
                new VersionedPayload(CanonicalJson::encode(['pipeline' => 'analysis', 'profile' => $command->targetRef]), 1),
                $command->actorId, ProcessUuid::derived('candidate-created:'.$id->value), ProcessUuid::derived('candidate-projection:'.$id->value));
            $platformId = $document->nullableInt('platform_id');
            $platformCode = $platformId === null
                ? null
                : (LedgerRow::one('SELECT code FROM prc_platforms WHERE id=?', [$platformId])?->string('code') ?? (string) $platformId);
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
        $local = ! $attached && $command->reasoningEffort === null && array_key_exists($command->targetRef, $this->profiles->profileOptions());
        if ($local || ! Str::isUuid($command->targetRef)) {
            if ($attached || $command->reasoningEffort !== null) {
                throw new \InvalidArgumentException('Локальный профиль поддерживает оконный режим с настроенным в ENV усилием.');
            }

            return $this->profiles->named($command->targetRef)->context;
        }
        $target = $this->targets->selectable($command->targetRef);
        $snapshot = ExecutionTargetSnapshot::select($target, $command->reasoningEffort, $attached);
        $connection = AgentHubConnection::configured($snapshot->connectionId);

        return $snapshot->context($connection, $command->inputMode->value, $contract);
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
        while ($cursor->inputMode === AnalysisInputMode::AttachedDocumentDialogue && $cursor->basisRunId !== null) {
            $cursor = $this->analyses->getRun($cursor->basisRunId);
        }

        $sourcePageCount = $cursor->source !== null ? $cursor->source->pageCount : null;
        $repRow = $sourcePageCount === null
            ? LedgerRow::one('SELECT page_count FROM prc_document_representations WHERE id = ?', [$basis->representationId])
            : null;
        $pageCount = $sourcePageCount ?? ($repRow !== null ? $repRow->nullableInt('page_count') : null) ?? 0;
        if ($pageCount < 1) {
            return null;
        }

        if ($cursor->inputMode !== AnalysisInputMode::AttachedDocumentDialogue) {
            $plans = $this->plans->plans($cursor);

            return $planner->segmentRangesFromPlans($plans, $pageCount);
        }

        return null;
    }

    /**
     * @param  list<AnalysisWindowPlan>  $basisPlans
     * @return list<AnalysisWindowPlan>
     */
    private function copyPlans(array $basisPlans, AnalysisRunSnapshot $run): array
    {
        $plans = [];
        foreach ($basisPlans as $original) {
            $windows = [];
            foreach ($original->windows as $source) {
                $window = new AnalysisWindowSnapshot(ProcessUuid::derived('analysis-window:'.$run->id->value.':'.$source->windowKey),
                    $run, $source->windowKey, $source->range, $source->estimateOrdinal, $source->sourceAnchors);
                $this->analyses->storeWindowLocked($window);
                $windows[] = $window;
            }
            $plans[] = new AnalysisWindowPlan($run, $original->estimateOrdinal, $original->required, $windows);
        }
        $this->plans->sealLocked($run, $plans);

        return $plans;
    }
}
