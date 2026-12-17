<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Process;

use App\Dto\Procurement\Process\Governance\OperatorCommandResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\OperatorCommandStatus;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Снятие устаревшего handler_hold в `prc_process_handler_holds` с optimistic lock (`version`)
 * и обязательным аудитом (actor_id + reason). Исключает ручные SQL UPDATE.
 */
final readonly class ReleaseHandlerHold
{
    public function __construct(
        private ProcessTransaction $transaction,
        private IncidentRepository $incidents,
        private OutboxRepository $outbox,
        private ProcessPolicy $policy,
    ) {}

    public function execute(string $target, int $expectedVersion, string $reason, int $actorId): OperatorCommandResult
    {
        $incidentEventId = ProcessUuid::random();
        $incidentProjectionId = ProcessUuid::random();
        $feedMessageId = ProcessUuid::random();

        return $this->transaction->run(function () use ($target, $expectedVersion, $reason, $actorId, $incidentEventId, $incidentProjectionId, $feedMessageId): OperatorCommandResult {
            $row = $this->lockRow($target);
            if ($row === null) {
                return new OperatorCommandResult(OperatorCommandStatus::NotFound);
            }

            $holdId = $row->string('id');
            $stageValue = $row->string('stage');
            $handlerVersion = $row->string('handler_version');
            $state = $row->string('state');
            $currentVersion = $row->int('version');
            $incidentId = $row->nullableString('incident_id');

            if ($currentVersion !== $expectedVersion) {
                return new OperatorCommandResult(OperatorCommandStatus::VersionConflict, $currentVersion);
            }

            if ($state === 'healthy') {
                return new OperatorCommandResult(OperatorCommandStatus::Unchanged, $currentVersion);
            }

            $newVersion = $currentVersion + 1;
            DB::update(
                "UPDATE prc_process_handler_holds
                 SET state = 'healthy', version = ?, fault_signature = NULL, incident_id = NULL, held_at = NULL
                 WHERE id = ? AND version = ?",
                [$newVersion, $holdId, $currentVersion],
            );

            $this->incidents->resolveByFingerprint(
                ContentHash::of('handler-hold:v1:'.$stageValue.':'.$handlerVersion),
                'handler_hold_released',
                $incidentEventId,
                $incidentProjectionId,
            );

            $stage = StageCode::tryFrom($stageValue);
            if ($stage !== null) {
                $this->outbox->enqueueFeederWake($feedMessageId, $this->policy->parentLane($stage));
            }

            Log::info('process.handler_hold.released', [
                'hold_id' => $holdId,
                'stage' => $stageValue,
                'handler_version' => $handlerVersion,
                'previous_incident_id' => $incidentId,
                'before_version' => $currentVersion,
                'after_version' => $newVersion,
                'actor_id' => $actorId,
                'reason' => $reason,
            ]);

            return new OperatorCommandResult(OperatorCommandStatus::Applied, $newVersion);
        });
    }

    private function lockRow(string $target): ?LedgerRow
    {
        $trimmed = trim($target);
        if (Str::isUuid($trimmed)) {
            return LedgerRow::one(
                'SELECT id, stage, handler_version, state, version, incident_id FROM prc_process_handler_holds WHERE id = ? FOR UPDATE',
                [Str::lower($trimmed)],
            );
        }

        $parts = explode(':', $trimmed, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new \InvalidArgumentException("Target для release-handler-hold должен быть UUID или 'stage:handler_version', получено: '{$target}'.");
        }

        return LedgerRow::one(
            'SELECT id, stage, handler_version, state, version, incident_id FROM prc_process_handler_holds WHERE stage = ? AND handler_version = ? FOR UPDATE',
            [$parts[0], $parts[1]],
        );
    }
}
