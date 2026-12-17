<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Execution;

use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Execution\CompletionResult;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\HandlerFaultEvidence;
use App\Dto\Procurement\Process\Execution\InputSuperseded;
use App\Dto\Procurement\Process\Outcomes\FinishLockedResult;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageFailedItem;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Projection\ProcessEventEnvelope;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\AuthorityGap;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Enums\Procurement\Process\Projection\EventCode;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Exceptions\Procurement\Process\PublicationDeferred;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Repositories\Procurement\Process\Work\WorkFinalizationRepository;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Diagnostics\AnalysisDiagnosticsSandbox;
use App\Services\Procurement\Process\Infrastructure\PostCommitSinks;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Support\Telemetry\TraceId;
use Illuminate\Support\Facades\Context;

/**
 * Единственная точка guarded завершения attempt. finish
 * исчерпывающе dispatch-ит пять closed StageOutcome: success в complete, остальные четыре в
 * settle; неизвестный вариант — LogicException, не success. finishHandlerFault — entrypoint того же
 * full-prefix finalizer для unexpected programming Throwable: без новой StageOutcome variant,
 * nested tx или logger mutation. До tx — unlocked AuthoritySnapshot и стабильные event/message
 * IDs; ProcessTransaction повторяет только SQL. Изменившийся snapshot — rollback и reload.
 */
final readonly class WorkFinalizer
{
    /** Snapshot менялся на каждой попытке: work остаётся durable running до recovery. */
    private const int MAX_RELOADS = 3;

    public function __construct(
        private AuthorityRepository $authority,
        private WorkFinalizationRepository $finalization,
        private IncidentRepository $incidents,
        private ProcessTransaction $transaction,
        private PostCommitSinks $sinks,
        private ProcessClock $clock,
        private AnalysisDiagnosticsSandbox $diagnosticsSandbox = new AnalysisDiagnosticsSandbox,
    ) {}

    public function finish(ExecutionLease $lease, StageOutcome $outcome): CompletionResult
    {
        return match (true) {
            $outcome instanceof StageSucceeded => $this->complete($lease, $outcome->result),
            $outcome instanceof StagePartial, $outcome instanceof StageDeferred,
            $outcome instanceof StageBlocked, $outcome instanceof StageFailedItem => $this->settle($lease, $outcome),
            default => throw new \LogicException('Unknown StageOutcome variant.'),
        };
    }

    public function complete(ExecutionLease $lease, ValidatedStageResult $result): CompletionResult
    {
        try {
            return $this->apply($lease, new StageSucceeded($result));
        } catch (PublicationBlocked $blocked) {
            return $this->settle($lease, new StageBlocked($blocked->reason));
        } catch (PublicationDeferred $deferred) {
            return $this->settle($lease, new StageDeferred($deferred->reason, $deferred->retryAt));
        } catch (ArtifactUnavailable) {
            return $this->settle($lease, new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds'))));
        }
    }

    public function settle(ExecutionLease $lease, StagePartial|StageDeferred|StageBlocked|StageFailedItem $outcome): CompletionResult
    {
        try {
            return $this->apply($lease, $outcome);
        } catch (PublicationBlocked $blocked) {
            // Reject the proposed chunk in a rollback, then record its explicit outcome through
            // the same fence. Neither the accepted chunk nor the recovery directive is overwritten.
            return $this->apply($lease, new StageBlocked($blocked->reason));
        } catch (PublicationDeferred $deferred) {
            return $this->apply($lease, new StageDeferred($deferred->reason, $deferred->retryAt));
        } catch (ArtifactUnavailable) {
            return $this->apply($lease, new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt($this->clock->dbNow()->value->modify('+30 seconds'))));
        }
    }

    /**
     * Locked per-work/version budget: prior finished faults этой
     * work и executing handler version + текущий; ниже limit — deferred(handler_fault, +60 s), на
     * limit — blocked(handler_fault_limit) с exhaustion incident. Item budget не тратится; rollback
     * не расходует budget. Global distinct-input detector работает отдельно после commit.
     */
    public function finishHandlerFault(ExecutionLease $lease, HandlerFaultEvidence $evidence): CompletionResult
    {
        return $this->apply($lease, $evidence);
    }

    /**
     * Не-сбойное завершение при устаревании входной версии документа во время исполнения:
     * переводит работу в superseded под тем же ownership fence без fault_signature и incident.
     */
    public function finishInputSuperseded(ExecutionLease $lease): CompletionResult
    {
        return $this->apply($lease, new InputSuperseded);
    }

    private function apply(ExecutionLease $lease, StageOutcome|HandlerFaultEvidence|InputSuperseded $outcome): CompletionResult
    {
        $ids = [];
        foreach (['event', 'projection', 'feed', 'incident', 'incident_event', 'incident_projection', 'membership', 'membership_event', 'membership_projection'] as $name) {
            $ids[$name] = ProcessUuid::random();
        }
        /** @var array<int, array{work: ProcessUuid, event: ProcessUuid, projection: ProcessUuid}> $pool */
        $pool = [];
        // Successor IDs выдаются по индексу один раз: повтор той же tx переиспользует их.
        /** @var \Closure(int): array{work: ProcessUuid, event: ProcessUuid, projection: ProcessUuid} $successorIds */
        $successorIds = static function (int $index) use (&$pool): array {
            return $pool[$index] ??= ['work' => ProcessUuid::random(), 'event' => ProcessUuid::random(), 'projection' => ProcessUuid::random()];
        };
        $prepared = false;
        for ($reload = 0; $reload < self::MAX_RELOADS; $reload++) {
            $this->diagnosticsSandbox->discardPendingCleanups();
            $snapshot = $this->authority->readAuthoritySnapshot(workId: $lease->workId, executingVersion: $lease->handlerVersion);
            if ($snapshot instanceof AuthorityGap) {
                return CompletionResult::invariantViolation();
            }
            if (! $prepared && $outcome instanceof StageSucceeded
                && $snapshot->admissionGroup?->attemptId?->value === $lease->attemptId->value) {
                $this->finalization->preparePublication(stage: $lease->stage, outcome: $outcome);
                $prepared = true;
            }
            try {
                $outcomeResult = $this->transaction->run(
                    fn (): FinishLockedResult|PrefixFailure => $this->finalization->finishLocked($snapshot, $lease, $outcome, $ids, $successorIds),
                );
            } catch (\Throwable $failure) {
                $this->diagnosticsSandbox->discardPendingCleanups();
                throw $failure;
            }
            if ($outcomeResult instanceof FinishLockedResult) {
                $result = $outcomeResult->completion;
                if ($result->status === CompletionStatus::Applied) {
                    $this->diagnosticsSandbox->flushTestingPendingCleanups();
                } else {
                    $this->diagnosticsSandbox->discardPendingCleanups();
                }
                if ($outcomeResult->membershipCorrupt && $result->status === CompletionStatus::InvariantViolation) {
                    $this->transaction->run(fn () => $this->incidents->openMembershipIncident(
                        $snapshot->workId, 'work:'.$snapshot->workId->value->value, 'finalize',
                        $ids['membership'], $ids['membership_event'], $ids['membership_projection'],
                    ));
                }
                $this->publishCommitted($lease, $result, $ids['event'], $outcomeResult->accepted);

                return $result;
            }
            $this->diagnosticsSandbox->discardPendingCleanups();
        }

        throw new DependencyUnavailable(Dependency::ProcessAuthority);
    }

    /**
     * Optional sinks строго после внешнего commit. Envelope берётся из принятого
     * решения finishLocked (state/reason/due_at/item_increment), а не из исходного outcome:
     * первые StageFailedItem становятся deferred(item_retry) с расходом budget, а StageDeferred(ItemRetry) — нет.
     * Сбой envelope/sink остаётся в PostCommitSinks и не меняет CompletionResult.
     *
     * @param  array{state: WorkState, reason: string|null, due_at: string|null, item_increment: int}|null  $accepted
     */
    private function publishCommitted(ExecutionLease $lease, CompletionResult $result, ProcessUuid $eventId, ?array $accepted): void
    {
        if ($result->status !== CompletionStatus::Applied || $accepted === null) {
            return;
        }
        $state = $accepted['state'];
        $runId = Context::get('run_id');
        $trace = Context::get('trace_id');
        $platform = Context::get('platform_code');
        $this->sinks->afterCommit(function () use ($lease, $accepted, $state, $eventId, $runId, $trace, $platform): ProcessEventEnvelope {
            $due = $accepted['due_at'];

            return new ProcessEventEnvelope(
                eventId: $eventId,
                event: EventCode::forState($state) ?? throw new \LogicException('Applied finalize cannot leave work admitted or running.'),
                runId: is_string($runId) && preg_match('/^[0-9a-f-]{36}$/D', $runId) === 1 ? new ProcessUuid($runId) : null,
                workId: $lease->workId,
                attemptId: $lease->attemptId,
                stage: $lease->stage,
                platformCode: is_string($platform) ? $platform : null,
                reason: $accepted['reason'],
                retryAt: is_string($due) ? new \DateTimeImmutable($due) : null,
                itemFailureConsumed: $accepted['item_increment'] > 0,
                traceId: self::normalizeTraceId($trace),
                occurredAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            );
        });
    }

    private static function normalizeTraceId(mixed $trace): ?string
    {
        return TraceId::normalize($trace);
    }
}
