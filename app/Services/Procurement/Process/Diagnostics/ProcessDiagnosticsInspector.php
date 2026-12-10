<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Enums\Procurement\Ai\AnalysisStep;
use App\Services\Procurement\Health\PlatformCertificateCheck;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\SecretRedactor;
use Illuminate\Support\Str;

/**
 * @phpstan-import-type StageQueueReport from StageQueueInspector
 * @phpstan-import-type DesktopQueueReport from DesktopQueueInspector
 */
final readonly class ProcessDiagnosticsInspector
{
    public function __construct(
        private PipelineDiagnosticsInspector $pipeline,
        private ProcessLedgerInspector $ledger,
        private StageQueueInspector $stageQueues,
        private ?RedisMemoryInspector $redisMemory = null,
        private ?PlatformCertificateCheck $certificates = null,
        private ?DesktopQueueInspector $desktopQueues = null,
    ) {}

    /**
     * @return array<string, string>
     */
    public function inspectAll(): array
    {
        $checks = [
            'stuck_screening' => fn (): array => $this->stuckAnalyses(step: AnalysisStep::Screening, configKey: 'analysis_stuck_minutes', findingKey: 'stuck_screening'),
            'stuck_extraction' => fn (): array => $this->stuckAnalyses(step: AnalysisStep::Extraction, configKey: 'checkpoint_stuck_minutes', findingKey: 'stuck_extraction'),
            'stuck_runs' => $this->stuckRuns(...),
            'stuck_documents' => $this->stuckDocuments(...),
            'unknown_spike' => $this->unknownSpike(...),
            'unprocessable_spike' => $this->unprocessableSpike(...),
            'estimate_mismatch_spike' => $this->estimateMismatchSpike(...),
            'model_eol' => $this->eolModels(...),
            'backlog' => $this->backlogSpike(...),
            'failure_rate' => $this->failureRateSpike(...),
            'no_completions' => $this->noCompletions(...),
            'open_incidents' => $this->openIncidents(...),
            'blocked_work' => $this->blockedWork(...),
            'stale_outbox' => $this->staleOutbox(...),
            'handler_holds' => $this->handlerHolds(...),
            'daemon_health' => $this->daemonHealth(...),
            'stage_queues' => $this->stageQueueCoverage(...),
            'desktop_queue' => $this->desktopQueueFindings(...),
            'redis_memory' => $this->redisMemory(...),
            'ca_cert_expiring' => $this->caCertificates(...),
        ];

        $findings = [];
        foreach ($checks as $key => $check) {
            try {
                $findings = [...$findings, ...$check()];
            } catch (\Throwable $e) {
                ProcessLog::daemonError('diagnostics', 'diagnostic_check_failed', $e, ['check' => $key]);
                $exceptionClass = $e::class;
                $safeMessage = Str::limit(SecretRedactor::text($e->getMessage()), 160);
                $findings[$key] = "Ошибка выполнения диагностической проверки ({$key}): {$exceptionClass} — {$safeMessage}";
            }
        }

        return $findings;
    }

    /** @return array<string, string> */
    public function caCertificates(): array
    {
        $checker = $this->certificates ?? app(PlatformCertificateCheck::class);
        $findings = [];

        foreach (array_keys(config()->array('platforms.definitions', [])) as $platformCode) {
            if (! is_string($platformCode) || $platformCode === '') {
                continue;
            }
            foreach ($checker->inspect($platformCode) as $status) {
                if (! $status->expiringSoon && ! $status->expired) {
                    continue;
                }
                $severity = $status->critical || $status->expired ? 'CRITICAL' : 'WARNING';
                $key = 'ca_cert_expiring:'.$status->fingerprintSha256;
                $findings[$key] = sprintf(
                    '[%s] ca_cert_expiring (%s): %s (%s) истекает %s UTC (осталось %d дн., serial=%s, sha256=%s)',
                    $severity,
                    $status->host,
                    $status->subjectCn,
                    $status->keyAlgorithm,
                    $status->validTo->format('Y-m-d H:i:s'),
                    $status->daysRemaining,
                    $status->serialNumber !== '' ? $status->serialNumber : 'unknown',
                    $status->fingerprintSha256,
                );
            }
        }

        return $findings;
    }

    /** @return array<string, string> */
    public function stuckAnalyses(AnalysisStep $step, string $configKey, string $findingKey): array
    {
        return $this->pipeline->stuckAnalyses(step: $step, configKey: $configKey, findingKey: $findingKey);
    }

    /** @return array<string, string> */
    public function stuckRuns(): array
    {
        return $this->pipeline->stuckRuns();
    }

    /** @return array<string, string> */
    public function stuckDocuments(): array
    {
        return $this->pipeline->stuckDocuments();
    }

    /** @return array<string, string> */
    public function unknownSpike(): array
    {
        return $this->pipeline->unknownSpike();
    }

    /** @return array<string, string> */
    public function unprocessableSpike(): array
    {
        return $this->pipeline->unprocessableSpike();
    }

    /** @return array<string, string> */
    public function estimateMismatchSpike(): array
    {
        return $this->pipeline->estimateMismatchSpike();
    }

    /** @return array<string, string> */
    public function eolModels(): array
    {
        return $this->pipeline->eolModels();
    }

    /** @return array<string, string> */
    public function backlogSpike(): array
    {
        return $this->pipeline->backlogSpike();
    }

    /** @return array<string, string> */
    public function failureRateSpike(): array
    {
        return $this->pipeline->failureRateSpike();
    }

    /** @return array<string, string> */
    public function noCompletions(): array
    {
        return $this->pipeline->noCompletions();
    }

    /** @return array<string, string> */
    public function openIncidents(): array
    {
        return $this->ledger->openIncidents();
    }

    /** @return array<string, string> */
    public function blockedWork(): array
    {
        return $this->ledger->blockedWork();
    }

    /** @return array<string, string> */
    public function staleOutbox(): array
    {
        return $this->ledger->staleOutbox();
    }

    /** @return array<string, string> */
    public function handlerHolds(): array
    {
        return $this->ledger->handlerHolds();
    }

    /** @return array<string, string> */
    public function daemonHealth(): array
    {
        return $this->ledger->daemonHealth();
    }

    /** @return array<string, string> */
    public function stageQueueCoverage(): array
    {
        return $this->stageQueues->stageQueueCoverage();
    }

    /** @return array<string, string> */
    public function redisMemory(): array
    {
        return ($this->redisMemory ?? app(RedisMemoryInspector::class))->redisMemoryUsage();
    }

    /** @return StageQueueReport */
    public function inspectStageQueues(): array
    {
        return $this->stageQueues->inspectStageQueues();
    }

    /** @return array<string, string> */
    public function desktopQueueFindings(): array
    {
        return ($this->desktopQueues ?? app(DesktopQueueInspector::class))->findings();
    }

    /** @return DesktopQueueReport */
    public function inspectDesktopQueue(): array
    {
        return ($this->desktopQueues ?? app(DesktopQueueInspector::class))->inspect();
    }
}
