<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Models\Ops\Event;
use App\Models\Ops\Incident;
use App\Models\User;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\IncidentEventType;
use App\Services\Ops\Data\Mode;
use App\Services\Ops\Data\OperatorAction;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\Severity;
use App\Services\Ops\Data\State;
use App\Services\Ops\Data\Status;
use App\Settings\AlertingAndDiagnosticsSettings;
use App\Settings\OpsSupervisorSettings;
use App\Support\SecretRedactor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final readonly class IncidentLifecycle
{
    public function __construct(private PlanOpsDeliveries $deliveries) {}

    public function act(User $actor, OperatorAction $action, string $id, int $expectedVersion, string $reason): bool
    {
        if (! $action->allowed($actor)) {
            throw new AuthorizationException;
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 200 || preg_match('/\p{C}/u', $reason) !== 0) {
            throw new InvalidArgumentException('Укажите причину в одной строке до 200 символов.');
        }

        return DB::transaction(function () use ($actor, $action, $id, $expectedVersion, $reason): bool {
            $environment = app()->environment();
            $incident = Incident::query()->whereIn('environment', [$environment, 'shadow:'.$environment])
                ->lockForUpdate()->findOrFail($id);
            if ($incident->version !== $expectedVersion || ! $action->applicable($incident)) {
                return false;
            }

            $now = CheckSlots::now();
            $previous = $incident->state;
            if ($action === OperatorAction::Ack) {
                $incident->acknowledged_at = $now;
            } else {
                $incident->state = State::Resolved;
                $incident->resolved_at = $now;
            }
            $incident->version++;
            $incident->saveOrFail();

            $event = Event::query()->forceCreate([
                'incident_id' => $incident->id,
                'incident_version' => $incident->version,
                'event_type' => $action === OperatorAction::Ack ? IncidentEventType::Acknowledged->value : IncidentEventType::Resolved->value,
                'occurred_at' => $now,
                'snapshot' => [
                    'source' => 'operator', 'actor_id' => $actor->id, 'reason' => SecretRedactor::text($reason),
                    'previous_state' => $previous->value, 'state' => $incident->state->value,
                    'environment' => $incident->environment, 'severity' => $incident->severity->value,
                    'fingerprint' => $incident->fingerprint, 'first_seen' => $incident->first_seen->toISOString(),
                    'observation' => ['check_id' => $incident->rule_id, 'scope' => $incident->scope],
                ],
            ]);
            if ($action === OperatorAction::Resolve && $incident->environment === $environment) {
                $settings = new OpsSupervisorSettings;
                $settings->refresh();
                $policy = Policy::fromSettings($settings, $settings->mode === Mode::Live->value
                    && (new AlertingAndDiagnosticsSettings)->telegram_alerts_enabled);
                $this->deliveries->plan($event, $incident, $policy);
            }

            return true;
        });
    }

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
        if ($policy->mode === Mode::Live && in_array($transition, [IncidentEventType::Opened->value, IncidentEventType::Escalated->value, IncidentEventType::Resolved->value], true)) {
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
                    return $incident->exists ? null : IncidentEventType::Pending->value;
                }
                $incident->state = State::Open;
                $incident->opened_at = $result->asOf;

                return IncidentEventType::Opened->value;
            }

            $resumed = $incident->state === State::Recovering;
            $incident->state = State::Open;
            if ($incident->severity === Severity::Warning && $result->severity === Severity::Critical) {
                $incident->severity = Severity::Critical;
                $incident->acknowledged_at = null;

                return IncidentEventType::Escalated->value;
            }

            return $resumed ? IncidentEventType::Relapsed->value : null;
        }

        $incident->breaches = 0;
        if ($result->status !== Status::Ok) {
            $incident->recoveries = 0;
            if ($incident->state === State::Recovering) {
                $incident->state = State::Open;

                return IncidentEventType::Interrupted->value;
            }

            return null;
        }

        $incident->recoveries++;
        if ($incident->recoveries >= max(2, $policy->recover)) {
            $pending = $incident->state === State::Pending;
            $incident->state = State::Resolved;
            $incident->resolved_at = $result->asOf;

            return $pending ? IncidentEventType::Discarded->value : IncidentEventType::Resolved->value;
        }
        if ($incident->state === State::Open) {
            $incident->state = State::Recovering;

            return IncidentEventType::Recovering->value;
        }

        return null;
    }
}
