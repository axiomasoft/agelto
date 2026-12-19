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
        private RedisMemoryInspector $redisMemory,
        private PlatformCertificateCheck $certificates,
        private DesktopQueueInspector $desktopQueues,
    ) {}

    /**
     * @return array<string, string>
     */
    public function inspectAll(): array
    {
        return $this->report()['findings'];
    }

    /**
     * Предупреждения и подробности основаны на одних и тех же выборках.
     * При ошибке вместо пустой очереди отдаём null и причину в findings.
     *
     * @return array{findings: array<string,string>, stage_queues: StageQueueReport|null, desktop_queue: DesktopQueueReport|null}
     */
    public function report(): array
    {
        $checks = [
            'stuck_screening' => fn (): array => $this->pipeline->stuckAnalyses(step: AnalysisStep::Screening, configKey: 'analysis_stuck_minutes', findingKey: 'stuck_screening'),
            'stuck_extraction' => fn (): array => $this->pipeline->stuckAnalyses(step: AnalysisStep::Extraction, configKey: 'checkpoint_stuck_minutes', findingKey: 'stuck_extraction'),
            'stuck_runs' => $this->pipeline->stuckRuns(...),
            'stuck_documents' => $this->pipeline->stuckDocuments(...),
            'unknown_spike' => $this->pipeline->unknownSpike(...),
            'unprocessable_spike' => $this->pipeline->unprocessableSpike(...),
            'estimate_mismatch_spike' => $this->pipeline->estimateMismatchSpike(...),
            'model_eol' => $this->pipeline->eolModels(...),
            'backlog' => $this->pipeline->backlogSpike(...),
            'failure_rate' => $this->pipeline->failureRateSpike(...),
            'no_completions' => $this->pipeline->noCompletions(...),
            'open_incidents' => $this->ledger->openIncidents(...),
            'blocked_work' => $this->ledger->blockedWork(...),
            'stale_outbox' => $this->ledger->staleOutbox(...),
            'stale_control_outbox' => $this->ledger->staleControlOutbox(...),
            'handler_holds' => $this->ledger->handlerHolds(...),
            'daemon_health' => $this->ledger->daemonHealth(...),
            'redis_memory' => $this->redisMemory->redisMemoryUsage(...),
            'ca_cert_expiring' => $this->caCertificates(...),
        ];

        $findings = [];
        foreach ($checks as $key => $check) {
            try {
                $findings = [...$findings, ...$check()];
            } catch (\Throwable $e) {
                $findings[$key] = self::checkFailure($key, $e);
            }
        }

        $stages = $desktop = null;
        try {
            $snapshot = $this->stageQueues->snapshot();
            $stages = $snapshot['queues'];
            $findings += $snapshot['findings'];
        } catch (\Throwable $e) {
            $findings['stage_queues'] = self::checkFailure('stage_queues', $e);
        }
        try {
            $desktop = $this->desktopQueues->inspect();
            $findings += $this->desktopQueues->findings($desktop);
        } catch (\Throwable $e) {
            $desktop = null;
            $findings['desktop_queue'] = self::checkFailure('desktop_queue', $e);
        }

        return ['findings' => $findings, 'stage_queues' => $stages, 'desktop_queue' => $desktop];
    }

    private static function checkFailure(string $key, \Throwable $exception): string
    {
        ProcessLog::daemonError('diagnostics', 'diagnostic_check_failed', $exception, ['check' => $key]);
        $safeMessage = Str::limit(SecretRedactor::text($exception->getMessage()), 160);

        return "Ошибка выполнения диагностической проверки ({$key}): ".$exception::class.' — '.$safeMessage;
    }

    /** @return array<string, string> */
    public function caCertificates(): array
    {
        $findings = [];

        foreach (array_keys(config()->array('platforms.definitions', [])) as $platformCode) {
            if (! is_string($platformCode) || $platformCode === '') {
                continue;
            }
            foreach ($this->certificates->inspect($platformCode) as $status) {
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
}
