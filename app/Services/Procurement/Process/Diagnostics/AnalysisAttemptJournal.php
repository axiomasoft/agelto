<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Telemetry\TelemetrySanitizer;
use Carbon\CarbonImmutable;

/**
 * Потокобезопасный (через flock) append-only журнал попыток анализа сметы (`journal.jsonl` + `summary.log`)
 * внутри песочницы `analysis_run_id`. Не бросает исключений в критический контур обработки при сбоях I/O.
 */
final class AnalysisAttemptJournal
{
    public const string JOURNAL_FILENAME = 'journal.jsonl';

    public const string SUMMARY_FILENAME = 'summary.log';

    private const string LOCK_FILENAME = '.journal.lock';

    private const int SUMMARY_MAX_CHARS = 1000;

    /** @var array<string, array<string, bool>> */
    private static array $recordedAttemptFailures = [];

    public function __construct(
        private readonly AnalysisDiagnosticsSandbox $sandbox = new AnalysisDiagnosticsSandbox,
        private readonly TelemetrySanitizer $sanitizer = new TelemetrySanitizer,
    ) {}

    public function sandbox(): AnalysisDiagnosticsSandbox
    {
        return $this->sandbox;
    }

    public function hasSandbox(string $analysisRunId): bool
    {
        try {
            return $this->sandbox->hasDirectory($analysisRunId);
        } catch (\Throwable) {
            return false;
        }
    }

    public function clearAttemptFailureFlag(string $analysisRunId, string $attemptId): void
    {
        try {
            $runId = $this->sandbox->normalizeRunId($analysisRunId);
            unset(self::$recordedAttemptFailures[$runId][$attemptId]);
        } catch (\Throwable) {
        }
    }

    public function hasRecordedFailure(string $analysisRunId, string $attemptId): bool
    {
        try {
            $runId = $this->sandbox->normalizeRunId($analysisRunId);
        } catch (\Throwable) {
            return false;
        }

        return self::$recordedAttemptFailures[$runId][$attemptId] ?? false;
    }

    /**
     * Записывает событие в `journal.jsonl` и `summary.log`. Возвращает относительный путь папки
     * (`diagnostics_rel_path`) либо null, если запись невозможна.
     */
    public function recordSafely(
        string $analysisRunId,
        string $workId,
        string $attemptId,
        string $outcome,
        ?string $stage = null,
        ?string $purpose = null,
        ?string $physicalCallId = null,
        ?string $remoteJobId = null,
        ?string $model = null,
        ?string $effort = null,
        ?string $provider = null,
        ?string $startedAt = null,
        ?string $finishedAt = null,
        ?string $errorCode = null,
        ?string $errorSummary = null,
        ?string $nextAction = null,
        ?int $failoverHop = null,
        ?string $event = null,
        ?\DateTimeInterface $occurredAt = null,
        ?string $preferredRelPath = null,
    ): ?string {
        try {
            return $this->record(
                analysisRunId: $analysisRunId,
                workId: $workId,
                attemptId: $attemptId,
                outcome: $outcome,
                stage: $stage,
                purpose: $purpose,
                physicalCallId: $physicalCallId,
                remoteJobId: $remoteJobId,
                model: $model,
                effort: $effort,
                provider: $provider,
                startedAt: $startedAt,
                finishedAt: $finishedAt,
                errorCode: $errorCode,
                errorSummary: $errorSummary,
                nextAction: $nextAction,
                failoverHop: $failoverHop,
                event: $event,
                occurredAt: $occurredAt,
                preferredRelPath: $preferredRelPath,
            );
        } catch (\Throwable $failure) {
            try {
                if (function_exists('app') && app()->bound('log')) {
                    ProcessLog::deliveryWarning('analysis_diagnostics_journal_failed', [
                        'analysis_run_id' => $analysisRunId,
                        'work_id' => $workId,
                        'outcome' => $outcome,
                        'exception' => $failure::class,
                    ]);
                }
            } catch (\Throwable) {
            }

            return null;
        }
    }

    public function record(
        string $analysisRunId,
        string $workId,
        string $attemptId,
        string $outcome,
        ?string $stage = null,
        ?string $purpose = null,
        ?string $physicalCallId = null,
        ?string $remoteJobId = null,
        ?string $model = null,
        ?string $effort = null,
        ?string $provider = null,
        ?string $startedAt = null,
        ?string $finishedAt = null,
        ?string $errorCode = null,
        ?string $errorSummary = null,
        ?string $nextAction = null,
        ?int $failoverHop = null,
        ?string $event = null,
        ?\DateTimeInterface $occurredAt = null,
        ?string $preferredRelPath = null,
    ): string {
        $runId = $this->sandbox->normalizeRunId($analysisRunId);
        $nowUtc = $occurredAt !== null
            ? CarbonImmutable::instance($occurredAt)->utc()
            : CarbonImmutable::now('UTC');
        $dir = $this->sandbox->ensureDirectory($runId, $preferredRelPath, $nowUtc);
        $absPath = $dir['abs_path'];
        $relPath = $dir['rel_path'];

        $lockPath = $absPath.'/'.self::LOCK_FILENAME;
        $lockHandle = @fopen($lockPath, 'c+b');
        if (! is_resource($lockHandle)) {
            throw new \RuntimeException('Unable to open diagnostics journal lock: '.$lockPath);
        }

        try {
            if (! flock($lockHandle, LOCK_EX)) {
                throw new \RuntimeException('Unable to lock diagnostics journal: '.$lockPath);
            }

            $journalPath = $absPath.'/'.self::JOURNAL_FILENAME;
            $summaryPath = $absPath.'/'.self::SUMMARY_FILENAME;
            $state = $this->inspectExistingJournal($journalPath);

            $callKey = self::nonEmpty($physicalCallId) !== null ? 'call:'.$physicalCallId : null;
            $attemptKey = 'attempt:'.$attemptId;
            $logicalKey = $callKey ?? $attemptKey;

            $existingAttemptNumber = $state['numbers'][$logicalKey] ?? null;
            $attemptNumber = $existingAttemptNumber ?? ($state['max_number'] + 1);

            $resolvedStartedAt = self::normalizeTimestamp($startedAt)
                ?? ($state['started_at'][$logicalKey] ?? null)
                ?? $nowUtc->toIso8601String();
            $resolvedFinishedAt = self::normalizeTimestamp($finishedAt);
            $resolvedRemoteJobId = self::nonEmpty($remoteJobId)
                ?? ($state['remote_job_id'][$logicalKey] ?? null);
            $resolvedModel = self::nonEmpty($model) ?? ($state['model'][$logicalKey] ?? null);
            $resolvedEffort = self::nonEmpty($effort) ?? ($state['effort'][$logicalKey] ?? null);
            $resolvedProvider = self::nonEmpty($provider) ?? ($state['provider'][$logicalKey] ?? null);
            $resolvedErrorCode = self::nonEmpty($errorCode);
            $resolvedSummary = $this->sanitizeSummary($errorSummary);
            $resolvedNextAction = self::nonEmpty($nextAction) ?? self::defaultNextAction($outcome, $resolvedErrorCode);
            $resolvedEvent = self::nonEmpty($event) ?? self::inferEvent($outcome);

            $dedupFingerprint = implode('|', [
                $logicalKey,
                $attemptId,
                $resolvedEvent,
                $outcome,
                $resolvedErrorCode ?? '',
                $resolvedRemoteJobId ?? '',
                $resolvedModel ?? '',
            ]);

            if ($state['last_fingerprint'] !== $dedupFingerprint) {
                $entry = [
                    'ts' => $nowUtc->toIso8601String(),
                    'event' => $resolvedEvent,
                    'analysis_run_id' => $runId,
                    'stage' => self::nonEmpty($stage),
                    'purpose' => self::nonEmpty($purpose),
                    'physical_call_id' => self::nonEmpty($physicalCallId),
                    'failover_hop' => $failoverHop,
                    'attempt_number' => $attemptNumber,
                    'work_id' => $workId,
                    'attempt_id' => $attemptId,
                    'remote_job_id' => $resolvedRemoteJobId,
                    'model' => $resolvedModel,
                    'effort' => $resolvedEffort,
                    'provider' => $resolvedProvider,
                    'started_at' => $resolvedStartedAt,
                    'finished_at' => $resolvedFinishedAt,
                    'outcome' => $outcome,
                    'error_code' => $resolvedErrorCode,
                    'error_summary' => $resolvedSummary,
                    'next_action' => $resolvedNextAction,
                ];

                $jsonLine = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
                $summaryLine = $this->formatSummaryLine($entry)."\n";

                $this->appendLine($journalPath, $jsonLine);
                $this->appendLine($summaryPath, $summaryLine);
                @touch($absPath, $nowUtc->getTimestamp());
            }

            if (! in_array($outcome, ['started', 'queued', 'waiting_remote_job', 'completed', 'succeeded'], true)) {
                self::$recordedAttemptFailures[$runId][$attemptId] = true;
            }
        } finally {
            @flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }

        $status = $this->resolveRunStateStatus($outcome);
        $this->sandbox->persistRunState($runId, $relPath, $status, $outcome, self::nonEmpty($errorCode));

        return $relPath;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function readEntries(string $analysisRunId): array
    {
        $dir = $this->sandbox->findRelativePathOnDisk($analysisRunId);
        if ($dir === null) {
            return [];
        }

        $journalPath = $this->sandbox->absoluteDirectory($dir).'/'.self::JOURNAL_FILENAME;
        if (! is_file($journalPath) || is_link($journalPath)) {
            return [];
        }

        $lines = @file($journalPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (! is_array($lines)) {
            return [];
        }

        $entries = [];
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            if (! is_array($decoded)) {
                continue;
            }

            $entry = [];
            foreach ($decoded as $key => $value) {
                if (! is_string($key)) {
                    continue 2;
                }
                $entry[$key] = $value;
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    public function readSummaryLines(string $analysisRunId): array
    {
        $dir = $this->sandbox->findRelativePathOnDisk($analysisRunId);
        if ($dir === null) {
            return [];
        }

        $summaryPath = $this->sandbox->absoluteDirectory($dir).'/'.self::SUMMARY_FILENAME;
        if (! is_file($summaryPath) || is_link($summaryPath)) {
            return [];
        }

        $lines = @file($summaryPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return is_array($lines) ? $lines : [];
    }

    public static function defaultNextAction(string $outcome, ?string $errorCode): ?string
    {
        if (in_array($outcome, ['started', 'queued', 'completed', 'succeeded'], true) && $errorCode === null) {
            return null;
        }

        $normalized = strtolower(trim($errorCode ?? ''));

        return match ($normalized) {
            'timeout', 'gateway_timeout', 'print_timeout' => 'Проверить статус задачи в AgentHub и при необходимости увеличить AGENTHUB_MAX_WAIT_SECONDS или уменьшить размер окна/слайса',
            'provider_result_unknown', 'recovery_ttl_expired', 'result_unavailable' => 'Проверить remote_job_id в AgentHub и очистить зависший unknown-резерв: php artisan llm:reservations:reconcile --dry-run',
            'provider_error', 'provider_error_review', 'provider_unavailable', 'remote_poll_unavailable', 'metadata_unavailable', 'terminal_receipt_unavailable' => 'Проверить логи AgentHub и доступность провайдера/аккаунта; сверить URL через php artisan llm:agenthub:sync-url --check',
            'ingest_invalid_input', 'agenthub_upload_input_rejected', 'validation_failed', 'invalid_request' => 'Проверить формат/целостность исходного файла и лимит AGENTHUB_MAX_UPLOAD_BYTES (AgentHub/модель отклонили вход)',
            'rate_limit', 'rate_limit_exceeded', 'too_many_requests', 'quota_exhausted', 'concurrent_job_limit', 'capacity_wait', 'pool_busy', 'route_unavailable', 'no_eligible_route', 'node_unavailable' => 'Проверить бюджеты Proxyma (php artisan ops:budget audit) и квоты AgentHub (php artisan llm:agenthub:sync)',
            'handler_hold' => 'Проверить prc_process_handler_holds и инциденты (php artisan process:diagnose), устранить причину и снять hold через process:control',
            'paused' => 'Проверить паузу в prc_control_scopes; возобновить через php artisan process:control resume ...',
            'billing_group_balance_exhausted', 'account_balance_exhausted', 'account_spend_limit_exceeded', 'provider_budget' => 'Проверить баланс и лимиты аккаунта/группы биллинга (llm_accounts / pxm_budgets); пополнить баланс или переключить маршрут',
            'ai_response_invalid', 'ungrounded_response', 'model_refusal', 'model_response_incomplete', 'semantic_review_required', 'unsupported_provider_outcome' => 'Проверить summary.log, приложенный reference-пакет и ответ модели; при необходимости повторить через process:control',
            'llm_all_routes_exhausted', 'no_route', 'max_failover_hops_reached', 'account_disabled', 'account_unavailable_remote', 'account_unavailable', 'target_disabled', 'target_unavailable_remote' => 'Проверить активные цели, флаги locally_enabled/is_available_remote и cooldown в llm_accounts / llm_execution_targets (php artisan llm:agenthub:sync)',
            'invalid_recipe_configuration', 'unsupported_parameter', 'agenthub_upload_access_denied' => 'Проверить pinned recipe, параметры model/effort и права доступа к AgentHub',
            default => in_array($outcome, ['failed', 'blocked', 'unknown'], true)
                ? 'Изучить journal.jsonl/summary.log и цепочку через php artisan process:diagnose --work-id=<work_id>'
                : null,
        };
    }

    public static function resetMemoryState(): void
    {
        self::$recordedAttemptFailures = [];
    }

    /**
     * @return array{
     *   max_number: int,
     *   numbers: array<string, int>,
     *   started_at: array<string, string>,
     *   remote_job_id: array<string, string>,
     *   model: array<string, string>,
     *   effort: array<string, string>,
     *   provider: array<string, string>,
     *   last_fingerprint: ?string,
     * }
     */
    private function inspectExistingJournal(string $journalPath): array
    {
        $result = [
            'max_number' => 0,
            'numbers' => [],
            'started_at' => [],
            'remote_job_id' => [],
            'model' => [],
            'effort' => [],
            'provider' => [],
            'last_fingerprint' => null,
        ];

        if (! is_file($journalPath) || is_link($journalPath)) {
            return $result;
        }

        $handle = @fopen($journalPath, 'rb');
        if (! is_resource($handle)) {
            return $result;
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }
                $row = json_decode($trimmed, true);
                if (! is_array($row)) {
                    continue;
                }
                $num = is_int($row['attempt_number'] ?? null) ? $row['attempt_number'] : 0;
                if ($num > $result['max_number']) {
                    $result['max_number'] = $num;
                }

                $physicalCallId = self::nonEmpty($row['physical_call_id'] ?? null);
                $attemptId = self::nonEmpty($row['attempt_id'] ?? null);
                $callKey = $physicalCallId !== null ? 'call:'.$physicalCallId : null;
                $attemptKey = $attemptId !== null ? 'attempt:'.$attemptId : null;
                $logicalKey = $callKey ?? $attemptKey;

                if ($logicalKey !== null) {
                    if ($num > 0 && ! isset($result['numbers'][$logicalKey])) {
                        $result['numbers'][$logicalKey] = $num;
                    }
                    foreach (['started_at', 'remote_job_id', 'model', 'effort', 'provider'] as $field) {
                        $val = self::nonEmpty($row[$field] ?? null);
                        if ($val !== null) {
                            $result[$field][$logicalKey] ??= $val;
                        }
                    }
                }

                if ($logicalKey !== null && $attemptId !== null) {
                    $result['last_fingerprint'] = implode('|', [
                        $logicalKey,
                        $attemptId,
                        self::nonEmpty($row['event'] ?? null) ?? '',
                        self::nonEmpty($row['outcome'] ?? null) ?? '',
                        self::nonEmpty($row['error_code'] ?? null) ?? '',
                        self::nonEmpty($row['remote_job_id'] ?? null) ?? '',
                        self::nonEmpty($row['model'] ?? null) ?? '',
                    ]);
                }
            }
        } finally {
            fclose($handle);
        }

        return $result;
    }

    /**
     * @param  array{
     *     ts: string, attempt_number: int, stage: ?string, purpose: ?string,
     *     outcome: string, model: ?string, effort: ?string, provider: ?string,
     *     work_id: string, attempt_id: string, remote_job_id: ?string,
     *     started_at: ?string, finished_at: ?string, error_code: ?string,
     *     error_summary: ?string, next_action: ?string, ...
     * }  $entry
     */
    private function formatSummaryLine(array $entry): string
    {
        $parts = [
            '['.$entry['ts'].']',
            '#'.(string) $entry['attempt_number'],
        ];

        $stageLabel = $entry['stage'] ?? null;
        $purposeLabel = $entry['purpose'] ?? null;
        if (is_string($stageLabel) || is_string($purposeLabel)) {
            $parts[] = '['.implode('/', array_values(array_filter([$stageLabel, $purposeLabel], 'is_string'))).']';
        }

        $parts[] = 'outcome='.$entry['outcome'];
        $parts[] = 'model='.($entry['model'] ?? '—');
        $parts[] = 'effort='.($entry['effort'] ?? '—');
        $parts[] = 'provider='.($entry['provider'] ?? '—');
        $parts[] = 'work='.$entry['work_id'];
        $parts[] = 'attempt='.$entry['attempt_id'];
        $parts[] = 'job='.($entry['remote_job_id'] ?? '—');

        if (is_string($entry['started_at'] ?? null)) {
            $parts[] = 'started_at='.$entry['started_at'];
        }
        if (is_string($entry['finished_at'] ?? null)) {
            $parts[] = 'finished_at='.$entry['finished_at'];
        }
        if (is_string($entry['error_code'] ?? null)) {
            $parts[] = 'error_code='.$entry['error_code'];
        }
        if (is_string($entry['error_summary'] ?? null)) {
            $parts[] = 'summary='.json_encode($entry['error_summary'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (is_string($entry['next_action'] ?? null)) {
            $parts[] = 'next_action='.json_encode($entry['next_action'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return implode(' ', $parts);
    }

    private function appendLine(string $path, string $line): void
    {
        $handle = @fopen($path, 'ab');
        if (! is_resource($handle)) {
            throw new \RuntimeException('Unable to open diagnostics file for append: '.$path);
        }

        try {
            $length = strlen($line);
            $written = 0;
            while ($written < $length) {
                $chunk = fwrite($handle, substr($line, $written));
                if ($chunk === false || $chunk === 0) {
                    throw new \RuntimeException('Failed writing diagnostics file: '.$path);
                }
                $written += $chunk;
            }
            fflush($handle);
        } finally {
            fclose($handle);
        }
    }

    private function sanitizeSummary(?string $summary): ?string
    {
        $clean = self::nonEmpty($summary);
        if ($clean === null) {
            return null;
        }

        $collapsed = preg_replace('/[\r\n\t]+/', ' ', $clean) ?? $clean;
        $sanitized = $this->sanitizer->text(trim($collapsed));

        if (mb_strlen($sanitized) > self::SUMMARY_MAX_CHARS) {
            return mb_substr($sanitized, 0, self::SUMMARY_MAX_CHARS).'…[truncated]';
        }

        return $sanitized;
    }

    private function resolveRunStateStatus(string $outcome): string
    {
        return match ($outcome) {
            'failed', 'blocked', 'unknown' => 'failed_retained',
            'succeeded', 'completed' => 'completed',
            default => 'active',
        };
    }

    private static function inferEvent(string $outcome): string
    {
        return match ($outcome) {
            'started' => 'attempt_started',
            'queued', 'waiting_remote_job' => 'remote_submitted',
            'completed', 'succeeded' => 'attempt_completed',
            'failover_retry' => 'failover_scheduled',
            default => 'attempt_failed',
        };
    }

    private static function normalizeTimestamp(?string $value): ?string
    {
        $trimmed = self::nonEmpty($value);
        if ($trimmed === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($trimmed)->utc()->toIso8601String();
        } catch (\Throwable) {
            return $trimmed;
        }
    }

    private static function nonEmpty(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
