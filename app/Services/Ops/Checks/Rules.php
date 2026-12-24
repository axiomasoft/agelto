<?php

declare(strict_types=1);

namespace App\Services\Ops\Checks;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Delivery\StageQueueStatus;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Services\Ops\Data\CheckCode;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\Severity;
use App\Services\Ops\Data\Status;
use Carbon\CarbonImmutable;

final readonly class Rules
{
    public function __construct(private CarbonImmutable $at, private Policy $policy) {}

    public function disk(float|false $total, float|false $free): CheckResult
    {
        if ($total === false || $free === false || $total <= 0 || $free < 0 || $free > $total) {
            return new CheckResult(CheckCode::T03->value, 'storage', $this->at, Status::Unknown, diagnostic: 'disk_unavailable');
        }

        $used = ($total - $free) * 100 / $total;
        $severity = match (true) {
            $used >= $this->policy->diskCritical => Severity::Critical,
            $used >= $this->policy->diskWarn => Severity::Warning,
            default => null,
        };
        $hold = $severity === null && $used >= $this->policy->diskClear;

        return new CheckResult(CheckCode::T03->value, 'storage', $this->at,
            $severity !== null ? Status::Breach : ($hold ? Status::Suppressed : Status::Ok),
            $severity, ['used_pct' => $used, 'free_bytes' => (int) $free, 'threshold_pct' => match ($severity) {
                Severity::Critical => $this->policy->diskCritical,
                Severity::Warning => $this->policy->diskWarn,
                null => $this->policy->diskClear,
            }],
            $hold ? 'hysteresis' : null);
    }

    public function daemon(string $role, DaemonHealth $health): CheckResult
    {
        $severity = match ($health) {
            DaemonHealth::Healthy => null,
            DaemonHealth::Degraded => Severity::Warning,
            DaemonHealth::Down => Severity::Critical,
        };

        return new CheckResult(CheckCode::T04->value, 'daemon:'.$role, $this->at,
            $severity === null ? Status::Ok : Status::Breach, $severity, ['health' => $health->value]);
    }

    public function hold(string $stage, string $version, bool $held): CheckResult
    {
        return new CheckResult(CheckCode::T05->value, 'handler:'.$stage.':'.$version, $this->at,
            $held ? Status::Breach : Status::Ok, $held ? Severity::Critical : null, stage: $stage);
    }

    /** @return list<CheckResult> */
    public function queue(string $stage, string $queue, string $status, int $eligible, bool $consumer, int $oldest): array
    {
        $suppressed = $eligible === 0 && $status !== StageQueueStatus::NoWork->value;
        $metrics = ['eligible' => $eligible, 'oldest_s' => $oldest, 'consumer' => $consumer, 'status' => $status];
        $missing = $eligible > 0 && ! $consumer;
        $stalled = $status === StageQueueStatus::StalledProgress->value && ! $missing && $eligible > 0;

        return [
            new CheckResult(CheckCode::T04->value, $queue, $this->at,
                $missing ? Status::Breach : ($suppressed ? Status::Suppressed : Status::Ok),
                $missing ? Severity::Critical : null, $metrics, stage: $stage),
            new CheckResult(CheckCode::T06->value, $queue, $this->at,
                $stalled ? Status::Breach : ($suppressed || $missing ? Status::Suppressed : Status::Ok),
                $stalled ? Severity::Warning : null, $metrics, stage: $stage),
        ];
    }

    public function estimates(int $ready, int $raw, int $output, ?int $expectedSince, int $daily, int $procurements, bool $blocked = false): CheckResult
    {
        $start = $this->at->subMinutes($this->policy->windowMinutes);
        $since = ! $blocked && $ready >= $this->policy->minReady ? ($expectedSince ?? $this->at->getTimestamp()) : null;
        [$status, $reason] = match (true) {
            $blocked => [Status::Suppressed, 'paused_or_held'],
            $output > 0 => [Status::Ok, null],
            $since === null => [Status::Suppressed, 'insufficient_ready'],
            $since > $start->getTimestamp() => [Status::Suppressed, 'warming_up'],
            default => [Status::Breach, null],
        };

        return new CheckResult(CheckCode::T07->value, 'estimates', $this->at, $status,
            $status === Status::Breach ? Severity::Critical : null,
            ['ready' => $ready, 'raw_ready' => $raw, 'expected_since' => $since, 'output' => $output,
                'daily' => $daily, 'procurements' => $procurements, 'min_ready' => $this->policy->minReady],
            $reason, $start, StageCode::Extraction->value);
    }
}
