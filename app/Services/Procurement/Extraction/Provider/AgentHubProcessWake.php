<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Ai\Execution\AnalysisWorkRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Support\Database\TransactionGuard;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Async\AsyncOperationWake;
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
        private AnalysisWorkRepository $work = new AnalysisWorkRepository,
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    public function wakeForPhysicalCall(string $physicalCallId): bool
    {
        CallerTransaction::require('AgentHub webhook process wake');
        TransactionGuard::requireActive('AgentHub webhook process wake', DB::connection($this->options->connection));

        $work = $this->work->lockForRecovery($physicalCallId);

        if ($work === null) {
            return false;
        }

        $workId = $work->string('id');
        $state = $work->string('state');
        $reasonCode = $work->nullableString('reason_code');
        $stage = StageCode::from($work->string('stage'));

        if ($state === WorkState::Deferred->value && $reasonCode === DeferralReason::WaitingRemoteJob->value) {
            $updated = $this->work->wakeRemoteWait($workId);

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

        if ($state === WorkState::Blocked->value && $work->nullableString('reason_code') === BlockedReason::ProviderResultUnknown->value) {
            return $this->work->wakeAsyncProviderRecovery($workId, $physicalCallId);
        }

        return false;
    }
}
