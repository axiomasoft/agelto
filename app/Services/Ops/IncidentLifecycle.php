<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Models\Ops\Event;
use App\Models\Ops\Incident;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\Mode;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\Severity;
use App\Services\Ops\Data\State;
use App\Services\Ops\Data\Status;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class IncidentLifecycle
{
    public function __construct(private PlanOpsDeliveries $deliveries) {}

    /** Called under the checker slot lock. */
    public function record(string $environment, CheckResult $result, Policy $policy, bool $continuous): void
    {
        if (DB::transactionLevel() === 0 || $policy->mode === Mode::Off) {
            throw new LogicException('An active supervisor transaction is required.');
        }

        $fingerprint = $result->fingerprint($environment);
        $incident = Incident::query()->where('fingerprint', $fingerprint)->whereNull('resolved_at')->lockForUpdate()->first();
        if ($incident === null) {
            if ($result->severity === null) {
                return;
            }
            $incident = new Incident;
            $incident->environment = $environment;
            $incident->fingerprint = $fingerprint;
            $incident->rule_id = $result->rule;
            $incident->scope = $result->scope;
            $incident->state = State::Pending;
            $incident->severity = $result->severity;
            $incident->first_seen = $result->asOf;
            $incident->version = $incident->observations = $incident->recoveries = $incident->breaches = 0;
        }

        $incident->last_seen = $result->asOf;
        $incident->observations++;
        $transition = $this->advance($incident, $result, $policy, $continuous);
        if ($transition !== null) {
            $incident->version++;
        }
        $incident->saveOrFail();
        if ($transition === null) {
            return;
        }

        $event = Event::query()->forceCreate([
            'incident_id' => $incident->id,
            'incident_version' => $incident->version,
            'event_type' => $transition,
            'occurred_at' => $result->asOf,
            'snapshot' => [
                'environment' => $environment, 'source' => 'ops:supervise', 'policy_version' => $policy->version(),
                'severity' => $incident->severity->value, 'fingerprint' => $fingerprint,
                'first_seen' => $incident->first_seen->toISOString(), 'state' => $incident->state->value,
                'observation' => $result->jsonSerialize(),
            ],
        ]);
        if ($policy->mode === Mode::Live && in_array($transition, ['opened', 'escalated', 'resolved'], true)) {
            $this->deliveries->plan($event, $incident, $policy);
        }
    }

    private function advance(Incident $incident, CheckResult $result, Policy $policy, bool $continuous): ?string
    {
        if (! $continuous) {
            $incident->breaches = $incident->recoveries = 0;
        }

        if ($result->severity !== null) {
            $incident->recoveries = 0;
            $incident->breaches++;
            if ($incident->state === State::Pending) {
                $incident->severity = $result->severity;
                if ($incident->breaches < $result->confirmations($policy)) {
                    return $incident->exists ? null : 'pending';
                }
                $incident->state = State::Open;
                $incident->opened_at = $result->asOf;

                return 'opened';
            }

            $resumed = $incident->state === State::Recovering;
            $incident->state = State::Open;
            if ($incident->severity === Severity::Warning && $result->severity === Severity::Critical) {
                $incident->severity = Severity::Critical;
                $incident->acknowledged_at = null;

                return 'escalated';
            }

            return $resumed ? 'relapsed' : null;
        }

        $incident->breaches = 0;
        if ($incident->state === State::Pending) {
            $incident->state = State::Resolved;
            $incident->resolved_at = $result->asOf;

            return 'discarded';
        }
        if ($result->status !== Status::Ok) {
            $incident->recoveries = 0;
            if ($incident->state === State::Recovering) {
                $incident->state = State::Open;

                return 'interrupted';
            }

            return null;
        }

        $incident->recoveries++;
        if ($incident->recoveries >= $policy->recover) {
            $incident->state = State::Resolved;
            $incident->resolved_at = $result->asOf;

            return 'resolved';
        }
        if ($incident->state === State::Open) {
            $incident->state = State::Recovering;

            return 'recovering';
        }

        return null;
    }
}
