<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Execution;

use App\Dto\Procurement\Process\Authority\FairnessCursor;
use App\Dto\Procurement\Process\Authority\LaneLoad;
use App\Dto\Procurement\Process\Authority\ScopeDefinition;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\LaneKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\HandlerEligibility;
use App\Enums\Procurement\Process\Outcomes\AdmissionStatus;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Repositories\Procurement\BrowseHub\BrowseHubWorkRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Process\Authority\ControlRepository;
use App\Repositories\Procurement\Process\Authority\HandlerAuthorityRepository;
use App\Repositories\Procurement\Process\Authority\LaneRepository;
use App\Repositories\Procurement\Process\Work\AdmissionRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Closure;
use Illuminate\Container\Attributes\Singleton;

/**
 * Feeder tick одной parent lane: единый protocol для всех parents — durable RR
 * между continuously eligible cohorts, затем RR sibling stages внутри выбранного cohort, затем
 * bounded выборка work (age900 первыми). При >=2 eligible cohorts новый admission cohort требует
 * active(parent, cohort) < ceil(W/2); уже выданные slots не отзываются. Refill только при
 * outstanding <= low_watermark, не больше refill_max grants за tick. Выбор — unlocked pre-read;
 * cursor, W/C и cap повторно сверяет admit tx под lane locks. Новые cohort scopes создаются
 * отдельной ensureScopes tx до admission (dynamic cohort arrival), admission scopes не создаёт.
 */
#[Singleton]
final class WorkFeeder
{
    /** Bounded число попыток выбора на один grant: cursor races не превращаются в busy loop. */
    private const int PASSES_PER_GRANT = 4;

    /** Bounded число страниц кандидатов при пропуске заблокированных/исчерпанных задач. */
    private const int MAX_CANDIDATE_PAGES = 20;

    /**
     * Continuation keyset cursor по `stage:cohort`, чтобы persistently skipped голова
     * очереди не вызывала голодание кандидатов дальше страницы 20.
     *
     * @var array<string, array{aged_before: string, bucket: int, priority: int, created_at: string, id: string}|null>
     */
    private array $candidateCursors = [];

    public function __construct(
        private readonly ProcessPolicy $policy,
        private readonly StageRegistry $registry,
        private readonly AdmissionRepository $admissions,
        private readonly ControlRepository $controls,
        private readonly HandlerAuthorityRepository $handlers,
        private readonly LaneRepository $lanes,
        private readonly ProcessTransaction $transaction,
        private readonly DocumentBackpressure $pressure,
    ) {}

    /**
     * Один tick parent lane; возвращает число committed admissions.
     *
     * @param  (Closure(bool=): void)|null  $heartbeat
     */
    public function tick(string $parentLane, ?Closure $heartbeat = null): int
    {
        $stages = $this->supportedStages($parentLane);
        if ($stages === []) {
            return 0;
        }
        $laneKeys = $this->requiredLanes($stages);
        $parent = $this->lanes->loads($laneKeys)[$parentLane] ?? null;
        if ($parent === null || $parent->outstanding > $parent->lowWatermark) {
            return 0;
        }

        if ($parentLane === LaneKey::Acquisition->value) {
            $stop = $this->pressure->collectionStop();
            if ($stop !== null) {
                // Release already stored imports at the logical cap. Under physical pressure
                // even this fan-out (listing -> detail -> documents) must wait.
                return $stop === 'storage_limit'
                    ? $this->grantTargets($parentLane, BrowseHubWorkRepository::uploadedAcquisitions($parent->refillMax), $stages, $heartbeat)
                    : 0;
            }
            $limit = $parent->refillMax;
        } else {
            $limit = $this->pressure->grantLimit($parentLane, $parent->refillMax, $parent->outstanding);
        }
        if ($limit === 0) {
            // Uploaded bytes already consume space. Finalize them through normal fenced admission.
            return $parentLane === LaneKey::Download->value
                ? $this->grantTargets($parentLane, BrowseHubWorkRepository::uploadedDownloads($parent->refillMax), $stages, $heartbeat)
                : 0;
        }

        $granted = 0;
        $ceiling = in_array($parentLane, [LaneKey::Download->value, LaneKey::Prepare->value], true) ? $parent->outstanding + $limit : null;
        $passes = $limit * self::PASSES_PER_GRANT;
        while ($granted < $limit && $passes-- > 0) {
            DaemonStopRequested::checkpoint($heartbeat);
            $loads = $this->lanes->loads($laneKeys);
            $current = $loads[$parentLane] ?? throw new \LogicException('Missing lane load: '.$parentLane);
            if ($current->outstanding >= $current->maxOutstanding) {
                break;
            }
            $eligible = $this->eligibleCohorts($stages, $loads, $heartbeat);
            if ($eligible === []) {
                break;
            }
            $outcome = $this->admitNext($current, $eligible, $heartbeat, $ceiling);
            if ($outcome === AdmissionStatus::Admitted) {
                $granted++;
            } elseif (! in_array($outcome, [AdmissionStatus::CursorMoved, AdmissionStatus::SnapshotChanged], true)) {
                break;
            }
        }

        return $granted;
    }

    /**
     * Targeted fenced admission for work-scoped feeder wakes so competing candidates cannot
     * starve a woken work item while still enforcing every lane, cohort, and authority fence.
     *
     * @param  list<WorkId>  $workIds
     * @param  (Closure(bool=): void)|null  $heartbeat
     */
    public function admitTargeted(string $parentLane, array $workIds, ?Closure $heartbeat = null): int
    {
        if ($workIds === []) {
            return 0;
        }

        $parent = $this->lanes->loads([$parentLane])[$parentLane] ?? null;
        if ($parent === null) {
            return 0;
        }
        $limit = $this->pressure->grantLimit($parentLane, count($workIds), $parent->outstanding);

        $ceiling = in_array($parentLane, [LaneKey::Download->value, LaneKey::Prepare->value], true) ? $parent->outstanding + $limit : null;

        return $this->grantTargets($parentLane, $workIds, $this->supportedStages($parentLane), $heartbeat, $limit, $ceiling);
    }

    /**
     * @param  list<WorkId>  $workIds
     * @param  list<StageCode>  $stages
     * @param  (Closure(bool=): void)|null  $heartbeat
     */
    private function grantTargets(string $parentLane, array $workIds, array $stages, ?Closure $heartbeat, int $limit = PHP_INT_MAX, ?int $ceiling = null): int
    {
        if ($stages === [] || $workIds === []) {
            return 0;
        }
        $laneKeys = $this->requiredLanes($stages);
        $granted = 0;

        foreach ($workIds as $workId) {
            if ($granted >= $limit) {
                break;
            }
            $passes = self::PASSES_PER_GRANT;
            while ($passes-- > 0) {
                DaemonStopRequested::checkpoint($heartbeat);
                $loads = $this->lanes->loads($laneKeys);
                $current = $loads[$parentLane] ?? null;
                if ($current === null || $current->outstanding >= $current->maxOutstanding) {
                    return $granted;
                }
                $eligible = $this->eligibleCohorts($stages, $loads, $heartbeat);
                if ($eligible === []) {
                    return $granted;
                }
                DaemonStopRequested::checkpoint($heartbeat);
                $result = $this->admissions->admit($workId, $current->cursor, count($eligible), $ceiling);
                if ($result->status === AdmissionStatus::Admitted) {
                    $granted++;
                    break;
                }
                if (! in_array($result->status, [AdmissionStatus::CursorMoved, AdmissionStatus::SnapshotChanged], true)) {
                    break;
                }
            }
        }

        return $granted;
    }

    /** @return list<StageCode> */
    private function supportedStages(string $parentLane): array
    {
        return array_values(array_filter(
            $this->policy->stagesOfParentLane($parentLane),
            fn (StageCode $code): bool => SchemaSupportedStages::supports($code) && $this->registry->handlerVersion($code) !== null,
        ));
    }

    /**
     * @param  list<StageCode>  $stages
     * @return list<string>
     */
    private function requiredLanes(array $stages): array
    {
        return array_values(array_unique(array_merge(...array_map(
            fn (StageCode $code): array => $this->policy->requiredLanes($code),
            $stages,
        ))));
    }

    /**
     * Следующий grant по cohort RR → stage RR → candidates. CursorMoved означает конкурентный
     * committed admission: выбор повторяется по новому cursor.
     *
     * @param  array<string, list<StageCode>>  $eligible
     * @param  (Closure(bool=): void)|null  $heartbeat
     */
    private function admitNext(LaneLoad $parent, array $eligible, ?Closure $heartbeat, ?int $ceiling): ?AdmissionStatus
    {
        $cursor = $parent->cursor;
        $cohorts = array_keys($eligible);
        $count = count($cohorts);
        $cap = (int) ceil($parent->maxOutstanding / 2);
        $active = $count >= 2 ? $this->admissions->activeByCohort($parent->id->value) : [];
        $orderedCohorts = FairnessCursor::after($cohorts, $cursor->lastCohort);
        $priorityStageValues = $this->policy->priorityStageValuesOfParentLane($parent->key);
        // After a priority grant, give an aged sibling one turn even at W=1.
        $last = $cursor->lastCohort === null ? null : $cursor->lastStage($cursor->lastCohort);
        if ($last !== null && in_array($last->value, $priorityStageValues, true)) {
            foreach ($this->policy->stagesOfParentLane($parent->key) as $sibling) {
                if (! in_array($sibling->value, $priorityStageValues, true)
                    && $this->admissions->hasAgedCandidate($sibling, $eligible)) {
                    $priorityStageValues = [$sibling->value];

                    break;
                }
            }
        }
        if ($priorityStageValues !== []) {
            $prioritized = [];
            $deferred = [];
            foreach ($orderedCohorts as $cohort) {
                $cohortValues = array_map(static fn (StageCode $code): string => $code->value, $eligible[$cohort] ?? []);
                if (array_intersect($priorityStageValues, $cohortValues) !== []) {
                    $prioritized[] = $cohort;
                } else {
                    $deferred[] = $cohort;
                }
            }
            $orderedCohorts = [...$prioritized, ...$deferred];
        }
        foreach ($orderedCohorts as $cohort) {
            if ($count >= 2 && ($active[$cohort] ?? 0) >= $cap) {
                continue;
            }
            $values = array_map(static fn (StageCode $code): string => $code->value, $eligible[$cohort] ?? throw new \LogicException('Missing eligible stages: '.$cohort));
            $orderedStages = FairnessCursor::after($values, $cursor->lastStage($cohort)?->value);
            if ($priorityStageValues !== []) {
                $orderedStages = [
                    ...array_values(array_filter(
                        $priorityStageValues,
                        static fn (string $value): bool => in_array($value, $orderedStages, true),
                    )),
                    ...array_values(array_filter(
                        $orderedStages,
                        static fn (string $value): bool => ! in_array($value, $priorityStageValues, true),
                    )),
                ];
            }
            foreach ($orderedStages as $value) {
                $status = $this->admitStage(StageCode::from($value), $cohort, $cursor, $count, $heartbeat, $ceiling);
                if (in_array($status, [AdmissionStatus::Admitted, AdmissionStatus::CursorMoved, AdmissionStatus::SnapshotChanged], true)) {
                    return $status;
                }
                if ($status === AdmissionStatus::CohortCapped) {
                    break;
                }
            }
        }

        return null;
    }

    /** @param (Closure(bool=): void)|null $heartbeat */
    private function admitStage(StageCode $code, string $cohort, FairnessCursor $cursor, int $count, ?Closure $heartbeat, ?int $ceiling): ?AdmissionStatus
    {
        $key = $code->value.':'.$cohort;
        $pageCursor = $this->candidateCursors[$key] ?? null;
        $wrapped = $pageCursor === null;
        for ($page = 0; $page < self::MAX_CANDIDATE_PAGES; $page++) {
            DaemonStopRequested::checkpoint($heartbeat);
            $batchStartCursor = $pageCursor;
            $batch = $this->admissions->candidates($code, $cohort, $pageCursor);
            if ($batch === []) {
                if (! $wrapped) {
                    $pageCursor = null;
                    $wrapped = true;

                    continue;
                }
                $this->candidateCursors[$key] = null;

                return null;
            }
            foreach ($batch as $workId) {
                DaemonStopRequested::checkpoint($heartbeat);
                $result = $this->admissions->admit($workId, $cursor, $count, $ceiling);
                if (in_array($result->status, [
                    AdmissionStatus::Admitted,
                    AdmissionStatus::CursorMoved,
                    AdmissionStatus::SnapshotChanged,
                    AdmissionStatus::CohortCapped,
                    AdmissionStatus::CapacityFull,
                    AdmissionStatus::Paused,
                    AdmissionStatus::HandlerUnavailable,
                ], true)) {
                    $this->candidateCursors[$key] = $result->status === AdmissionStatus::Admitted
                        ? null
                        : $batchStartCursor;

                    return $result->status;
                }
            }
            if ($pageCursor === null) {
                if (! $wrapped) {
                    $wrapped = true;

                    continue;
                }
                $this->candidateCursors[$key] = null;

                return null;
            }
        }
        $this->candidateCursors[$key] = $pageCursor;

        return null;
    }

    /**
     * Cohorts с eligible work хотя бы одной stage, у которой все scopes enabled, executing handler
     * healthy и child lanes ниже W. Отсутствующие scopes создаёт ensureScopes отдельной tx.
     *
     * @param  list<StageCode>  $stages
     * @param  array<string, LaneLoad>  $loads
     * @param  (Closure(bool=): void)|null  $heartbeat
     * @return array<string, list<StageCode>> cohort → stages, оба в byte-sorted порядке
     */
    private function eligibleCohorts(array $stages, array $loads, ?Closure $heartbeat): array
    {
        $pairs = $this->admissions->eligiblePairs($stages);
        if ($pairs === []) {
            return [];
        }
        $definitions = [];
        foreach ($pairs as $pair) {
            foreach ($this->policy->workScopes($pair['stage'], $pair['cohort']) as $definition) {
                $definitions[$definition->key] = $definition;
            }
        }
        DaemonStopRequested::checkpoint($heartbeat);
        $modes = $this->controls->modes(array_keys($definitions));
        if (count($modes) !== count($definitions)) {
            $this->transaction->run(fn () => $this->controls->ensureScopes(array_values($definitions)));
            $modes = $this->controls->modes(array_keys($definitions));
        }

        $stageVersions = [];
        foreach ($pairs as $pair) {
            $stageValue = $pair['stage']->value;
            if (! isset($stageVersions[$stageValue])) {
                $version = $this->registry->handlerVersion($pair['stage']);
                if ($version !== null) {
                    $stageVersions[$stageValue] = $version;
                }
            }
        }
        $eligibilities = $this->handlers->eligibilities($stageVersions);

        $eligible = [];
        foreach ($pairs as $pair) {
            $code = $pair['stage'];
            $scopes = array_map(static fn (ScopeDefinition $scope): string => $scope->key, $this->policy->workScopes($code, $pair['cohort']));
            $enabled = array_filter($scopes, static fn (string $key): bool => ($modes[$key] ?? ControlMode::Paused) === ControlMode::Enabled);
            $healthy = ($eligibilities[$code->value] ?? null) === HandlerEligibility::Healthy;
            $room = array_filter(
                $this->policy->requiredLanes($code),
                static fn (string $key): bool => isset($loads[$key]) && $loads[$key]->outstanding < $loads[$key]->maxOutstanding,
            );
            if (count($enabled) === count($scopes) && $healthy && count($room) === count($this->policy->requiredLanes($code))) {
                $eligible[$pair['cohort']][] = $code;
            }
        }
        ksort($eligible, SORT_STRING);

        return $eligible;
    }
}
