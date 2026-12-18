<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Models\Ops\Event;
use App\Models\Ops\Incident;
use App\Services\Ops\Analysis\OpsReportValidator;
use App\Services\Ops\Analysis\PipelineIncidentContext;
use App\Services\Ops\Checks\Rules;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\State;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->at = CarbonImmutable::parse('2026-12-18T12:00:00Z');
    $this->incident = (new Incident)->forceFill([
        'id' => (string) Str::uuid7(), 'rule_id' => 'T07', 'version' => 3, 'state' => State::Open,
    ]);
    $rules = new Rules($this->at, new Policy);
    $this->observation = $rules->estimates(12, 14, 0, $this->at->subHour()->timestamp, 20, 15)->jsonSerialize();
    $this->event = (new Event)->forceFill([
        'incident_id' => $this->incident->id, 'event_type' => 'escalated',
        'incident_version' => 3, 'occurred_at' => $this->at,
        'snapshot' => ['source' => 'ops:supervise', 'observation' => $this->observation],
    ]);
    $this->input = (new PipelineIncidentContext)->synthesize($this->event);
    $this->report = [
        'schema' => 'ops.report.v1', 'analysis_id' => $this->input->analysisId,
        'incident_id' => $this->input->incidentId, 'incident_version' => 3, 'role' => 'pipeline',
        'verdict' => 'probable_cause', 'cause' => 'publication', 'confidence' => 'medium',
        'summary' => 'Выпуск за окно равен нулю. Проверьте очередь "publication".',
        'evidence' => ['F1'], 'recommendation' => 'inspect_queue',
    ];
    $this->validateReport = fn (string $json) => (new OpsReportValidator)->validate(
        $json, $this->input, $this->incident, $this->at,
    );
});

it('projects only bounded facts for the same tick without leaking internal identifiers', function (): void {
    $row = (new Rules($this->at, new Policy))->queue('publication', 'token=secret', 'stalled_progress', 15, true, 720)[1]->jsonSerialize();
    $row['metrics']['token'] = 'secret';
    $row['metrics']['output'] = 'secret';
    $row['diagnostic_code'] = 'secret';
    $stale = array_replace($row, ['as_of' => $this->at->subMinute()->toISOString(), 'metrics' => ['eligible' => 999]]);
    $input = (new PipelineIncidentContext)->synthesize($this->event, [$stale, ...array_fill(0, 11, $row)]);
    $json = $input->json();
    $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($json)->not->toContain('secret', '"eligible":999', $this->incident->id)
        ->and(strlen($json))->toBeLessThanOrEqual(32768)
        ->and($data)->toMatchArray(['schema' => 'ops.input.v1', 'scope' => 'extraction', 'role' => 'pipeline',
            'rule_id' => 'T07', 'thresholds' => ['min_ready' => 10], 'incident_version' => 3])
        ->and($data['facts'][0]['metrics']['ready'])->toBe(12)
        ->and($data['facts'][1]['complete'])->toBeFalse()
        ->and($data['facts'][2])->toMatchArray(['ref' => 'F3', 'source' => 'queue_coverage', 'truncated' => true,
            'scope' => 'publication', 'metrics' => ['eligible' => 15, 'oldest_s' => 720, 'consumer' => true]])
        ->and($data['facts'])->toHaveCount(14);
});

it('refuses ineligible events and arbitrary scopes', function (string $type, string $rule, string $stage): void {
    $this->event->event_type = $type;
    $this->event->snapshot = ['source' => 'ops:supervise', 'observation' => array_replace(
        $this->observation, ['check_id' => $rule, 'stage' => $stage],
    )];
    (new PipelineIncidentContext)->synthesize($this->event);
})->with([['resolved', 'T07', 'extraction'], ['opened', 'T03', 'extraction'], ['opened', 'T07', 'secret']])
    ->throws(InvalidArgumentException::class);

it('requires distinct degraded roles for T04 and rejects a known stage hold', function (): void {
    $rules = new Rules($this->at, new Policy);
    $context = new PipelineIncidentContext;
    $hold = $rules->hold('extraction', 'private-version', true)->jsonSerialize();
    expect(fn () => $context->synthesize($this->event, [$hold]))->toThrow(InvalidArgumentException::class);

    $feed = $rules->daemon('feed', DaemonHealth::Down)->jsonSerialize();
    $relay = $rules->daemon('relay', DaemonHealth::Degraded)->jsonSerialize();
    $this->event->snapshot = ['source' => 'ops:supervise', 'observation' => $feed];
    expect(fn () => $context->synthesize($this->event, [$feed]))->toThrow(InvalidArgumentException::class)
        ->and($context->synthesize($this->event, [$relay, $hold])->json())
        ->toContain('"health":"down"', '"health":"degraded"')->not->toContain('private-version');
});

it('accepts a correlated report and incomplete evidence with the prescribed verdict', function (): void {
    $report = ($this->validateReport)(json_encode($this->report, JSON_THROW_ON_ERROR));
    expect((array) $report)->toBe($this->report);
    $incomplete = array_replace($this->report, [
        'verdict' => 'insufficient_data', 'cause' => 'unknown', 'confidence' => 'low',
        'evidence' => ['F1', 'F2'], 'recommendation' => 'request_more_data',
    ]);
    expect(($this->validateReport)(json_encode($incomplete, JSON_THROW_ON_ERROR))->cause)->toBe('unknown');
});

it('rejects invalid schema, correlations, unsafe content and unsupported evidence', function (array $changes): void {
    ($this->validateReport)(json_encode(array_replace($this->report, $changes), JSON_THROW_ON_ERROR));
})->with([
    [['schema' => 'ops.report.v2']], [['extra' => true]], [['role' => 'llm']],
    [['analysis_id' => (string) Str::uuid()]], [['incident_id' => (string) Str::uuid()]],
    [['incident_version' => 4]], [['verdict' => 'insufficient_data']], [['cause' => 'unknown']],
    [['confidence' => 'certain']], [['recommendation' => 'restart']], [['evidence' => ['F99']]],
    [['evidence' => ['F1', 'F1']]], [['evidence' => ['F2']]], [['evidence' => []]], [['summary' => str_repeat('а', 501)]],
    [['summary' => 'token=secret']], [['summary' => 'https://example.test']], [['summary' => "ok\n"]],
    [['summary' => '<i>']], [['summary' => '   ']], [['summary' => "hello\u{202e}"]],
    [['verdict' => 'insufficient_data', 'cause' => 'unknown', 'confidence' => 'low', 'recommendation' => 'request_more_data']],
])->throws(InvalidArgumentException::class);

it('rejects ambiguous framing, oversized and invalid UTF-8 input', function (): void {
    $json = json_encode($this->report, JSON_THROW_ON_ERROR);
    foreach ([$json.'{}', "~~~json\n$json\n~~~", "\xff".$json, str_repeat(' ', 8192).$json,
        '{"\u0072ole":"pipeline",'.substr($json, 1), '{"cause":{},'.substr($json, 1)] as $invalid) {
        expect(fn () => ($this->validateReport)($invalid))->toThrow(InvalidArgumentException::class);
    }
});

it('rejects expired, future, superseded or closed reports', function (): void {
    $json = json_encode($this->report, JSON_THROW_ON_ERROR);
    $this->at = $this->input->expiresAt;
    expect(fn () => ($this->validateReport)($json))->toThrow(InvalidArgumentException::class);
    $this->at = $this->input->asOf->subSecond();
    expect(fn () => ($this->validateReport)($json))->toThrow(InvalidArgumentException::class);
    $this->at = $this->input->asOf;
    $this->incident->version++;
    expect(fn () => ($this->validateReport)($json))->toThrow(InvalidArgumentException::class);
    $this->incident->version--;
    $this->incident->state = State::Resolved;
    expect(fn () => ($this->validateReport)($json))->toThrow(InvalidArgumentException::class);
});
