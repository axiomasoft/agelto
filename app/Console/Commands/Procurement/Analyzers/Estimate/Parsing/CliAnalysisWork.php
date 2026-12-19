<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate\Parsing;

use App\Actions\Procurement\Process\CancelWork;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Process\Execution\CompletionResult;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Primitives\DeliveryGeneration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Analyzers\Estimate\EvaluationRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final readonly class CliAnalysisWork
{
    public function __construct(
        private EvaluationRepository $evaluation,
    ) {}

    public function storeScreening(WorkStoreRepository $works, AnalysisRunSnapshot $run): WorkId
    {
        $screeningWorkId = new WorkId(new ProcessUuid((string) Str::uuid()));
        $screeningInput = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
        app(ProcessTransaction::class)->run(static fn () => $works->storeWork(new StoreWorkData(
            id: $screeningWorkId,
            input: $screeningInput,
            inputRevision: $run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: new ProcessUuid((string) Str::uuid()),
            projectionMessageId: new ProcessUuid((string) Str::uuid()),
        )));

        return $screeningWorkId;
    }

    /**
     * @param  list<WorkId>  $trackedWorkIds
     * @return list<array{plan: AnalysisWindowPlan, work_ids: array<string, WorkId>}>
     */
    public function storeWindows(
        AnalysisPlanRepository $plansRepo,
        AnalysisRunSnapshot $run,
        DiscoveryCheckpoint $discoveryCheckpoint,
        WorkStoreRepository $works,
        array &$trackedWorkIds,
    ): array {
        /** @var list<array{plan: AnalysisWindowPlan, work_ids: array<string, WorkId>}> $planEntries */
        $planEntries = app(ProcessTransaction::class)->run(function () use ($plansRepo, $run, $discoveryCheckpoint, $works, &$trackedWorkIds): array {
            $plansRepo->sealDiscoveryLocked($run, $discoveryCheckpoint);
            $sealed = $plansRepo->plans($run);
            $entries = [];
            foreach ($sealed as $windowPlan) {
                $workIds = [];
                foreach ($windowPlan->windows as $window) {
                    $workId = new WorkId(new ProcessUuid((string) Str::uuid()));
                    $works->storeWork(new StoreWorkData(
                        id: $workId,
                        input: new ExtractionWindowInput($run->id, $window->windowKey, $run->recipe->hash),
                        inputRevision: $run->expectedDocumentHeadGeneration,
                        intentId: null,
                        cohortKey: 'manual',
                        platformId: null,
                        originRunId: null,
                        priority: 100,
                        eventId: new ProcessUuid((string) Str::uuid()),
                        projectionMessageId: new ProcessUuid((string) Str::uuid()),
                    ));
                    $workIds[$window->id->value] = $workId;
                    $trackedWorkIds[] = $workId;
                }
                $entries[] = ['plan' => $windowPlan, 'work_ids' => $workIds];
            }

            return $entries;
        });

        return $planEntries;
    }

    /**
     * @param  numeric-string  $expectedUpperBound
     */
    public function admitAndClaimCliWork(
        Command $console,
        WorkId $workId,
        StageCode $stage,
        AnalysisRunSnapshot $run,
        string $stepPurpose,
        string $expectedUpperBound,
    ): ?ExecutionLease {
        $authPayload = app(PipelineRunStateRepository::class)
            ->getRunState($run->id->value, 'cli_live_authorization');
        if (! is_string($authPayload) || $authPayload === '') {
            $console->error('Отсутствует запись авторизации --stage/--cap для CLI-разбора.');

            return null;
        }
        $auth = CanonicalJson::decodeAssocObject($authPayload);
        $authorizedStage = is_string($auth['stage'] ?? null) ? $auth['stage'] : '';
        $capUsd = is_string($auth['cap_usd'] ?? null) && is_numeric($auth['cap_usd'])
            ? number_format((float) $auth['cap_usd'], 8, '.', '')
            : null;
        if ($capUsd === null || ! in_array($authorizedStage, ['screening', 'discovery', 'all'], true)) {
            $console->error('Повреждена запись авторизации --stage/--cap для CLI-разбора.');

            return null;
        }
        $allowedSteps = match ($authorizedStage) {
            'screening' => ['screening'],
            'discovery' => ['screening', 'discovery'],
            'all' => ['screening', 'discovery', 'extraction'],
        };
        if (! in_array($stepPurpose, $allowedSteps, true)) {
            $console->error("Этап {$stepPurpose} запрещён авторизованным --stage={$authorizedStage}.");

            return null;
        }

        $committedRow = $this->evaluation->committedBudget($run->id->value);
        $rawCommitted = $committedRow?->nullableString('committed') ?? '0';
        /** @var numeric-string $committedUsd */
        $committedUsd = is_numeric($rawCommitted) ? number_format((float) $rawCommitted, 8, '.', '') : '0.00000000';
        if (bccomp(bcadd($committedUsd, $expectedUpperBound, 8), $capUsd, 8) > 0) {
            $console->error("Превышен --cap={$capUsd} USD на допуске этапа {$stepPurpose}.");

            return null;
        }

        $feeder = app(WorkFeeder::class);
        $policy = app(ProcessPolicy::class);
        $works = app(WorkStoreRepository::class);
        $feeder->admitTargeted($policy->parentLane($stage), [$workId]);
        $row = $this->evaluation->dispatch($workId->value->value);
        $claim = $works->claim($workId, new DeliveryGeneration($row->int('dispatch_generation')));

        return $claim->lease ?? throw new \RuntimeException('Unable to claim CLI work item: '.$claim->status->value);
    }

    public function assertFinalizerApplied(Command $console, CompletionResult $result, WorkState $expectedState, string $step): bool
    {
        if ($result->status === CompletionStatus::Applied && $result->state === $expectedState) {
            return true;
        }

        $actualState = $result->state !== null ? $result->state->value : 'null';
        $console->error("Финализация CLI-этапа {$step} не применена (status={$result->status->value}, state={$actualState}).");

        return false;
    }

    /**
     * @param  list<WorkId>  $workIds
     */
    public function cleanupOutstandingCliWork(WorkFinalizer $finalizer, ?ExecutionLease $openLease, array $workIds): void
    {
        if ($openLease !== null) {
            try {
                $finalizer->finish($openLease, new StageBlocked(BlockedReason::PolicyReview));
            } catch (\Throwable) {
                // Continue cancelling any remaining non-terminal works below.
            }
        }

        $cancel = app(CancelWork::class);
        foreach ($workIds as $workId) {
            try {
                $row = $this->evaluation->work($workId->value->value);
                if ($row === null) {
                    continue;
                }
                if (in_array($row->string('state'), ['succeeded', 'failed_item', 'cancelled', 'superseded'], true)) {
                    continue;
                }
                $cancel->execute($workId, 'cli_live_exit_cleanup');
            } catch (\Throwable) {
                // Best-effort cleanup on CLI exit.
            }
        }
    }
}
