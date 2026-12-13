<?php

declare(strict_types=1);

use App\Actions\Procurement\Process\RetryFailedItem;
use App\Actions\Procurement\Process\RetryHandlerFaultedWork;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageFailedItem;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Enums\Procurement\Process\Outcomes\WorkMutationStatus;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\User;
use App\Repositories\Procurement\Estimate\Review\RetrySelectionRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Process\Daemons\ProjectorDaemon;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Projection\ProjectionRetention;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FixtureStageCheckpoint;
use Tests\Support\ProcessCore\LedgerFixtures;

test('карантин ограничивает отсрочки, хранит исходную причину и допускает только один актуальный повтор', function (): void {
    config(['process.max_consecutive_deferrals' => 2]);
    FinalizeFixtures::authority([StageCode::Listing]);
    $work = ExecutionFixtures::listingWork();
    $id = $work->value->value;
    $lease = FinalizeFixtures::running($work);
    foreach ([DeferralReason::ProxyWait, DeferralReason::ProviderUnavailable, DeferralReason::ProviderUnavailable] as $index => $reason) {
        if ($index > 0) {
            $lease = FinalizeFixtures::rerun($work);
        }
        app(WorkFinalizer::class)->finish($lease, new StageDeferred($reason, new RetryAt(new DateTimeImmutable('+10 seconds'))));
        $row = DB::table('prc_process_work')->where('id', $id)->sole();
        expect($row->consecutive_deferrals)->toBe($index)
            ->and($row->item_failures)->toBe(0)
            ->and($row->state)->toBe($index === 2 ? 'blocked' : 'deferred');
    }
    expect($row->quarantine_tier)->toBe('auto_retry_exhausted')
        ->and($row->last_error_code)->toBe('provider_unavailable')
        ->and($row->last_failure_attempt_id)->toBe($lease->attemptId->value)
        ->and($row->reason_code)->toBe('deferral_limit');
    $attempt = DB::table('prc_process_attempts')->find($row->last_failure_attempt_id);
    expect($attempt->failure_context_schema_version)->toBe(1)
        ->and($attempt->peak_memory_bytes)->toBeGreaterThan(0)
        ->and(DB::table('prc_process_transitions')->where('work_id', $id)->whereNotNull('details')->count())->toBe(3);
    $this->artisan('process:quarantine')->expectsOutputToContain('provider_unavailable')->assertSuccessful();
    $actor = User::factory()->create();
    $actor->assignRole(OperatorRole::class);
    $args = ['action' => 'retry-quarantine', 'target' => $id, '--user' => (string) $actor->id, '--reason' => 'Провайдер снова доступен', '--expected' => (string) $row->transition_seq];
    $this->artisan('process:control', $args)->assertExitCode(2);
    $actor->assignRole(SuperAdminRole::class);
    $this->artisan('process:control', $args)->assertSuccessful();
    $this->artisan('process:control', $args)->assertFailed();
    expect(DB::table('prc_process_work')->whereNotNull('quarantine_tier')->count())->toBe(0)
        ->and(DB::table('prc_process_work')->where('state', 'ready')->count())->toBe(1);
});

test('ожидания между сбоями сохраняют бюджет и ссылку на последнюю ошибку', function (): void {
    config(['process.max_consecutive_deferrals' => 2]);
    FinalizeFixtures::authority([StageCode::Listing]);
    $work = ExecutionFixtures::listingWork();
    $initial = FinalizeFixtures::running($work);
    $finalizer = app(WorkFinalizer::class);
    $retryAt = new RetryAt(new DateTimeImmutable('+10 seconds'));
    $finalizer->finish($initial, new StageDeferred(DeferralReason::StorageUnavailable, $retryAt));

    foreach ([DeferralReason::ProxyWait, DeferralReason::RateLimit, DeferralReason::WaitingRemoteJob] as $wait) {
        $lease = FinalizeFixtures::rerun($work);
        $finalizer->finish($lease, new StageDeferred($wait, $retryAt));
        $row = ExecutionFixtures::work($work);
        expect($row->consecutive_deferrals)->toBe(1)
            ->and($row->reason_code)->toBe($wait->value)
            ->and($row->last_error_code)->toBe('storage_unavailable')
            ->and($row->last_failure_attempt_id)->toBe($initial->attemptId->value)
            ->and(DB::table('prc_process_attempts')->find($lease->attemptId->value)->failure_class)->toBeNull();
    }

    $finalizer->finish(FinalizeFixtures::rerun($work), new StageDeferred(DeferralReason::ConverterUnavailable, $retryAt));
    $blocked = ExecutionFixtures::work($work);
    expect($blocked->state)->toBe('blocked')
        ->and($blocked->reason_code)->toBe('deferral_limit')
        ->and($blocked->last_error_code)->toBe('converter_unavailable');
});

test('пауза и остановка версии обработчика сохраняют сведения о последнем реальном сбое', function (): void {
    config(['process.max_consecutive_deferrals' => 2]);
    FinalizeFixtures::authority([StageCode::Listing]);
    $work = ExecutionFixtures::listingWork();
    $finalizer = app(WorkFinalizer::class);
    $recovery = app(RecoveryReconciler::class);
    $first = FinalizeFixtures::running($work);
    $finalizer->finish($first, new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt(new DateTimeImmutable('+10 seconds'))));

    $paused = FinalizeFixtures::rerun($work);
    ExecutionFixtures::setMode('acquisition', ControlMode::Paused);
    $finalizer->finish($paused, new StageBlocked(BlockedReason::Paused));
    $row = ExecutionFixtures::work($work);
    expect([$row->state, $row->reason_code, $row->consecutive_deferrals])->toBe(['blocked', 'paused', 1])
        ->and([$row->last_error_code, $row->last_failure_attempt_id])->toBe(['storage_unavailable', $first->attemptId->value])
        ->and(DB::table('prc_process_attempts')->find($paused->attemptId->value)->failure_class)->toBeNull();
    ExecutionFixtures::setMode('acquisition', ControlMode::Enabled);
    expect($recovery->releaseBlocked())->toBe(1);

    // Непригодная страница возвращает handler_hold при работающей версии обработчика.
    $rejected = FinalizeFixtures::running($work);
    $finalizer->finish($rejected, new StageBlocked(BlockedReason::HandlerHold));
    $held = ExecutionFixtures::work($work);
    expect([$held->last_error_code, $held->last_failure_attempt_id])->toBe(['handler_hold', $rejected->attemptId->value])
        ->and($recovery->releaseBlocked())->toBe(1);

    $stopped = FinalizeFixtures::running($work);
    ExecutionFixtures::holdHandler(StageCode::Listing);
    $finalizer->finish($stopped, new StageBlocked(BlockedReason::HandlerHold));
    $row = ExecutionFixtures::work($work);
    $attempt = DB::table('prc_process_attempts')->find($stopped->attemptId->value);
    $transition = DB::table('prc_process_transitions')->where('work_id', $work->value->value)->where('entity_seq', $row->transition_seq)->sole();
    expect([$row->state, $row->reason_code, $row->consecutive_deferrals])->toBe(['blocked', 'handler_hold', 1])
        ->and([$row->last_error_code, $row->last_failure_attempt_id])->toBe(['handler_hold', $rejected->attemptId->value])
        ->and(DB::table('prc_process_attempts')->find($row->last_failure_attempt_id)->error_code)->toBe('handler_hold')
        ->and([$attempt->terminal_kind, $attempt->error_code, $attempt->failure_class, $attempt->failure_context])->toBe(['blocked', null, null, null])
        ->and(json_decode($transition->details, true, flags: JSON_THROW_ON_ERROR))->toBe(['reason' => 'handler_hold']);
});

test('серия сбоев сбрасывается только при изменении сохранённого прогресса', function (): void {
    config(['process.max_consecutive_deferrals' => 2]);
    FinalizeFixtures::authority([StageCode::Listing]);
    $work = ExecutionFixtures::listingWork();
    $store = app(WorkStoreRepository::class);
    $failure = new StageDeferred(DeferralReason::DependencyUnavailable, new RetryAt(new DateTimeImmutable('+10 seconds')));

    foreach ([1, 2, 2] as $index => $position) {
        $lease = $index === 0 ? FinalizeFixtures::running($work) : FinalizeFixtures::rerun($work);
        $saved = $store->checkpoint($lease, new FixtureStageCheckpoint($position), $lease->checkpointSeq);
        app(WorkFinalizer::class)->finish($lease->checkpointed($saved), $failure);
        $row = ExecutionFixtures::work($work);
        expect($row->checkpoint_seq)->toBe($index + 1)
            ->and($row->consecutive_deferrals)->toBe($index === 2 ? 2 : 1)
            ->and($row->state)->toBe($index === 2 ? 'blocked' : 'deferred');
    }
});

test('новая команда со свежей версией failed_item не создаёт второго преемника', function (): void {
    FinalizeFixtures::authority([StageCode::Listing]);
    $work = ExecutionFixtures::listingWork();
    $failure = new StageFailedItem(ItemFailureReason::InvalidInput, new ArtifactRef('fixture', 'rejected', LedgerFixtures::hash('input')));
    app(WorkFinalizer::class)->finish(FinalizeFixtures::running($work), $failure);
    $original = ExecutionFixtures::work($work);
    $retry = app(RetryFailedItem::class);
    $command = LedgerFixtures::uuid();
    $result = $retry->execute($work, $original->transition_seq, $command, 'Исправлен источник');
    $after = ExecutionFixtures::work($work);

    expect($result->status)->toBe(WorkMutationStatus::Applied)
        ->and($after->state)->toBe('failed_item')
        ->and($after->quarantine_tier)->toBeNull()
        ->and($retry->execute($work, $original->transition_seq, $command, 'Повтор команды')->status)->toBe(WorkMutationStatus::Duplicate)
        ->and($retry->execute($work, $after->transition_seq, LedgerFixtures::uuid(), 'Другая команда')->status)->toBe(WorkMutationStatus::NotEligible)
        ->and(ExecutionFixtures::work($work)->transition_seq)->toBe($after->transition_seq)
        ->and(DB::table('prc_process_work')->where('state', 'ready')->count())->toBe(1)
        ->and(DB::table('prc_operation_intents')->count())->toBe(1);
});

test('после очистки истории вручную и массово можно повторить только последнюю ошибку в цепочке', function (): void {
    FinalizeFixtures::authority([StageCode::Listing]);
    $work = ExecutionFixtures::listingWork();
    $failure = new StageFailedItem(ItemFailureReason::InvalidInput, new ArtifactRef('fixture', 'rejected', LedgerFixtures::hash('input')));
    $finalizer = app(WorkFinalizer::class);
    $finalizer->finish(FinalizeFixtures::running($work), $failure);
    $retry = app(RetryFailedItem::class);
    $command = LedgerFixtures::uuid();
    $seq = ExecutionFixtures::work($work)->transition_seq;
    $successor = $retry->execute($work, $seq, $command, 'Исправлен источник')->successor
        ?? throw new LogicException('Не создана работа для повтора.');
    $finalizer->finish(FinalizeFixtures::running($successor), $failure);

    $event = new ProcessUuid(DB::table('prc_process_transitions')
        ->where('work_id', $work->value->value)
        ->where('reason_code', 'manual_retry')
        ->sole()->event_id);
    app(ProjectorDaemon::class)->tick();
    expect(app(ProjectionRetention::class)->prune([$event])->pruned)->toBe(1);

    $current = ExecutionFixtures::work($work)->transition_seq;
    $selection = app(RetrySelectionRepository::class)->unretriedFailures([StageCode::Listing->value]);
    expect($selection->pluck('id')->all())->toBe([$successor->value->value])
        ->and($retry->execute($work, $seq, $command, 'Повтор команды')->status)->toBe(WorkMutationStatus::Duplicate)
        ->and($retry->execute($work, $current, LedgerFixtures::uuid(), 'Новая команда')->status)->toBe(WorkMutationStatus::NotEligible)
        ->and(ExecutionFixtures::work($work)->transition_seq)->toBe($current)
        ->and($retry->execute($successor, $selection->sole()->transition_seq, LedgerFixtures::uuid(), 'Следующий повтор')->status)->toBe(WorkMutationStatus::Applied)
        ->and(DB::table('prc_process_work')->count())->toBe(3);
});

test('после смены версии закупки повтор команды возвращает исходного преемника', function (): void {
    FinalizeFixtures::authority([StageCode::Detail]);
    $work = ExecutionFixtures::detailWork();
    $failure = new StageFailedItem(ItemFailureReason::InvalidInput, new ArtifactRef('fixture', 'rejected', LedgerFixtures::hash('input')));
    $finalizer = app(WorkFinalizer::class);
    $finalizer->finish(FinalizeFixtures::running($work), $failure);
    $original = ExecutionFixtures::work($work);
    $retry = app(RetryFailedItem::class);
    $command = LedgerFixtures::uuid();
    $successor = $retry->execute($work, $original->transition_seq, $command, 'Исправлен источник')->successor
        ?? throw new LogicException('Не создана работа для повтора.');
    $lease = FinalizeFixtures::running($successor);
    DB::table('prc_procurements')->where('id', $original->procurement_id)->increment('head_generation');
    $finalizer->finish($lease, FinalizeFixtures::succeeded(StageCode::Detail, 'late'));
    $replaced = ExecutionFixtures::work($successor);

    $duplicate = $retry->execute($work, $original->transition_seq, $command, 'Повтор после смены версии');
    expect($replaced->state)->toBe('superseded')
        ->and(DB::table('prc_process_work')->where('intent_id', $replaced->intent_id)->count())->toBe(2)
        ->and($duplicate->status)->toBe(WorkMutationStatus::Duplicate)
        ->and($duplicate->successor)->toEqual($successor);
});

test('при потере плана активная связь с провайдером сама запрещает ручной повтор', function (): void {
    [$work, $lease, $window, $period] = ExtractionRuntimeFixtures::work();
    ExtractionRuntimeFixtures::capture($lease, $window, $period, '{}');
    app(WorkFinalizer::class)->finish($lease, new StageBlocked(BlockedReason::AiResponseInvalid));
    $blocked = ExecutionFixtures::work($work);
    $context = DB::table('prc_process_attempts')->find($lease->attemptId->value)->failure_context;
    expect(json_decode($context, true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
        'window_span' => $window->range->end - $window->range->start,
        'minimum_chunk_reached' => false,
        'document_version_id' => $window->run->documentVersionId,
    ]);

    // Имитируем рассинхронизацию, при которой квитанция ещё не потреблена, а план уже отсутствует.
    DB::table('prc_process_work')->where('id', $work->value->value)->update(['checkpoint' => null, 'checkpoint_schema_version' => null]);
    $result = app(RetryHandlerFaultedWork::class)->execute(
        $work, $blocked->transition_seq, LedgerFixtures::uuid(), 'Проверка квитанции', quarantine: true,
    );

    expect($result->status)->toBe(WorkMutationStatus::ProviderUnresolved)
        ->and(ExecutionFixtures::work($work)->transition_seq)->toBe($blocked->transition_seq)
        ->and(DB::table('prc_process_work')->where('state', 'ready')->count())->toBe(0);
});
