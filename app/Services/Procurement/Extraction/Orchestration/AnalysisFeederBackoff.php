<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Ai\NoSelectableLlmAccounts;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use ControLlm\Errors\OperationDenied;

/** Local to the daemon's screening producer. Never delays manual runs or other producers. */
final class AnalysisFeederBackoff
{
    private const int SUMMARY_INTERVAL_NS = 900_000_000_000;

    private int $resumeAtNs = 0;

    private int $nextSummaryNs = 0;

    private int $denials = 0;

    private int $lastDelay = 0;

    public function __construct(private readonly ProcessClock $clock) {}

    /** @phpstan-impure Учитывает текущее время и отказы с момента последнего вызова. */
    public function paused(): bool
    {
        return $this->clock->monotonicNs() < $this->resumeAtNs;
    }

    public function exhausted(OperationDenied $failure): void
    {
        $now = $this->clock->monotonicNs();
        $delay = 0;
        if ($failure->getPrevious() instanceof NoSelectableLlmAccounts) {
            $delay = min(60, max(30, $failure->retryAfterSeconds ?? 45));
            $this->resumeAtNs = $now + $delay * 1_000_000_000;
        }

        $this->denials++;
        $this->lastDelay = $delay;
        $this->flushSummaryIfDue();
    }

    /** Flush the final interval even if the next probe succeeds or the backlog is empty. */
    public function flushSummaryIfDue(): void
    {
        if ($this->denials === 0) {
            return;
        }
        $now = $this->clock->monotonicNs();
        if ($now < $this->nextSummaryNs) {
            return;
        }

        ProcessLog::deliveryWarning('analysis_feeder_skipped', [
            'reason' => 'llm_all_routes_exhausted',
            'stage' => StageCode::Screening->value,
            'route_denials' => $this->denials,
            'backoff_seconds' => $this->lastDelay,
        ]);
        $this->denials = 0;
        $this->nextSummaryNs = $now + self::SUMMARY_INTERVAL_NS;
    }
}
