<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Authority;

use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\IncidentState;
use App\Enums\Procurement\Process\Governance\OperatorCommandStatus;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\DB;

/**
 * Writer prc_process_incidents: один нерешённый incident на fingerprint (partial unique). Повтор
 * того же fingerprint только обновляет last_seen/occurrences; открытие журналируется incident
 * transition с projection intent в той же tx. Evidence — только typed IDs, без payload/secrets.
 */
final readonly class IncidentRepository
{
    public function __construct(private TransitionRepository $transitions) {}

    public function openMembershipIncident(
        WorkId $workId,
        string $scopeKey,
        string $reason,
        ?ProcessUuid $incidentId = null,
        ?ProcessUuid $eventId = null,
        ?ProcessUuid $messageId = null,
    ): void {
        $this->open(
            fingerprint: ContentHash::of('admission-membership:v1:'.$workId->value->value),
            scopeKey: $scopeKey,
            kind: 'admission_membership_mismatch',
            evidence: ['work_id' => $workId->value->value, 'reason' => $reason],
            incidentId: $incidentId ?? ProcessUuid::random(),
            eventId: $eventId ?? ProcessUuid::random(),
            projectionMessageId: $messageId ?? ProcessUuid::random(),
        );
    }

    /** @param array<string, int|string> $evidence */
    public function open(
        ContentHash $fingerprint,
        string $scopeKey,
        string $kind,
        array $evidence,
        ProcessUuid $incidentId,
        ProcessUuid $eventId,
        ProcessUuid $projectionMessageId,
    ): ProcessUuid {
        CallerTransaction::require('Incident open');
        $row = LedgerRow::one(
            "INSERT INTO prc_process_incidents
               (id, fingerprint, scope_key, kind, state, first_seen_at, last_seen_at, occurrences, transition_seq, evidence, evidence_schema_version)
             VALUES (?, decode(?, 'hex'), ?, ?, '".IncidentState::Open->value."', clock_timestamp(), clock_timestamp(), 1, 1, ?::jsonb, 1)
             ON CONFLICT (fingerprint) WHERE state <> '".IncidentState::Resolved->value."'
             DO UPDATE SET last_seen_at = clock_timestamp(), occurrences = prc_process_incidents.occurrences + 1
             RETURNING id, (xmax = 0) AS inserted",
            [$incidentId->value, $fingerprint->hex, $scopeKey, $kind, json_encode($evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)],
        ) ?? throw new \LogicException('Incident upsert returned no row.');
        $id = new ProcessUuid($row->string('id'));
        if ($row->bool('inserted')) {
            $this->transitions->recordIncident(new TransitionData(
                eventId: $eventId,
                projectionMessageId: $projectionMessageId,
                entityId: $id,
                entitySeq: 1,
                previousState: null,
                newState: IncidentState::Open->value,
                reasonCode: $kind,
                actor: ActorKind::System,
            ));
            DB::afterCommit(static function () use ($id, $scopeKey, $kind, $evidence): void {
                ProcessLog::incidentOpened($id->value, $scopeKey, $kind, $evidence);
            });
        }

        return $id;
    }

    /**
     * AcknowledgeIncident: open → acknowledged под row FOR UPDATE с optimistic transition_seq.
     * Resolved incident не переоткрывается (Terminal), уже acknowledged — Duplicate без второго
     * transition. Acknowledge не закрывает причину: fingerprint остаётся нерешённым до resolve.
     */
    public function acknowledge(
        ProcessUuid $incidentId,
        int $expectedTransitionSeq,
        string $reason,
        int $actorId,
        ProcessUuid $eventId,
        ProcessUuid $projectionMessageId,
    ): OperatorCommandStatus {
        CallerTransaction::require('Incident acknowledge');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 200 || str_contains($reason, "\0")) {
            throw new \InvalidArgumentException('Incident acknowledge requires a reason.');
        }
        $reason = SecretRedactor::text($reason);
        $row = LedgerRow::one('SELECT state, transition_seq FROM prc_process_incidents WHERE id = ? FOR UPDATE', [$incidentId->value]);
        if ($row === null) {
            return OperatorCommandStatus::NotFound;
        }
        $state = $row->string('state');
        if ($state === IncidentState::Resolved->value) {
            return OperatorCommandStatus::Terminal;
        }
        if ($state === IncidentState::Acknowledged->value) {
            return OperatorCommandStatus::Duplicate;
        }
        if ($row->int('transition_seq') !== $expectedTransitionSeq) {
            return OperatorCommandStatus::VersionConflict;
        }
        $changed = LedgerRow::one(
            "UPDATE prc_process_incidents SET state = '".IncidentState::Acknowledged->value."', acknowledged_by = ?, transition_seq = transition_seq + 1
             WHERE id = ? RETURNING transition_seq",
            [$actorId, $incidentId->value],
        ) ?? throw new \LogicException('Incident row vanished under its own lock.');
        $this->transitions->recordIncident(new TransitionData(
            eventId: $eventId,
            projectionMessageId: $projectionMessageId,
            entityId: $incidentId,
            entitySeq: $changed->int('transition_seq'),
            previousState: IncidentState::Open->value,
            newState: IncidentState::Acknowledged->value,
            reasonCode: 'manual_acknowledge',
            actor: ActorKind::Operator,
            actorId: $actorId,
            details: ['reason' => $reason],
        ));

        return OperatorCommandStatus::Applied;
    }

    public function resolveByFingerprint(
        ContentHash $fingerprint,
        string $reasonCode,
        ProcessUuid $eventId,
        ProcessUuid $projectionMessageId,
    ): bool {
        CallerTransaction::require('Incident resolve');
        $row = LedgerRow::one(
            "SELECT id, state FROM prc_process_incidents WHERE fingerprint = decode(?, 'hex') AND state <> '".IncidentState::Resolved->value."' FOR UPDATE",
            [$fingerprint->hex],
        );
        if ($row === null) {
            return false;
        }

        $incidentId = new ProcessUuid($row->string('id'));
        $previousState = $row->string('state');

        $changed = LedgerRow::one(
            "UPDATE prc_process_incidents
             SET state = '".IncidentState::Resolved->value."', resolved_at = clock_timestamp(), transition_seq = transition_seq + 1
             WHERE id = ? RETURNING transition_seq",
            [$incidentId->value],
        ) ?? throw new \LogicException('Incident row vanished under its own lock.');

        $this->transitions->recordIncident(new TransitionData(
            eventId: $eventId,
            projectionMessageId: $projectionMessageId,
            entityId: $incidentId,
            entitySeq: $changed->int('transition_seq'),
            previousState: $previousState,
            newState: IncidentState::Resolved->value,
            reasonCode: $reasonCode,
            actor: ActorKind::System,
        ));

        return true;
    }

    public function lockByFingerprint(ContentHash $key): ?LedgerRow
    {
        return LedgerRow::one("SELECT id,state FROM prc_process_incidents WHERE fingerprint=decode(?,'hex') ORDER BY id FOR UPDATE", [$key->hex]);
    }
}
