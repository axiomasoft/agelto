<?php

declare(strict_types=1);

use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\Handlers\Diagnostics;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use App\Services\Procurement\Process\Diagnostics\AnalysisDiagnosticsSandbox;
use App\Services\Procurement\Process\Diagnostics\WorkChainDiagnostics;
use Carbon\CarbonImmutable;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    AnalysisAttemptJournal::resetMemoryState();
    (new AnalysisDiagnosticsSandbox)->discardPendingCleanups();
});

test('config llm.analysis_runtime использует ANALYSIS_RUNTIME_DIR и ANALYSIS_RUNTIME_RETENTION_DAYS по умолчанию', function (): void {
    expect(config('llm.analysis_runtime.dir'))->toBe('analysis-runtime')
        ->and(config('llm.analysis_runtime.retention_days'))->toBe(30);

    $sandbox = new AnalysisDiagnosticsSandbox;
    expect($sandbox->retentionDays())->toBe(30);

    config()->set('llm.analysis_runtime.dir', 'custom-runtime');
    config()->set('llm.analysis_runtime.retention_days', 14);

    expect($sandbox->rootDirectory())->toEndWith('/custom-runtime')
        ->and($sandbox->retentionDays())->toBe(14);
});

test('AnalysisDiagnosticsSandbox детерминированно строит <YYYY-MM>/<analysis_run_id>, защищается от traversal и находит папку без БД на границе месяцев', function (): void {
    config()->set('llm.analysis_runtime.dir', 'sandbox-determinism');
    $sandbox = new AnalysisDiagnosticsSandbox;
    $journal = new AnalysisAttemptJournal($sandbox);

    $runId = 'AAAAAAAA-1111-4111-8111-111111111111';
    $normalized = 'aaaaaaaa-1111-4111-8111-111111111111';

    $november = CarbonImmutable::parse('2026-11-30T23:59:50Z');
    $rel1 = $journal->record(
        analysisRunId: $runId,
        workId: '11111111-2222-4333-8444-555555555555',
        attemptId: '22222222-3333-4444-8555-666666666666',
        outcome: 'started',
        model: 'claude-opus-4-6',
        provider: 'agenthub/claude',
        occurredAt: $november,
    );

    expect($rel1)->toBe('2026-11/'.$normalized)
        ->and($sandbox->findRelativePathOnDisk($runId))->toBe('2026-11/'.$normalized)
        ->and($sandbox->isValidRelativePath('../escape', $runId))->toBeFalse()
        ->and($sandbox->isValidRelativePath('2026-11/'.$normalized, $runId))->toBeTrue();

    expect(fn () => $sandbox->absoluteDirectory('../'.$normalized))->toThrow(InvalidArgumentException::class);

    // Запись 1 декабря без БД и без preferredRelPath должна попасть в ту же папку 2026-11/<run_id>.
    $december = CarbonImmutable::parse('2026-12-01T00:02:00Z');
    $rel2 = $journal->record(
        analysisRunId: $runId,
        workId: '11111111-2222-4333-8444-555555555555',
        attemptId: '22222222-3333-4444-8555-666666666666',
        outcome: 'blocked',
        errorCode: 'provider_error',
        errorSummary: 'Upstream returned 502',
        occurredAt: $december,
    );

    expect($rel2)->toBe('2026-11/'.$normalized)
        ->and(is_dir($sandbox->absoluteDirectory('2026-12/'.$normalized)))->toBeFalse();

    $entries = file($sandbox->absoluteDirectory($rel1).'/journal.jsonl');
    expect($entries)->toHaveCount(2);
});

test('AnalysisAttemptJournal дозаписывает все обязательные поля и failover нескольких моделей в одну папку запуска', function (): void {
    config()->set('llm.analysis_runtime.dir', 'sandbox-failover');
    $sandbox = new AnalysisDiagnosticsSandbox;
    $journal = new AnalysisAttemptJournal($sandbox);

    $runId = 'bbbbbbbb-1111-4111-8111-222222222222';
    $workId = 'cccccccc-1111-4111-8111-333333333333';
    $attemptId = 'dddddddd-1111-4111-8111-444444444444';
    $call1 = 'eeeeeeee-1111-4111-8111-555555555555';
    $call2 = 'ffffffff-1111-4111-8111-666666666666';
    $job1 = '12121212-1111-4111-8111-777777777777';
    $job2 = '34343434-1111-4111-8111-888888888888';

    $t0 = CarbonImmutable::parse('2026-12-16T10:00:00Z');
    $t1 = CarbonImmutable::parse('2026-12-16T10:00:05Z');
    $t2 = CarbonImmutable::parse('2026-12-16T10:01:10Z');
    $t3 = CarbonImmutable::parse('2026-12-16T10:01:15Z');
    $t4 = CarbonImmutable::parse('2026-12-16T10:02:30Z');

    // Попытка #1: модель A (claude-opus-4-6) стартует, получает job_id, падает и уходит в failover.
    $relative = $journal->record(
        analysisRunId: $runId,
        workId: $workId,
        attemptId: $attemptId,
        outcome: 'started',
        stage: 'extraction',
        purpose: 'rows',
        physicalCallId: $call1,
        model: 'claude-opus-4-6',
        effort: 'high',
        provider: 'agenthub/claude',
        startedAt: $t0->toIso8601String(),
        failoverHop: 0,
        occurredAt: $t0,
    );

    $journal->record(
        analysisRunId: $runId,
        workId: $workId,
        attemptId: $attemptId,
        outcome: 'queued',
        stage: 'extraction',
        purpose: 'rows',
        physicalCallId: $call1,
        remoteJobId: $job1,
        model: 'claude-opus-4-6',
        effort: 'high',
        provider: 'agenthub/claude',
        failoverHop: 0,
        occurredAt: $t1,
    );

    $journal->record(
        analysisRunId: $runId,
        workId: $workId,
        attemptId: $attemptId,
        outcome: 'failover_retry',
        stage: 'extraction',
        purpose: 'rows',
        physicalCallId: $call1,
        model: 'claude-opus-4-6',
        effort: 'high',
        provider: 'agenthub/claude',
        finishedAt: $t2->toIso8601String(),
        errorCode: 'provider_error',
        errorSummary: 'Failure at https://user:secret-token@hub.internal/jobs?token=abc HTTP 502',
        nextAction: 'Failover hop 1: переключение на gpt-5.4 (effort=high) [agenthub/codex]',
        failoverHop: 0,
        occurredAt: $t2,
    );

    // Попытка #2 (даже в рамках того же attempt_id при немедленном повторе): новый physical_call_id => attempt_number=2!
    $journal->record(
        analysisRunId: $runId,
        workId: $workId,
        attemptId: $attemptId,
        outcome: 'started',
        stage: 'extraction',
        purpose: 'rows',
        physicalCallId: $call2,
        model: 'gpt-5.4',
        effort: 'high',
        provider: 'agenthub/codex',
        startedAt: $t3->toIso8601String(),
        failoverHop: 1,
        occurredAt: $t3,
    );

    $journal->record(
        analysisRunId: $runId,
        workId: $workId,
        attemptId: $attemptId,
        outcome: 'completed',
        stage: 'extraction',
        purpose: 'rows',
        physicalCallId: $call2,
        remoteJobId: $job2,
        model: 'gpt-5.4',
        effort: 'high',
        provider: 'agenthub/codex',
        finishedAt: $t4->toIso8601String(),
        failoverHop: 1,
        occurredAt: $t4,
    );

    // Дублирующее финальное событие с тем же отпечатком дедуплицируется.
    $journal->record(
        analysisRunId: $runId,
        workId: $workId,
        attemptId: $attemptId,
        outcome: 'completed',
        stage: 'extraction',
        purpose: 'rows',
        physicalCallId: $call2,
        remoteJobId: $job2,
        model: 'gpt-5.4',
        effort: 'high',
        provider: 'agenthub/codex',
        finishedAt: $t4->toIso8601String(),
        failoverHop: 1,
        occurredAt: $t4,
    );

    $directory = $sandbox->absoluteDirectory($relative);
    $lines = file($directory.'/journal.jsonl') ?: throw new RuntimeException('Missing journal entries');
    $entries = array_map(static function (string $line): array {
        $entry = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

        return is_array($entry) ? $entry : throw new UnexpectedValueException('Expected a journal entry');
    }, $lines);
    expect($entries)->toHaveCount(5);

    $requiredKeys = [
        'attempt_number',
        'work_id',
        'attempt_id',
        'remote_job_id',
        'model',
        'effort',
        'provider',
        'started_at',
        'finished_at',
        'outcome',
        'error_code',
        'error_summary',
        'next_action',
    ];
    foreach ($entries as $entry) {
        foreach ($requiredKeys as $key) {
            expect(array_key_exists($key, $entry))->toBeTrue();
        }
    }

    expect($entries[0]['attempt_number'])->toBe(1)
        ->and($entries[1]['attempt_number'])->toBe(1)
        ->and($entries[1]['remote_job_id'])->toBe($job1)
        ->and($entries[2]['attempt_number'])->toBe(1)
        ->and($entries[2]['remote_job_id'])->toBe($job1)
        ->and($entries[2]['started_at'])->toBe($t0->toIso8601String())
        ->and($entries[2]['finished_at'])->toBe($t2->toIso8601String())
        ->and($entries[2]['outcome'])->toBe('failover_retry')
        ->and($entries[2]['error_code'])->toBe('provider_error')
        ->and($entries[2]['error_summary'])->not->toContain('secret-token')
        ->and($entries[2]['next_action'])->toContain('gpt-5.4')
        ->and($entries[3]['attempt_number'])->toBe(2)
        ->and($entries[3]['remote_job_id'])->toBeNull()
        ->and($entries[3]['model'])->toBe('gpt-5.4')
        ->and($entries[3]['failover_hop'])->toBe(1)
        ->and($entries[4]['attempt_number'])->toBe(2)
        ->and($entries[4]['remote_job_id'])->toBe($job2)
        ->and($entries[4]['started_at'])->toBe($t3->toIso8601String())
        ->and($entries[4]['finished_at'])->toBe($t4->toIso8601String())
        ->and($entries[4]['outcome'])->toBe('completed');

    $summaryLines = file($directory.'/summary.log', FILE_IGNORE_NEW_LINES) ?: throw new RuntimeException('Missing summary');
    expect($summaryLines)->toHaveCount(5)
        ->and($summaryLines[2])->toContain('#1')
        ->and($summaryLines[2])->toContain('claude-opus-4-6')
        ->and($summaryLines[2])->toContain('error_code=provider_error')
        ->and($summaryLines[4])->toContain('#2')
        ->and($summaryLines[4])->toContain('gpt-5.4')
        ->and($summaryLines[4])->toContain('job='.$job2);
});

test('журнал пропускает повреждённую строку и подавляет только соседний повтор A → B → A → A', function (): void {
    config()->set('llm.analysis_runtime.dir', 'sandbox-interleaved');
    $sandbox = new AnalysisDiagnosticsSandbox;
    $at = CarbonImmutable::parse('2026-12-16T10:00:00Z');
    $record = static fn (string $call): string => (new AnalysisAttemptJournal($sandbox))->record(
        'bbbbbbbb-1111-4111-8111-333333333333', 'work', 'attempt', 'queued',
        physicalCallId: $call, remoteJobId: ' job ', model: ' model ', occurredAt: $at,
    );

    $directory = $sandbox->absoluteDirectory($record('A'));
    $journal = $directory.'/journal.jsonl';
    $summary = $directory.'/summary.log';
    $first = file_get_contents($journal);
    $firstSummary = file_get_contents($summary);
    $record('B');
    $both = file_get_contents($journal);
    $bothSummary = file_get_contents($summary);
    expect(file($journal))->toHaveCount(2)
        ->and(file($summary))->toHaveCount(2);
    $record('A');
    file_put_contents($journal, "{broken\n", FILE_APPEND);
    AnalysisAttemptJournal::resetMemoryState();
    $record('A');

    expect(file_get_contents($journal))->toBe($both.$first."{broken\n")
        ->and(file_get_contents($summary))->toBe($bothSummary.$firstSummary);
});

test('при успехе диагностическая папка удаляется сразу после коммита а при ошибке сохраняется', function (): void {
    config()->set('llm.analysis_runtime.dir', 'sandbox-lifecycle');
    $sandbox = new AnalysisDiagnosticsSandbox;
    $journal = new AnalysisAttemptJournal($sandbox);

    $successRunId = '11111111-aaaa-4111-8111-111111111111';
    $failedRunId = '22222222-bbbb-4111-8111-222222222222';
    $now = CarbonImmutable::parse('2026-12-16T12:00:00Z');

    $journal->record(
        analysisRunId: $successRunId,
        workId: '11111111-2222-4333-8444-111111111111',
        attemptId: 'aaaaaaaa-2222-4333-8444-111111111111',
        outcome: 'completed',
        model: 'gpt-5.4',
        provider: 'agenthub/codex',
        occurredAt: $now,
    );

    $failedPath = $journal->record(
        analysisRunId: $failedRunId,
        workId: '11111111-2222-4333-8444-222222222222',
        attemptId: 'bbbbbbbb-2222-4333-8444-222222222222',
        outcome: 'blocked',
        model: 'claude-opus-4-6',
        provider: 'agenthub/claude',
        errorCode: 'ingest_invalid_input',
        errorSummary: 'PDF exceeds upload limit or corrupted header',
        occurredAt: $now,
    );

    expect($sandbox->hasDirectory($successRunId))->toBeTrue()
        ->and($sandbox->hasDirectory($failedRunId))->toBeTrue();

    $sandbox->scheduleCleanupAfterCommit($successRunId);

    // Если была активная транзакция в testing, отмена flush не удаляет папку; при успехе (flush или вне tx) удаляется.
    expect($sandbox->hasDirectory($successRunId))->toBeFalse()
        ->and($sandbox->hasDirectory($failedRunId))->toBeTrue()
        ->and(file($sandbox->absoluteDirectory($failedPath).'/journal.jsonl'))->toHaveCount(1);
});

test('purgeExpired удаляет диагностические папки старше 30 дней и сохраняет более свежие', function (): void {
    config()->set('llm.analysis_runtime.dir', 'sandbox-retention');
    config()->set('llm.analysis_runtime.retention_days', 30);

    $sandbox = new AnalysisDiagnosticsSandbox;
    $journal = new AnalysisAttemptJournal($sandbox);

    $now = CarbonImmutable::parse('2026-12-10T12:00:00Z');
    $expiredAt = $now->subDays(31); // 2026-11-09 (месяц 2026-11 — должен удалиться полностью)
    $freshSameMonthAt = $now->subDays(29); // 2026-11-11 vs
    $freshNextMonthAt = $now->subDays(5); // 2026-12-05 (месяц 2026-12)

    $expiredRunId = '99999999-1111-4111-8111-111111111111';
    $freshSameDayRunId = '77777777-1111-4111-8111-333333333333';
    $freshRunId = '88888888-1111-4111-8111-222222222222';

    $expiredRel = $journal->record(
        analysisRunId: $expiredRunId,
        workId: '11111111-1111-4111-8111-111111111111',
        attemptId: '22222222-1111-4111-8111-111111111111',
        outcome: 'failed',
        errorCode: 'provider_error',
        occurredAt: $expiredAt,
    );

    $freshSameDayRel = $journal->record(
        analysisRunId: $freshSameDayRunId,
        workId: '33333333-1111-4111-8111-222222222222',
        attemptId: '44444444-1111-4111-8111-222222222222',
        outcome: 'blocked',
        errorCode: 'provider_error',
        occurredAt: $now->subDays(45), // тоже 2026-10 — отдельный просроченный месяц
    );

    $freshRel = $journal->record(
        analysisRunId: $freshRunId,
        workId: '33333333-1111-4111-8111-111111111111',
        attemptId: '44444444-1111-4111-8111-111111111111',
        outcome: 'unknown',
        errorCode: 'provider_result_unknown',
        occurredAt: $freshNextMonthAt,
    );

    $expiredAbs = $sandbox->absoluteDirectory($expiredRel);
    $freshSameDayAbs = $sandbox->absoluteDirectory($freshSameDayRel);
    $freshAbs = $sandbox->absoluteDirectory($freshRel);
    // Устанавливаем $freshSameDayRel возраст 29 дней (не просрочен), хотя создан в другом прогоне: проверим границу <=30d vs >30d.
    @touch($expiredAbs, $expiredAt->getTimestamp());
    @touch($freshSameDayAbs, $freshSameMonthAt->getTimestamp());
    @touch($freshAbs, $freshNextMonthAt->getTimestamp());

    $deleted = $sandbox->purgeExpired(nowUnix: $now->getTimestamp());

    expect($deleted)->toBe(1)
        ->and($sandbox->hasDirectory($expiredRunId))->toBeFalse()
        ->and(is_dir(dirname($expiredAbs)))->toBeFalse()
        ->and($sandbox->hasDirectory($freshSameDayRunId))->toBeTrue()
        ->and($sandbox->hasDirectory($freshRunId))->toBeTrue()
        ->and(is_file($freshAbs.'/'.AnalysisAttemptJournal::JOURNAL_FILENAME))->toBeTrue()
        ->and(is_file($freshAbs.'/'.AnalysisAttemptJournal::SUMMARY_FILENAME))->toBeTrue();
});

test('AnalysisDiagnosticsSandbox отказывается писать в symlink', function (): void {
    config()->set('llm.analysis_runtime.dir', 'sandbox-symlink');
    $sandbox = new AnalysisDiagnosticsSandbox;
    $root = $sandbox->rootDirectory();
    if (! is_dir($root)) {
        mkdir($root, 0755, true);
    }

    $outsideDir = sys_get_temp_dir().'/agelto-symlink-target-'.getmypid();
    @mkdir($outsideDir, 0755, true);
    $runId = 'aaaaaaaa-9999-4111-8111-999999999999';
    $monthDir = $root.'/2026-12';
    @mkdir($monthDir, 0755, true);
    $symlinkPath = $monthDir.'/'.$runId;
    @symlink($outsideDir, $symlinkPath);

    try {
        expect(fn () => $sandbox->ensureDirectory($runId, '2026-12/'.$runId))
            ->toThrow(RuntimeException::class, 'symlink');
        expect($sandbox->hasDirectory($runId))->toBeFalse();
    } finally {
        @unlink($symlinkPath);
        @rmdir($outsideDir);
    }
});

test('AnalysisSendPolicy::describeFailure и defaultNextAction дают точные диагностические подсказки по ключевым отказам', function (): void {
    $hold = AnalysisSendPolicy::describeFailure(new AnalysisSendDenied(new SendClaimResult(transport: null, denial: ProviderSendDenial::HandlerHold)));
    $rateLimit = AnalysisSendPolicy::describeFailure(new AnalysisSendDenied(new SendClaimResult(transport: null, denial: ProviderSendDenial::RateLimit)));
    $netHold = AnalysisSendPolicy::describeFailure(new OutboundUnavailable(new TransportBlocked(NetworkBlockedReason::ConfigurationHold)));
    $unknown = AnalysisSendPolicy::describeFailure(new OperationDenied('provider_result_unknown'));

    expect($hold['outcome'])->toBe('blocked')
        ->and($hold['error_code'])->toBe('handler_hold')
        ->and($rateLimit['outcome'])->toBe('deferred')
        ->and($rateLimit['error_code'])->toBe('rate_limit')
        ->and($netHold['outcome'])->toBe('blocked')
        ->and($netHold['error_code'])->toBe('handler_hold')
        ->and($unknown['outcome'])->toBe('unknown')
        ->and($unknown['error_code'])->toBe('provider_result_unknown');

    expect(AnalysisAttemptJournal::defaultNextAction('unknown', 'timeout'))->toContain('AGENTHUB_MAX_WAIT_SECONDS')
        ->and(AnalysisAttemptJournal::defaultNextAction('unknown', 'provider_result_unknown'))->toContain('llm:reservations:reconcile')
        ->and(AnalysisAttemptJournal::defaultNextAction('failed', 'provider_error'))->toContain('llm:agenthub:sync-url')
        ->and(AnalysisAttemptJournal::defaultNextAction('blocked', 'ingest_invalid_input'))->toContain('AGENTHUB_MAX_UPLOAD_BYTES')
        ->and(AnalysisAttemptJournal::defaultNextAction('deferred', 'rate_limit'))->toContain('ops:budget audit')
        ->and(AnalysisAttemptJournal::defaultNextAction('blocked', 'handler_hold'))->toContain('process:control');
});

test('pending testing cleanups удаляются только при flush и сохраняются при discard и сбоях записи', function (): void {
    config()->set('llm.analysis_runtime.dir', 'sandbox-tx-flush');
    $sandbox = new AnalysisDiagnosticsSandbox;
    $journal = new AnalysisAttemptJournal($sandbox);

    $runId = 'abababab-1111-4111-8111-111111111111';
    $journal->recordSafely(
        analysisRunId: $runId,
        workId: '11111111-2222-4333-8444-111111111111',
        attemptId: 'aaaaaaaa-2222-4333-8444-111111111111',
        outcome: 'completed',
    );
    expect($sandbox->hasDirectory($runId))->toBeTrue();

    // Имитация отката: очередь testing-очистки очищена, папка на диске остаётся.
    $refProp = (new ReflectionClass(AnalysisDiagnosticsSandbox::class))->getProperty('pendingTestingCleanups');
    $refProp->setValue(null, [$runId => true]);
    $sandbox->discardPendingCleanups();
    $sandbox->flushTestingPendingCleanups();
    expect($sandbox->hasDirectory($runId))->toBeTrue();

    // Имитация успешного коммита: flush удаляет папку.
    $refProp->setValue(null, [$runId => true]);
    $sandbox->flushTestingPendingCleanups();
    expect($sandbox->hasDirectory($runId))->toBeFalse();

    // Невалидный UUID в recordSafely не роняет конвейер.
    expect($journal->recordSafely('not-a-uuid', 'w', 'a', 'failed'))->toBeNull();
});

test('Обработчик очистки и WorkChainDiagnostics работают с папками и diagnostics_rel_path', function (): void {
    config()->set('llm.analysis_runtime.dir', 'sandbox-command-integration');
    config()->set('llm.analysis_runtime.retention_days', 30);

    $sandbox = new AnalysisDiagnosticsSandbox;
    $journal = new AnalysisAttemptJournal($sandbox);

    $now = CarbonImmutable::now('UTC');
    $oldRunId = 'cdcdcdcd-1111-4111-8111-111111111111';
    $recentRunId = 'efefefef-1111-4111-8111-222222222222';

    $oldRel = $journal->record(
        analysisRunId: $oldRunId,
        workId: '11111111-1111-4111-8111-111111111111',
        attemptId: '22222222-1111-4111-8111-111111111111',
        outcome: 'failed',
        occurredAt: $now->subDays(31),
    );
    $recentRel = $journal->record(
        analysisRunId: $recentRunId,
        workId: '33333333-1111-4111-8111-111111111111',
        attemptId: '44444444-1111-4111-8111-111111111111',
        outcome: 'blocked',
        occurredAt: $now->subDays(5),
    );
    @touch($sandbox->absoluteDirectory($oldRel), $now->subDays(31)->getTimestamp());
    @touch($sandbox->absoluteDirectory($recentRel), $now->subDays(5)->getTimestamp());

    $handler = new Diagnostics($sandbox, app(PipelineRunStateRepository::class));
    $manager = DB::getFacadeRoot();
    DB::partialMock()->shouldReceive('selectOne')->with(Mockery::type('string'), [$oldRunId])
        ->times(3)->andReturn((object) ['protected' => true], null, null);
    try {
        expect($handler->run(new CleanupContext($now, 720, 100, false))->deleted)->toBe(0)
            ->and($handler->run(new CleanupContext($now, 720, 100, true))->eligible)->toBe(1)
            ->and($sandbox->hasDirectory($oldRunId))->toBeTrue();
        $pruned = $handler->run(new CleanupContext($now, 720, 100, false))->deleted;
    } finally {
        DB::swap($manager);
    }

    expect($pruned)->toBe(1)
        ->and($sandbox->hasDirectory($oldRunId))->toBeFalse()
        ->and($sandbox->hasDirectory($recentRunId))->toBeTrue();

    $diagnostics = new WorkChainDiagnostics;
    $sanitize = new ReflectionMethod(WorkChainDiagnostics::class, 'sanitizeFailureContext');
    $sanitized = $sanitize->invoke($diagnostics, json_encode([
        'analysis_run_id' => $recentRunId,
        'diagnostics_rel_path' => $recentRel,
        'error_code' => 'provider_error',
        'prompt' => 'RAW_SECRET_PROMPT',
    ], JSON_THROW_ON_ERROR));

    expect($sanitized)->toBeArray()
        ->and($sanitized['analysis_run_id'] ?? null)->toBe($recentRunId)
        ->and($sanitized['diagnostics_rel_path'] ?? null)->toBe($recentRel)
        ->and($sanitized)->not->toHaveKey('prompt');
});
