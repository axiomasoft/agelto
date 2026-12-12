<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use Illuminate\Support\Facades\DB;

/**
 * Журнал transitions: каждое событие атомарно получает projection outbox. Entity
 * sequence authority — transition_seq самой work/run row; event/message ID стабильны при retry.
 */
final readonly class TransitionRepository
{
    public function __construct(private OutboxRepository $outbox) {}

    public function countWorkDeferrals(WorkId $workId, DeferralReason $reason): int
    {
        return DB::table('prc_process_transitions')->where('work_id', $workId->value->value)
            ->where('new_state', 'deferred')->where('reason_code', $reason->value)->count();
    }

    public function recordWork(TransitionData $transition, bool $enqueueProjection = true): void
    {
        $this->record(entityKind: 'work', transition: $transition, enqueueProjection: $enqueueProjection);
    }

    public function recordRun(TransitionData $transition): void
    {
        $this->record(entityKind: 'run', transition: $transition);
    }

    public function recordControl(TransitionData $transition): void
    {
        $this->record(entityKind: 'control', transition: $transition);
    }

    public function recordIncident(TransitionData $transition): void
    {
        $this->record(entityKind: 'incident', transition: $transition);
    }

    private function record(string $entityKind, TransitionData $transition, bool $enqueueProjection = true): void
    {
        CallerTransaction::require('Transition insert');
        $entityColumn = $entityKind.'_id';
        $details = $transition->details;
        if ($entityKind === 'work' && $details === [] && in_array($transition->newState, ['deferred', 'blocked', 'failed_item'], true)) {
            $details = ['reason' => $transition->reasonCode ?? 'unknown'];
        }
        $hasDetails = $details !== [];
        DB::insert(
            "INSERT INTO prc_process_transitions
               (event_id, entity_kind, {$entityColumn}, entity_seq, previous_state, new_state, reason_code, actor_kind, actor_id, generation,
                details, details_schema_version, schema_version)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, 1)",
            [
                $transition->eventId->value, $entityKind, $transition->entityId->value, $transition->entitySeq,
                $transition->previousState, $transition->newState, $transition->reasonCode, $transition->actor->value,
                $transition->actorId, $entityKind === 'work' ? $transition->generation : null,
                $hasDetails ? json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                $hasDetails ? 1 : null,
            ],
        );
        if ($enqueueProjection) {
            $this->outbox->enqueueProjection($transition->projectionMessageId, $transition->eventId);
        }
    }
}
