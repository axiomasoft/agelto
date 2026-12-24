<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

use App\Dto\Procurement\Network\Control\NetworkOwnerState;
use App\Dto\Procurement\Network\Control\OutboundOperationHandle;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Authority\ControlSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Network\DemandPurpose;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\OutboundOperationState;
use App\Enums\Procurement\Process\Core\AdmissionGroupState;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Repositories\Procurement\Network\OwnerFenceRepository;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;

/** Reuses Process authority; standalone operations lock their immutable control closure first. */
final readonly class NetworkOwnerFence
{
    public function __construct(private AuthorityRepository $authority, private SubjectLockResolver $subjects,
        private OwnerFenceRepository $records = new OwnerFenceRepository,
    ) {}

    public function snapshot(ExecutionLease|OutboundOperationHandle $owner, ?ProviderKey $provider = null): ?AuthoritySnapshot
    {
        if ($owner instanceof OutboundOperationHandle) {
            return null;
        }
        $snapshot = $this->authority->readAuthoritySnapshot($owner->workId, $owner->handlerVersion);
        if ($snapshot instanceof AuthoritySnapshot && $provider !== null) {
            $control = $this->records->providerControl($provider);
            if ($control === null || ! in_array($owner->stage, [StageCode::Screening, StageCode::Extraction], true)) {
                return null;
            }
            $snapshot = new AuthoritySnapshot($snapshot->workId, $snapshot->input, $snapshot->inputRevision, $snapshot->inputHash,
                [...$snapshot->controls, new ControlSnapshot(new ProcessUuid($control->string('id')), $control->string('scope_key'), ControlMode::from($control->string('desired_mode')), $control->int('control_version'))],
                $snapshot->handler, $snapshot->capacity, $snapshot->subjects, $snapshot->admissionGroup, $snapshot->providerOperations);
        }

        return $snapshot instanceof AuthoritySnapshot ? $snapshot : null;
    }

    public function lock(ExecutionLease|OutboundOperationHandle $owner, ?AuthoritySnapshot $snapshot, ?ProviderKey $provider = null,
        bool $allowPausedOwner = false): NetworkOwnerState|TransportBlocked
    {
        CallerTransaction::require('Network owner prefix');
        if ($owner instanceof ExecutionLease) {
            if ($snapshot === null) {
                return new TransportBlocked(NetworkBlockedReason::ConfigurationHold);
            }
            // The work/subjects remain exclusively locked below. A send only reads
            // capacity membership, so shared lane locks preserve the current prefix
            // while independent admitted owners do not serialize behind one lane row.
            $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: false, readOnlyLane: true);
            if ($prefix instanceof PrefixFailure) {
                return new TransportBlocked(NetworkBlockedReason::OwnerLost);
            }
            if (! $prefix->controlsEnabled && ! $allowPausedOwner) {
                return new TransportBlocked(NetworkBlockedReason::Paused);
            }
            if (! $prefix->handlerHealthy) {
                return new TransportBlocked(NetworkBlockedReason::ConfigurationHold);
            }
            $work = $prefix->work;
            if ($work->string('state') !== WorkState::Running->value || $work->int('generation') !== $owner->generation
                || $work->nullableString('owner_token') !== $owner->token->value || $work->bool('lease_expired')
                || $snapshot->inputHash->hex !== $owner->inputHash->hex || $snapshot->inputRevision !== $owner->inputRevision
                || $snapshot->handler->stage !== $owner->stage || ! $prefix->intentActive
                || ! $this->authority->exactMembership($snapshot, $prefix, AdmissionGroupState::Running->value)
                || $prefix->group?->nullableString('attempt_id') !== $owner->attemptId->value
                || $this->subjects->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
                return new TransportBlocked(NetworkBlockedReason::OwnerLost);
            }

            $versions = [];
            foreach ($prefix->subjects as $key => $subject) {
                $versions['subject:'.$key] = $subject->headGeneration;
            }

            $attempt = $this->records->activeAttempt($owner);
            if ($attempt === null) {
                return new TransportBlocked(NetworkBlockedReason::OwnerLost);
            }

            return new NetworkOwnerState(DemandPurpose::Ordinary, null, null, $versions, $provider === null ? $work->nullableInt('platform_id') : null, $provider,
                adapterHealthId: ($id = $attempt->nullableString('adapter_health_id')) === null ? null : new ProcessUuid($id),
                adapterHealthEpoch: $attempt->nullableInt('adapter_health_epoch'), attemptId: $owner->attemptId);
        }
        $parentId = $this->records->parentId($owner);
        $parent = $parentId === null ? null : $this->parentLease($parentId);
        $parentSnapshot = $parent === null ? null : $this->snapshot($parent);
        if ($parentId !== null && ($parent === null || $parentSnapshot === null)) {
            return new TransportBlocked(NetworkBlockedReason::OwnerLost);
        }
        $controls = $this->records->lockControlScopes($owner);
        if ($parent !== null) {
            $lockedKeys = array_map(static fn (LedgerRow $row): string => $row->string('scope_key'), $controls);
            foreach ($parentSnapshot->controls as $scope) {
                if (! in_array($scope->scopeKey, $lockedKeys, true)) {
                    // Never acquire a new earlier-tier control after the composite prefix starts.
                    return new TransportBlocked(NetworkBlockedReason::OwnerLost);
                }
            }
            $parentState = $this->lock($parent, $parentSnapshot);
            if ($parentState instanceof TransportBlocked) {
                return $parentState;
            }
        }
        $operation = $this->records->lockOperation($owner);
        if ($operation === null || $controls === [] || ! $operation->bool('live') || $operation->string('state') !== OutboundOperationState::Open->value
            || $operation->int('generation') !== $owner->generation || $operation->string('owner_token') !== $owner->ownerToken->value
            || $operation->string('kind') !== $owner->kind->value || $operation->nullableString('parent_attempt_id') !== $parentId) {
            return new TransportBlocked(NetworkBlockedReason::OwnerLost);
        }
        foreach ($controls as $control) {
            if ($control->string('desired_mode') !== ControlMode::Enabled->value) {
                return new TransportBlocked(NetworkBlockedReason::Paused);
            }
        }
        $purpose = match ($owner->kind->value) {
            'probe' => DemandPurpose::Probe,
            'diagnostic' => DemandPurpose::Diagnostic,
            default => DemandPurpose::Ordinary,
        };

        return new NetworkOwnerState($purpose, $operation->nullableString('probe_token'), new \DateTimeImmutable($operation->string('deadline_at')), platformId: $operation->nullableInt('platform_id'), providerKey: $operation->nullableString('provider_key') === null ? null : new ProviderKey($operation->string('provider_key')),
            operationId: $owner->id, adapterHealthId: ($adapterId = $operation->nullableString('adapter_health_id')) === null ? null : new ProcessUuid($adapterId),
            adapterHealthEpoch: $operation->nullableInt('adapter_health_epoch'));
    }

    /** Unlocked immutable attempt linkage; lock() rechecks the complete live parent prefix. */
    private function parentLease(string $attemptId): ?ExecutionLease
    {
        $row = $this->records->activeParent($attemptId);

        return $row === null ? null : new ExecutionLease(new WorkId(new ProcessUuid($row->string('work_id'))),
            new ProcessUuid($attemptId), $row->int('generation'), new ProcessUuid($row->string('owner_token')),
            new \DateTimeImmutable($row->string('lease_until')), $row->int('input_revision'), new ContentHash($row->string('input_hash')),
            $row->int('checkpoint_seq'), null, StageCode::from($row->string('stage')), $row->string('handler_version'));
    }
}
