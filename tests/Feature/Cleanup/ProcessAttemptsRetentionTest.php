<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Cleanup\AttemptsRetentionRepository;
use App\Repositories\Procurement\Process\Diagnostics\QuarantineReadRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Cleanup\CleanupBudget;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\Handlers\Operational\ProcessAttemptsRetention;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\NetworkFixtures;

function setWorkStateDirect(
    WorkId $work,
    string $state,
    ?string $reasonCode = null,
    ?string $quarantineTier = null,
    ?string $quarantinedAt = null,
    ?string $lastErrorCode = null,
    ?string $lastFailureAttemptId = null,
): void {
    DB::update(
        "UPDATE prc_process_work
         SET state = ?,
             reason_code = ?,
             owner_token = NULL,
             lease_until = NULL,
             dispatch_claim_until = NULL,
             due_at = CASE WHEN ? = 'deferred' THEN clock_timestamp() + interval '1 hour' ELSE NULL END,
             quarantine_tier = ?,
             quarantined_at = ?::timestamptz,
             last_error_code = ?,
             last_failure_attempt_id = ?
         WHERE id = ?",
        [
            $state,
            $reasonCode,
            $state,
            $quarantineTier,
            $quarantinedAt,
            $lastErrorCode,
            $lastFailureAttemptId,
            $work->value->value,
        ],
    );
}

/**
 * @param  array{
 *     id?: string,
 *     handler_version?: string,
 *     fault_signature?: string|null,
 *     failure_class?: string|null,
 *     error_code?: string|null,
 *     error_summary?: string|null,
 *     peak_memory_bytes?: int|null,
 *     failure_context?: array<string, mixed>|null
 * }  $overrides
 */
function insertAttemptRow(
    WorkId $work,
    int $generation,
    string $startedAt,
    ?string $finishedAt,
    ?string $terminalKind,
    array $overrides = [],
): string {
    $id = $overrides['id'] ?? (string) Str::uuid();
    $faultSigHex = isset($overrides['fault_signature']) ? hash('sha256', $overrides['fault_signature']) : null;
    $context = $overrides['failure_context'] ?? null;

    DB::insert(
        "INSERT INTO prc_process_attempts (
            id, work_id, generation, owner_token_fingerprint, handler_version,
            fault_signature, started_at, finished_at, terminal_kind, worker_host, worker_pid,
            failure_class, error_code, error_summary, peak_memory_bytes,
            failure_context, failure_context_schema_version
        ) VALUES (
            ?, ?, ?, decode(?, 'hex'), ?,
            CASE WHEN ?::text IS NULL THEN NULL ELSE decode(?, 'hex') END,
            ?::timestamptz, ?::timestamptz, ?, 'test-host', 42,
            ?, ?, ?, ?,
            ?::jsonb, ?
        )",
        [
            $id,
            $work->value->value,
            $generation,
            hash('sha256', 'tok:'.$id),
            $overrides['handler_version'] ?? 'fixture-listing/1',
            $faultSigHex,
            $faultSigHex,
            $startedAt,
            $finishedAt,
            $terminalKind,
            $overrides['failure_class'] ?? null,
            $overrides['error_code'] ?? null,
            $overrides['error_summary'] ?? null,
            $overrides['peak_memory_bytes'] ?? null,
            $context !== null ? json_encode($context, JSON_THROW_ON_ERROR) : null,
            $context !== null ? 1 : null,
        ],
    );

    return $id;
}

test('глобальный fencing UNIQUE(work_id, generation) сохраняется через границу месяца', function (): void {
    $work = ExecutionFixtures::listingWork();

    insertAttemptRow($work, 1, '2026-10-31T23:59:59Z', '2026-11-01T00:00:05Z', 'succeeded');

    // Тот же (work_id, generation) в следующем месяце должен быть отклонён PG 23505.
    $caught = null;
    try {
        DB::transaction(static function () use ($work): void {
            insertAttemptRow($work, 1, '2026-11-01T00:01:00Z', '2026-11-01T00:02:00Z', 'succeeded');
        });
    } catch (QueryException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull()
        ->and($caught?->getCode())->toBe('23505');

    // Другое поколение в другом месяце допустимо.
    $gen2 = insertAttemptRow($work, 2, '2026-11-01T00:01:00Z', '2026-11-01T00:02:00Z', 'succeeded');
    expect(DB::table('prc_process_attempts')->where('id', $gen2)->exists())->toBeTrue();
});

test('dry-run не изменяет данные; apply переносит сбои в prc_process_failures, обнуляет last_failure_attempt_id только вне карантина, удаляет терминальные попытки >30д и идемпотентен', function (): void {
    $now = new DateTimeImmutable('2026-12-21T12:00:00Z');
    $oldStart = $now->modify('-40 days')->format('c');
    $oldFinish = $now->modify('-39 days')->format('c');
    $freshStart = $now->modify('-10 days')->format('c');
    $freshFinish = $now->modify('-9 days')->format('c');

    // 1. Старая завершённая работа со сбоем (вне карантина).
    $failedWork = ExecutionFixtures::listingWork();
    $failedAttemptId = insertAttemptRow($failedWork, 1, $oldStart, $oldFinish, 'failed_item', [
        'fault_signature' => 'sig-1',
        'failure_class' => 'structural',
        'error_code' => 'contract_rejected',
        'error_summary' => 'contract_rejected — inspect payload',
        'peak_memory_bytes' => 12_345_678,
        'failure_context' => ['attempt_note' => 'boom', 'stage' => 'listing'],
    ]);
    setWorkStateDirect($failedWork, 'failed_item', 'contract_rejected', null, null, 'contract_rejected', $failedAttemptId);

    // 2. Старая завершённая работа с чистым ожиданием (deferred без failure_class/error_code/fault_signature).
    $waitWork = ExecutionFixtures::listingWork();
    $waitAttemptId = insertAttemptRow($waitWork, 1, $oldStart, $oldFinish, 'deferred');
    $succeededAttemptId = insertAttemptRow($waitWork, 2, $oldStart, $oldFinish, 'succeeded');
    setWorkStateDirect($waitWork, 'succeeded');

    // 3. Свежая (<30д) завершённая работа со сбоем — неприкосновенна.
    $freshWork = ExecutionFixtures::listingWork();
    $freshAttemptId = insertAttemptRow($freshWork, 1, $freshStart, $freshFinish, 'failed_item', [
        'failure_class' => 'transient',
        'error_code' => 'timeout',
    ]);
    setWorkStateDirect($freshWork, 'failed_item', 'timeout', null, null, 'timeout', $freshAttemptId);

    // 4. Старые терминальные работы в состояниях cancelled / superseded.
    $cancelledWork = ExecutionFixtures::listingWork();
    $cancelledAttemptId = insertAttemptRow($cancelledWork, 1, $oldStart, $oldFinish, 'cancelled');
    setWorkStateDirect($cancelledWork, 'cancelled', 'operator_cancel');

    $supersededWork = ExecutionFixtures::listingWork();
    $supersededAttemptId = insertAttemptRow($supersededWork, 1, $oldStart, $oldFinish, 'superseded');
    setWorkStateDirect($supersededWork, 'superseded', 'input_invalidated');

    $handler = app(ProcessAttemptsRetention::class);

    // dry-run: ничего не пишет, возвращает точное количество кандидатов.
    $preview = $handler->run(new CleanupContext($now, 720, 100, true));
    expect($preview->eligible)->toBe(5)
        ->and($preview->deleted)->toBe(0)
        ->and($preview->archived)->toBe(0)
        ->and($preview->reason)->toBeNull()
        ->and(DB::table('prc_process_failures')->count())->toBe(0)
        ->and(DB::table('prc_process_work')->where('id', $failedWork->value->value)->value('last_failure_attempt_id'))->toBe($failedAttemptId)
        ->and(DB::table('prc_process_attempts')->where('id', $failedAttemptId)->exists())->toBeTrue();

    // Первый реальный прогон.
    $applied = $handler->run(new CleanupContext($now, 720, 100, false));
    expect($applied->archived)->toBe(1)
        ->and($applied->deleted)->toBe(5)
        ->and($applied->eligible)->toBe(5)
        ->and($applied->status())->toBe('success');

    // Сбой сохранён в prc_process_failures со всеми полями.
    $failure = LedgerRow::one(
        'SELECT work_id, generation, terminal_kind, failure_class, error_code, error_summary,
                peak_memory_bytes, failure_context::text AS failure_context, failure_context_schema_version
         FROM prc_process_failures WHERE attempt_id = ?',
        [$failedAttemptId],
    );
    expect($failure)->not->toBeNull()
        ->and($failure?->string('work_id'))->toBe($failedWork->value->value)
        ->and($failure?->int('generation'))->toBe(1)
        ->and($failure?->nullableString('terminal_kind'))->toBe('failed_item')
        ->and($failure?->nullableString('failure_class'))->toBe('structural')
        ->and($failure?->nullableString('error_code'))->toBe('contract_rejected')
        ->and($failure?->nullableString('error_summary'))->toBe('contract_rejected — inspect payload')
        ->and($failure?->nullableInt('peak_memory_bytes'))->toBe(12_345_678)
        ->and(json_decode($failure?->string('failure_context') ?? '{}', true, flags: JSON_THROW_ON_ERROR))
        ->toEqual(['attempt_note' => 'boom', 'stage' => 'listing'])
        ->and($failure?->nullableInt('failure_context_schema_version'))->toBe(1);

    // last_failure_attempt_id обнулён, но last_error_code сохранён.
    $failedWorkRow = DB::table('prc_process_work')->where('id', $failedWork->value->value)->sole();
    expect($failedWorkRow->last_failure_attempt_id)->toBeNull()
        ->and($failedWorkRow->last_error_code)->toBe('contract_rejected');

    // Удалены именно 5 старых терминальных попыток; чистое ожидание НЕ попало в prc_process_failures.
    expect(DB::table('prc_process_attempts')->whereIn('id', [
        $failedAttemptId, $waitAttemptId, $succeededAttemptId, $cancelledAttemptId, $supersededAttemptId,
    ])->count())->toBe(0)
        ->and(DB::table('prc_process_failures')->count())->toBe(1)
        ->and(DB::table('prc_process_attempts')->where('id', $freshAttemptId)->exists())->toBeTrue()
        ->and(DB::table('prc_process_work')->where('id', $freshWork->value->value)->value('last_failure_attempt_id'))->toBe($freshAttemptId);

    // Повторный прогон строго идемпотентен.
    $second = $handler->run(new CleanupContext($now, 720, 100, false));
    expect($second->archived)->toBe(0)
        ->and($second->deleted)->toBe(0)
        ->and($second->eligible)->toBe(0)
        ->and(DB::table('prc_process_failures')->count())->toBe(1);

    // Явный повтор archiveFailures на уже перенесённой попытке также идемпотентен.
    $rearchive = app(AttemptsRetentionRepository::class)->archiveFailures(new CleanupContext($now, 720, 100, false));
    expect($rearchive)->toBe(['count' => 0, 'reason' => null]);
});

test('шаги clear и delete отказываются трогать незаархивированную сбойную попытку', function (): void {
    $now = new DateTimeImmutable('2026-12-21T12:00:00Z');
    $work = ExecutionFixtures::listingWork();
    $attemptId = insertAttemptRow(
        $work,
        1,
        $now->modify('-45 days')->format('c'),
        $now->modify('-44 days')->format('c'),
        'blocked',
        ['failure_class' => 'structural', 'error_code' => 'bad_input'],
    );
    setWorkStateDirect($work, 'succeeded', null, null, null, 'bad_input', $attemptId);

    $repo = app(AttemptsRetentionRepository::class);
    $ctx = new CleanupContext($now, 720, 100, false);

    // Без предварительного archiveFailures ни обнуление указателя, ни удаление не выполняются.
    expect($repo->clearTerminalLastFailureAttemptIds($ctx)['count'])->toBe(0)
        ->and($repo->deleteUnreferencedTerminalAttempts($ctx)['count'])->toBe(0)
        ->and(DB::table('prc_process_work')->where('id', $work->value->value)->value('last_failure_attempt_id'))->toBe($attemptId)
        ->and(DB::table('prc_process_attempts')->where('id', $attemptId)->exists())->toBeTrue();

    // После archiveFailures оба шага успешно отрабатывают.
    expect($repo->archiveFailures($ctx)['count'])->toBe(1)
        ->and($repo->clearTerminalLastFailureAttemptIds($ctx)['count'])->toBe(1)
        ->and($repo->deleteUnreferencedTerminalAttempts($ctx)['count'])->toBe(1)
        ->and(DB::table('prc_process_attempts')->where('id', $attemptId)->exists())->toBeFalse()
        ->and(DB::table('prc_process_failures')->where('attempt_id', $attemptId)->exists())->toBeTrue();
});

test('активные работы, работы в карантине и все 8 входящих FK защищают попытки от удаления', function (): void {
    $now = new DateTimeImmutable('2026-12-21T12:00:00Z');
    $oldStart = $now->modify('-45 days')->format('c');
    $oldFinish = $now->modify('-44 days')->format('c');
    $protectedIds = [];

    // 0. FK: prc_analysis_llm_requests.attempt_id (вызываем FinancialFixtures::reset() до вставки остальных фикстур, т.к. он делает TRUNCATE).
    $period = FinancialFixtures::reset();
    [$llmWork, $llmLease] = FinancialFixtures::authorized($period);
    $llmAttemptId = $llmLease->attemptId->value;
    DB::update(
        "UPDATE prc_process_attempts SET started_at = ?::timestamptz, finished_at = ?::timestamptz, terminal_kind = 'succeeded' WHERE id = ?",
        [$oldStart, $oldFinish, $llmAttemptId],
    );
    setWorkStateDirect($llmWork, 'succeeded');
    $protectedIds[] = $llmAttemptId;

    // 1. Активная/нетерминальная работа со старым finished attempt и last_failure_attempt_id.
    foreach (['ready', 'deferred', 'blocked'] as $state) {
        $work = ExecutionFixtures::listingWork();
        $id = insertAttemptRow($work, 1, $oldStart, $oldFinish, 'deferred', ['error_code' => 'wait_err']);
        $reason = match ($state) {
            'deferred' => 'rate_limit',
            'blocked' => 'paused',
            default => null,
        };
        setWorkStateDirect($work, $state, $reason, null, null, 'wait_err', $id);
        $protectedIds[] = $id;
    }

    // 2. Незавершённая попытка (finished_at IS NULL) на старой работе.
    $openWork = ExecutionFixtures::listingWork();
    $openAttemptId = insertAttemptRow($openWork, 1, $oldStart, null, null);
    $protectedIds[] = $openAttemptId;

    // 3. Работа в карантине (failed_item + quarantine_tier) — QuarantineReadRepository продолжает видеть её диагностику.
    $quarantinedWork = ExecutionFixtures::listingWork();
    $quarantinedAttemptId = insertAttemptRow($quarantinedWork, 1, $oldStart, $oldFinish, 'failed_item', [
        'failure_class' => 'structural',
        'error_code' => 'schema_drift',
        'error_summary' => 'schema_drift — quarantine kept',
        'peak_memory_bytes' => 999,
        'failure_context' => ['reason' => 'quarantined'],
    ]);
    setWorkStateDirect(
        $quarantinedWork,
        'failed_item',
        'schema_drift',
        'structural',
        $oldFinish,
        'schema_drift',
        $quarantinedAttemptId,
    );
    $protectedIds[] = $quarantinedAttemptId;

    // 4. FK: prc_admission_groups.attempt_id.
    $agWork = ExecutionFixtures::listingWork();
    $agAttemptId = insertAttemptRow($agWork, 1, $oldStart, $oldFinish, 'succeeded');
    setWorkStateDirect($agWork, 'succeeded');
    DB::insert(
        "INSERT INTO prc_admission_groups (
            id, work_id, dispatch_generation, required_lane_set_hash, attempt_id,
            state, version, admitted_at, released_at, release_reason
        ) VALUES (?, ?, 1, decode(?, 'hex'), ?, 'released', 1, ?::timestamptz, ?::timestamptz, 'succeeded')",
        [(string) Str::uuid(), $agWork->value->value, str_repeat('aa', 32), $agAttemptId, $oldStart, $oldFinish],
    );
    $protectedIds[] = $agAttemptId;

    // 5. FK: prc_observations.attempt_id.
    $obsWork = ExecutionFixtures::listingWork();
    $obsAttemptId = insertAttemptRow($obsWork, 1, $oldStart, $oldFinish, 'succeeded');
    setWorkStateDirect($obsWork, 'succeeded');
    DB::insert(
        "INSERT INTO prc_observations (
            observation_id, request_id, attempt_id, kind, reason_code, input_hash,
            generation, epochs, epochs_schema_version, stale, occurred_at
        ) VALUES (?, NULL, ?, 'page', 'ok', decode(?, 'hex'), 1, ?::jsonb, 1, false, ?::timestamptz)",
        [(string) Str::uuid(), $obsAttemptId, str_repeat('bb', 32), json_encode(['e' => 1], JSON_THROW_ON_ERROR), $oldFinish],
    );
    $protectedIds[] = $obsAttemptId;

    // 6. FK: prc_outbound_operations.parent_attempt_id.
    $opWork = ExecutionFixtures::listingWork();
    $opAttemptId = insertAttemptRow($opWork, 1, $oldStart, $oldFinish, 'succeeded');
    setWorkStateDirect($opWork, 'succeeded');
    $platformId = DB::table('prc_platforms')->value('id') ?? NetworkFixtures::platform('ret_fk_plat')->id;
    DB::insert(
        "INSERT INTO prc_outbound_operations (
            id, operation_key, kind, platform_id, parent_attempt_id, caller_code, state,
            owner_token, generation, lease_until, deadline_at, created_at, finished_at, probe_token, policy_hash
        ) VALUES (?, ?, 'probe', ?, ?, 'fixture', 'succeeded', ?, 1, ?::timestamptz, ?::timestamptz, ?::timestamptz, ?::timestamptz, ?, decode(?, 'hex'))",
        [
            (string) Str::uuid(),
            (string) Str::uuid(),
            $platformId,
            $opAttemptId,
            (string) Str::uuid(),
            $oldFinish,
            $oldFinish,
            $oldStart,
            $oldFinish,
            (string) Str::uuid(),
            str_repeat('cc', 32),
        ],
    );
    $protectedIds[] = $opAttemptId;

    // 7 & 8. FK: prc_storage_reservations.(attempt_id | (attempt_id, work_id)) и repair_attempt_id.
    $storageDomainId = DocumentStorageFixtures::domain();
    $srWork = ExecutionFixtures::listingWork();
    $srAttemptId = insertAttemptRow($srWork, 1, $oldStart, $oldFinish, 'succeeded');
    $srRepairAttemptId = insertAttemptRow($srWork, 2, $oldStart, $oldFinish, 'succeeded');
    setWorkStateDirect($srWork, 'succeeded');
    DB::table('prc_storage_reservations')->insert([
        'id' => (string) Str::uuid(),
        'domain_id' => $storageDomainId->value,
        'work_id' => $srWork->value->value,
        'attempt_id' => $srAttemptId,
        'repair_attempt_id' => $srRepairAttemptId,
        'operation_id' => null,
        'upload_intent_id' => (string) Str::uuid(),
        'owner_token' => (string) Str::uuid(),
        'generation' => 1,
        'byte_upper_bound' => 1024,
        'phase' => 'original',
        'status' => 'reserved',
        'disk' => 'local',
        'object_key' => 'retention-test/'.$srAttemptId,
        'created_at' => $oldStart,
    ]);
    $protectedIds[] = $srAttemptId;
    $protectedIds[] = $srRepairAttemptId;

    $result = app(ProcessAttemptsRetention::class)->run(new CleanupContext($now, 720, 100, false));
    expect($result->deleted)->toBe(0)
        ->and($result->eligible)->toBe(0);

    // Все защищённые попытки на месте.
    $remaining = DB::table('prc_process_attempts')->whereIn('id', $protectedIds)->pluck('id')->all();
    expect(count($remaining))->toBe(count($protectedIds));

    // Карантинная работа сохраняет last_failure_attempt_id и видна в QuarantineReadRepository.
    expect(DB::table('prc_process_work')->where('id', $quarantinedWork->value->value)->value('last_failure_attempt_id'))
        ->toBe($quarantinedAttemptId);
    $quarantineItems = app(QuarantineReadRepository::class)->items('schema_drift', 10);
    expect($quarantineItems)->toHaveCount(1)
        ->and($quarantineItems[0]->string('id'))->toBe($quarantinedWork->value->value)
        ->and($quarantineItems[0]->string('error_summary'))->toBe('schema_drift — quarantine kept');
});

test('батч-лимит ограничивает удаление старых терминальных попыток за один тик', function (): void {
    $now = new DateTimeImmutable('2026-12-21T12:00:00Z');
    $ids = [];
    for ($i = 0; $i < 3; $i++) {
        $work = ExecutionFixtures::listingWork();
        $ids[] = insertAttemptRow(
            $work,
            1,
            $now->modify('-'.(50 - $i).' days')->format('c'),
            $now->modify('-'.(49 - $i).' days')->format('c'),
            'succeeded',
        );
        setWorkStateDirect($work, 'succeeded');
    }

    $handler = app(ProcessAttemptsRetention::class);
    $tick1 = $handler->run(new CleanupContext($now, 720, 2, false));
    expect($tick1->deleted)->toBe(2)
        ->and(DB::table('prc_process_attempts')->whereIn('id', $ids)->count())->toBe(1);

    $tick2 = $handler->run(new CleanupContext($now, 720, 2, false));
    expect($tick2->deleted)->toBe(1)
        ->and(DB::table('prc_process_attempts')->whereIn('id', $ids)->count())->toBe(0);
});

test('конкурентная финализация активной попытки и retention-очистка не дают 23503 или потери сбоев', function (): void {
    $now = new DateTimeImmutable('2026-12-21T12:00:00Z');
    $oldStart = $now->modify('-45 days')->format('c');
    $oldFinish = $now->modify('-44 days')->format('c');

    $oldFailedWork = ExecutionFixtures::listingWork();
    $oldFailedAttemptId = insertAttemptRow($oldFailedWork, 1, $oldStart, $oldFinish, 'failed_item', [
        'failure_class' => 'structural',
        'error_code' => 'old_err',
    ]);
    setWorkStateDirect($oldFailedWork, 'failed_item', 'old_err', null, null, 'old_err', $oldFailedAttemptId);

    $oldFreeWork = ExecutionFixtures::listingWork();
    $oldFreeAttemptId = insertAttemptRow($oldFreeWork, 1, $oldStart, $oldFinish, 'succeeded');
    setWorkStateDirect($oldFreeWork, 'succeeded');

    FinalizeFixtures::authority([StageCode::Listing]);
    $liveWork = ExecutionFixtures::listingWork();
    $lease = FinalizeFixtures::running($liveWork);

    $res = app(ProcessAttemptsRetention::class)->run(new CleanupContext($now, 720, 100, false));
    expect($res->deleted)->toBe(2)
        ->and($res->archived)->toBe(1)
        ->and(DB::table('prc_process_attempts')->where('id', $oldFreeAttemptId)->exists())->toBeFalse()
        ->and(DB::table('prc_process_attempts')->where('id', $oldFailedAttemptId)->exists())->toBeFalse()
        ->and(DB::table('prc_process_failures')->where('attempt_id', $oldFailedAttemptId)->exists())->toBeTrue();

    $finished = app(WorkFinalizer::class)->finish($lease, FinalizeFixtures::succeeded(StageCode::Listing, 'concurrent-ok'));
    expect($finished->status->value)->toBe('applied')
        ->and(DB::table('prc_process_attempts')->where('work_id', $liveWork->value->value)->count())->toBe(1);
});

test('collectMetrics, CleanupBudget stop и валидация границ работают корректно', function (): void {
    $now = new DateTimeImmutable('2026-12-21T12:00:00Z');
    $clock = new readonly class($now) implements ProcessClock
    {
        public function __construct(private DateTimeImmutable $instant) {}

        public function dbNow(): DbInstant
        {
            return new DbInstant($this->instant);
        }

        public function monotonicNs(): int
        {
            return 1_000_000_000;
        }

        public function sleep(Duration $duration): void {}
    };
    app()->instance(ProcessClock::class, $clock);

    $work = ExecutionFixtures::listingWork();
    $oldAttemptId = insertAttemptRow(
        $work,
        1,
        $now->modify('-35 days')->format('c'),
        $now->modify('-34 days')->format('c'),
        'succeeded',
    );
    setWorkStateDirect($work, 'succeeded');

    $repo = app(AttemptsRetentionRepository::class);
    $metrics = $repo->collectMetrics($now, 720, 10);
    expect($metrics['lag_seconds'])->toBeGreaterThan(0)
        ->and($metrics['oldest_row_age_seconds'])->toBeGreaterThan(33 * 86_400)
        ->and($metrics['saturated'])->toBeFalse()
        ->and($metrics['table_bytes'])->toBeGreaterThan(0)
        ->and($metrics['failures_count'])->toBe(0)
        ->and($metrics['failures_bytes'])->toBeGreaterThan(0);

    // Остановка по бюджету.
    $exhausted = new CleanupBudget($clock, 0);
    $stopped = $repo->runRetention(new CleanupContext($now, 720, 10, false, $exhausted));
    expect($stopped->deleted)->toBe(0)
        ->and($stopped->reason)->toBe('partial_budget')
        ->and(DB::table('prc_process_attempts')->where('id', $oldAttemptId)->exists())->toBeTrue();

    // Валидация границ.
    expect(fn () => $repo->runRetention(new CleanupContext($now, -1, 10, false)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $repo->runRetention(new CleanupContext($now, 720, 0, false)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $repo->runRetention(new CleanupContext($now, 720, 10_001, false)))->toThrow(InvalidArgumentException::class);

    // A caller-supplied transaction cannot build indexes concurrently on live data.
    $migration = require database_path('migrations/2026_12_21_160000_prc_process_attempts_retention.php');
    expect(fn () => DB::transaction(static fn () => $migration->down()))
        ->toThrow(LogicException::class, 'must run outside a transaction')
        ->and(DB::table('prc_process_attempts')->where('id', $oldAttemptId)->exists())->toBeTrue();
});

test('откат и повторное применение миграции attempts на пустых таблицах атомарны', function (): void {
    $migration = require database_path('migrations/2026_12_21_160000_prc_process_attempts_retention.php');
    expect($migration)->toBeInstanceOf(Migration::class)
        ->and(is_object($migration) && method_exists($migration, 'down') && method_exists($migration, 'up'))->toBeTrue();
    if (is_object($migration) && method_exists($migration, 'down') && method_exists($migration, 'up')) {
        $migration->down();
        expect(LedgerRow::one("SELECT to_regclass('public.prc_process_failures') AS t")?->nullableString('t'))->toBeNull()
            ->and(LedgerRow::one("SELECT to_regclass('public.prc_process_attempts_retention_finished_idx') AS i")?->nullableString('i'))->toBeNull();
        $migration->up();
        expect(LedgerRow::one("SELECT to_regclass('public.prc_process_failures') AS t")?->nullableString('t'))->toBe('prc_process_failures')
            ->and(LedgerRow::one("SELECT to_regclass('public.prc_process_attempts_retention_finished_idx') AS i")?->nullableString('i'))->toBe('prc_process_attempts_retention_finished_idx');
    }
});
