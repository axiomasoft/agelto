<?php

declare(strict_types=1);

namespace App\Services\Ops\Analysis;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Enums\Procurement\Process\Governance\DaemonKind;
use App\Models\Ops\CheckSlot;
use App\Models\Ops\Event;
use App\Models\Ops\Incident;
use App\Services\Ops\Data\State;
use App\Services\Ops\Data\Status;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class PipelineIncidentContext
{
    private const array SOURCES = ['stage_flow', 'daemon_health', 'queue_coverage', 'holds_outbox', 'transition_errors'];

    private const array CODES = [
        'no_work', 'paused', 'waiting_remote_job', 'storage_unavailable', 'no_route', 'active_backlog',
        'unconsumed_queue', 'stalled_progress', 'paused_or_held', 'insufficient_ready', 'warming_up',
        'source_unavailable', 'budget_exhausted',
    ];

    public function prepare(Incident $incident): AnalysisInput
    {
        if ($incident->environment !== app()->environment() || $incident->state !== State::Open) {
            throw new InvalidArgumentException('Expected an open live incident.');
        }

        $event = Event::query()->where('incident_id', $incident->id)
            ->where('incident_version', $incident->version)->sole();
        $snapshot = $event->snapshot;
        if (($snapshot['environment'] ?? null) !== $incident->environment
            || ($snapshot['fingerprint'] ?? null) !== $incident->fingerprint
            || ! is_string($snapshot['policy_version'] ?? null)
            || data_get($snapshot, 'observation.check_id') !== $incident->rule_id) {
            throw new InvalidArgumentException('Missing supervisor observation for this transition.');
        }
        $slots = CheckSlot::query()->where('environment', $incident->environment)
            ->where('as_of', $event->occurred_at)->where('status', 'completed')
            ->where('policy_version', $snapshot['policy_version'])
            ->orderBy('checker')->get(['results']);

        $observations = [];
        foreach ($slots as $slot) {
            foreach ($slot->results ?? [] as $fingerprint => $observation) {
                if ($fingerprint !== $incident->fingerprint && is_array($observation)) {
                    $observations[] = $observation;
                }
            }
        }

        return $this->synthesize($event, $observations);
    }

    /** @param list<array<array-key, mixed>> $observations */
    public function synthesize(Event $event, array $observations = []): AnalysisInput
    {
        $primary = $event->snapshot['observation'] ?? null;
        if (! in_array($event->event_type, ['opened', 'escalated'], true)
            || ($event->snapshot['source'] ?? null) !== 'ops:supervise'
            || ! is_array($primary) || ($primary['status'] ?? null) !== 'breach'
            || ! is_string($primary['as_of'] ?? null) || ! is_string($primary['check_id'] ?? null)
            || $this->source($primary) === null || $event->incident_version < 1) {
            throw new InvalidArgumentException('Ineligible pipeline event.');
        }
        $at = CarbonImmutable::parse($primary['as_of'])->utc();
        if ($at->toISOString() !== $primary['as_of'] || $at->timestamp !== $event->occurred_at->timestamp) {
            throw new InvalidArgumentException('Inconsistent observation time.');
        }
        $scope = $this->scope($primary);
        if ($scope === null) {
            throw new InvalidArgumentException('Unknown incident scope.');
        }
        $groups = array_fill_keys(self::SOURCES, []);
        $truncated = [];
        $degraded = [];
        foreach ([$primary, ...$observations] as $index => $row) {
            $source = $this->source($row);
            if ($source === null || ($row['as_of'] ?? null) !== $primary['as_of']) {
                continue;
            }
            if (($row['status'] ?? null) === Status::Breach->value) {
                $affected = $this->scope($row);
                if ($source === 'daemon_health' && $affected !== null) {
                    $degraded[$affected] = true;
                }
                if ($source === 'holds_outbox' && $affected === $scope && in_array($primary['check_id'], ['T06', 'T07'], true)) {
                    throw new InvalidArgumentException('Known stage hold.');
                }
            }
            if (count($groups[$source]) >= 10) {
                $truncated[$source] = true;

                continue;
            }
            $groups[$source][] = ['primary' => $index === 0, ...$this->fact($row, $at)];
        }
        if (($primary['check_id'] === 'T04' && (isset($primary['stage']) || count($degraded) < 2))
            || ($primary['check_id'] === 'T06' && data_get($primary, 'metrics.consumer') !== true)) {
            throw new InvalidArgumentException('Unconfirmed pipeline anomaly.');
        }

        $facts = [];
        foreach ($groups as $source => $samples) {
            // Missing sources are evidence of incomplete coverage, never proof of health.
            foreach ($samples ?: [['complete' => false, 'status' => 'missing', 'as_of' => $at->toISOString()]] as $sample) {
                $facts[] = ['ref' => 'F'.(count($facts) + 1), 'source' => $source,
                    'truncated' => isset($truncated[$source]), ...$sample];
            }
        }

        $minimum = data_get($primary, 'metrics.min_ready');

        return new AnalysisInput($event->incident_id, $event->incident_version, $primary['check_id'],
            $at, $scope, is_int($minimum) ? ['min_ready' => $minimum] : [], $facts);
    }

    /** @param array<array-key, mixed> $row */
    private function source(array $row): ?string
    {
        return match ($row['check_id'] ?? null) {
            'T07' => 'stage_flow',
            'T04' => isset($row['stage']) ? 'queue_coverage' : 'daemon_health',
            'T06' => 'queue_coverage',
            'T05' => 'holds_outbox',
            'T08', 'T12' => 'transition_errors',
            default => null,
        };
    }

    /** @param array<array-key, mixed> $row */
    private function scope(array $row): ?string
    {
        if (is_string($row['stage'] ?? null)) {
            return StageCode::tryFrom($row['stage'])?->value;
        }
        if (($row['check_id'] ?? null) === 'T04' && is_string($row['scope'] ?? null)
            && str_starts_with($row['scope'], 'daemon:')) {
            return DaemonKind::tryFrom(substr($row['scope'], 7))?->value;
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array{complete: bool, ...}
     */
    private function fact(array $row, CarbonImmutable $at): array
    {
        $status = is_string($row['status'] ?? null) ? Status::tryFrom($row['status']) : null;
        $scope = $this->scope($row);
        $values = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];
        $metrics = [];
        foreach (['eligible', 'oldest_s', 'ready', 'raw_ready', 'output', 'daily', 'procurements',
            'succeeded', 'failed_item', 'unknown_count', 'extraction_successes', 'publication_successes'] as $key) {
            if (is_int($values[$key] ?? null) && $values[$key] >= 0) {
                $metrics[$key] = $values[$key];
            }
        }
        if (is_bool($values['consumer'] ?? null)) {
            $metrics['consumer'] = $values['consumer'];
        }
        if (is_string($values['health'] ?? null) && DaemonHealth::tryFrom($values['health']) !== null) {
            $metrics['health'] = $values['health'];
        }
        $code = $row['diagnostic_code'] ?? $values['status'] ?? null;
        $start = is_string($row['window_start'] ?? null) ? CarbonImmutable::parse($row['window_start'])->utc() : null;

        return [
            'scope' => $scope, 'rule_id' => $row['check_id'], 'status' => $status?->value,
            'code' => in_array($code, self::CODES, true) ? $code : null,
            'window_start' => $start?->toISOString(), 'as_of' => $at->toISOString(),
            'metrics' => $metrics,
            'complete' => $scope !== null && $status !== null && $status !== Status::Unknown
                && ($metrics !== [] || $row['check_id'] === 'T05'),
        ];
    }
}
