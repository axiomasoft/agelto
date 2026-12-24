<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Network;

use App\Dto\Procurement\Network\Control\OutboundOperationHandle;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Repositories\Procurement\Process\Support\LedgerRow;

final readonly class OwnerFenceRepository
{
    public function providerControl(ProviderKey $provider): ?LedgerRow
    {
        return LedgerRow::one('SELECT id,scope_key,desired_mode,control_version FROM prc_control_scopes WHERE scope_key=?', [ControlScopeKey::provider($provider->value)->value]);
    }

    public function activeAttempt(ExecutionLease $owner): ?LedgerRow
    {
        return LedgerRow::one('SELECT adapter_health_id, adapter_health_epoch FROM prc_process_attempts
            WHERE id = ? AND work_id = ? AND generation = ? AND finished_at IS NULL',
            [$owner->attemptId->value, $owner->workId->value->value, $owner->generation]);
    }

    public function parentId(OutboundOperationHandle $owner): ?string
    {
        return LedgerRow::one('SELECT parent_attempt_id FROM prc_outbound_operations WHERE id=?', [$owner->id->value])?->nullableString('parent_attempt_id');
    }

    /** @return list<LedgerRow> */
    public function lockControlScopes(OutboundOperationHandle $owner): array
    {
        return LedgerRow::all(
            'SELECT c.id, c.scope_key, c.desired_mode FROM prc_control_scopes c
             JOIN prc_outbound_operation_controls oc ON oc.control_scope_id = c.id
             WHERE oc.operation_id = ? ORDER BY c.scope_key COLLATE "C" FOR SHARE OF c', [$owner->id->value],
        );
    }

    public function lockOperation(OutboundOperationHandle $owner): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT kind, platform_id, provider_key, adapter_health_id, adapter_health_epoch, parent_attempt_id, generation, owner_token, state, probe_token, deadline_at::text AS deadline_at,
                    lease_until > clock_timestamp() AND deadline_at > clock_timestamp() AS live
             FROM prc_outbound_operations WHERE id = ? FOR UPDATE', [$owner->id->value],
        );
    }

    public function activeParent(string $attemptId): ?LedgerRow
    {
        return LedgerRow::one("SELECT a.work_id,a.generation,a.handler_version,w.owner_token,w.lease_until,
            w.input_revision,encode(w.input_hash,'hex') AS input_hash,w.checkpoint_seq,w.stage
            FROM prc_process_attempts a JOIN prc_process_work w ON w.id=a.work_id AND w.generation=a.generation
            WHERE a.id=? AND a.finished_at IS NULL AND w.state='".WorkState::Running->value."' AND w.owner_token IS NOT NULL", [$attemptId]);
    }
}
