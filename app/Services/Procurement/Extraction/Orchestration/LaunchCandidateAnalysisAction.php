<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\RunWorkRelation;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;

final readonly class LaunchCandidateAnalysisAction
{
    public function __construct(private AnalysisProviderConnections $profiles, private AnalysisRepository $analyses,
        private AnalysisPlanRepository $plans, private AnalysisRunReadRepository $reader, private WorkStoreRepository $works,
        private RunStoreRepository $runs, private ProcessTransaction $transactions) {}

    public function launch(CandidateLaunchCommand $command): string
    {
        $commandId = new ProcessUuid($command->commandId);
        $id = ProcessUuid::derived('candidate-run:'.$commandId->value);
        $reason = 'candidate:'.CanonicalJson::hash([$command->documentVersionId, $command->basisRunId, $command->inputMode->value,
            $command->targetRef, $command->reasoningEffort, $command->actorId]);

        return $this->transactions->run(function () use ($command, $id, $reason): string {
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
            if ($version === null || $document === null || $document->nullableInt('current_version_id') !== $versionId
                || $command->inputMode !== AnalysisInputMode::WindowedStructured || $command->reasoningEffort !== null) {
                throw new \InvalidArgumentException('Требуются текущая версия и оконный профиль анализа.');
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
            $original = $basis->recipe;
            $recipe = new AnalysisRecipe($original->preparationHash, $original->analyzerVersion, $original->tasks,
                $this->profiles->named($command->targetRef)->context, $original->coverage, $original->currency, $original->locale,
                $original->screening, $original->arithmetic);
            $run = new AnalysisRunSnapshot(id: $id, documentVersionId: $versionId, representationId: $basis->representationId,
                representationHash: $basis->representationHash, recipe: $recipe, generation: 1, expectedDocumentHeadGeneration: $document->int('head_generation'),
                expectedAnalysisGeneration: $version->int('analysis_generation'), requestedReason: $reason, source: $basis->source,
                runRole: AnalysisRunRole::Candidate, inputMode: $command->inputMode, basisRunId: $basis->id);
            $this->analyses->startCandidateLocked($document->int('id'), $run);
            $plans = $this->copyPlans($basis, $run);
            $this->runs->storeRun($id, RunKind::Manual, 'candidate:'.$command->commandId, null,
                new VersionedPayload(CanonicalJson::encode(['pipeline' => 'analysis', 'profile' => $command->targetRef]), 1),
                $command->actorId, ProcessUuid::derived('candidate-created:'.$id->value), ProcessUuid::derived('candidate-projection:'.$id->value));
            $platformId = $document->nullableInt('platform_id');
            $cohort = $document->nullableInt('procurement_id') === null ? 'manual' : 'platform:'.$platformId;
            foreach ($plans as $plan) {
                foreach ($plan->windows as $window) {
                    $work = new WorkId(ProcessUuid::derived('candidate-work:'.$window->id->value));
                    $this->works->storeWork(new StoreWorkData($work, new ExtractionWindowInput($id, $window->windowKey, $recipe->hash),
                        $run->expectedDocumentHeadGeneration, null, $cohort, $platformId, $id, 100,
                        ProcessUuid::derived('candidate-work-event:'.$window->id->value), ProcessUuid::derived('candidate-work-project:'.$window->id->value)));
                    $this->works->linkRun($id, $work, RunWorkRelation::Created, AccountingRole::Required);
                }
            }
            $this->runs->completeCreatedRunLocked($id, ProcessUuid::derived('candidate-close:'.$id->value),
                ProcessUuid::derived('candidate-close-projection:'.$id->value), ActorKind::Operator, $command->actorId);

            return $id->value;
        });
    }

    /** @return list<AnalysisWindowPlan> */
    private function copyPlans(AnalysisRunSnapshot $basis, AnalysisRunSnapshot $run): array
    {
        $plans = [];
        foreach ($this->plans->plans($basis) as $original) {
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
