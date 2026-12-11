<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use ControLlm\Contracts\AgentHub\AsyncOperationWake;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use Illuminate\Support\Facades\DB;

/**
 * Wakes deferred or blocked-unknown Process Core work associated with an AgentHub async call
 * inside the webhook handler's active transaction so FeederDaemon/RecoveryReconciler act immediately.
 */
final readonly class AgentHubProcessWake implements AsyncOperationWake
{
    public function __construct(
        private TransitionRepository $transitions,
        private OutboxRepository $outbox,
        private ProcessPolicy $policy,
    ) {}

    public function wakeForPhysicalCall(string $physicalCallId): bool
    {
        CallerTransaction::require('AgentHub webhook process wake');

        $work = LedgerRow::one(
            'SELECT w.id, w.stage, w.state, w.reason_code, w.generation
             FROM prc_analysis_llm_requests r
             JOIN prc_process_work w ON w.id = r.work_id
             WHERE r.physical_call_id = ? AND r.recovery_active = true
             FOR UPDATE OF w',
            [$physicalCallId],
        );

        if ($work === null) {
            return false;
        }

        $workId = $work->string('id');
        $state = $work->string('state');
        $reasonCode = $work->nullableString('reason_code');
        $stage = StageCode::from($work->string('stage'));

        if ($state === WorkState::Deferred->value && $reasonCode === DeferralReason::WaitingRemoteJob->value) {
            $updated = LedgerRow::one(
                "UPDATE prc_process_work
                 SET state = 'ready', reason_code = NULL, due_at = NULL,
                     transition_seq = transition_seq + 1, updated_at = clock_timestamp()
                 WHERE id = ? AND state = 'deferred' AND reason_code = 'waiting_remote_job'
                 RETURNING transition_seq",
                [$workId],
            );

            if ($updated === null) {
                return false;
            }

            $this->transitions->recordWork(new TransitionData(
                eventId: ProcessUuid::random(),
                projectionMessageId: ProcessUuid::random(),
                entityId: new ProcessUuid($workId),
                entitySeq: $updated->int('transition_seq'),
                previousState: WorkState::Deferred->value,
                newState: WorkState::Ready->value,
                reasonCode: 'agenthub_webhook',
                actor: ActorKind::System,
                generation: $work->int('generation'),
            ));

            $this->outbox->enqueueWorkFeederWake(
                ProcessUuid::random(),
                $this->policy->parentLane($stage),
                new WorkId(new ProcessUuid($workId)),
            );

            return true;
        }

        if ($state === WorkState::Blocked->value && $work->nullableString('reason_code') === 'provider_result_unknown') {
            return DB::update(
                "UPDATE prc_process_work
                 SET provider_recovery_due_at = clock_timestamp(), updated_at = clock_timestamp()
                 WHERE id = ? AND state = 'blocked' AND reason_code = 'provider_result_unknown'",
                [$workId],
            ) === 1;
        }

        return false;
    }
}
