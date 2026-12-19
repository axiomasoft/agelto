<?php

declare(strict_types=1);

use App\Actions\Procurement\Process\CancelWork;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\User;
use App\Services\Procurement\Analysis\Recovery\DeclareProviderLoss;
use App\Services\Procurement\Analysis\Recovery\LogicalRetry;
use App\Services\Procurement\Analysis\Recovery\ProviderEvidenceRetention;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Configuration\ReceiptsOptions;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\CallScopeRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;

pest()->group('provider-and-worker-recovery', 'analysis-execution');

beforeEach(function (): void {
    app()->instance(ReceiptsOptions::class, new ReceiptsOptions(disk: 's3'));
    $this->period = FinancialFixtures::reset();
    Storage::fake('s3');
    [$this->work, , $this->window, $this->plan, $this->operation] = FinancialFixtures::authorized($this->period);
    $this->physical = new ProcessUuid($this->operation->physicalCallId);
    expect(FinancialFixtures::claim($this->operation))->toBeTrue();
    FinalizeFixtures::expire($this->work, 600);
    expect(app(RecoveryReconciler::class)->recoverExpiredRunning())->toBe(1);
    FinancialFixtures::due($this->work);
    $this->requests = app(RequestRepository::class);
    $this->call = $this->requests->get($this->physical->value);
    $this->stateRow = DB::table('prc_work_runtime_states')->where('namespace', 'provider_recovery')
        ->where('work_id', $this->work->value->value)->where('state_key', $this->physical->value);
});

function stableMissingLinkage(string $physical): void
{
    $recovery = app(RecoveryReconciler::class);
    expect($recovery->recoverBlockedProvider())->toBe(0);
    for ($check = 2; $check <= 3; $check++) {
        DB::update(<<<'SQL'
            UPDATE prc_work_runtime_states SET payload=payload || jsonb_build_object(
                'observed_at',clock_timestamp()-interval '25 hours','next_check_at',clock_timestamp()-interval '1 second')
            WHERE namespace='provider_recovery' AND state_key=?
            SQL, [$physical]);
        expect($recovery->recoverBlockedProvider())->toBe(0);
    }
}

test('closed missing linkage leaves work untouched and wakes on late receipt without another send', function (): void {
    $this->requests->abandon($this->call, 'fixture', 'maximum', true);
    // PostgreSQL отдаёт bytea как новый stream при каждом чтении. Сравниваем всю строку по содержимому.
    $snapshot = fn (): string => DB::table('prc_process_work as w')
        ->selectRaw('to_jsonb(w)::text AS snapshot')
        ->where('w.id', $this->work->value->value)
        ->sole()->snapshot;
    $before = $snapshot();
    stableMissingLinkage($this->physical->value);
    $row = $this->stateRow->sole();
    $state = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
    expect($state['reason_code'])->toBe('missing_linkage')
        ->and($state['mode'])->toBe('cold')
        ->and($state['checks_since_progress'])->toBe(3)
        ->and($snapshot())->toBe($before);
    app()->forgetInstance(RecoveryReconciler::class);
    expect(app(RecoveryReconciler::class)->recoverBlockedProvider())->toBe(0)
        ->and($this->stateRow->sole())->toEqual($row);
    app(RequestLedger::class)->capture($this->call, 200, FinancialFixtures::body());
    expect(app(RecoveryReconciler::class)->recoverBlockedProvider())->toBe(1)
        ->and(ExecutionFixtures::work($this->work)->state)->toBe('ready')
        ->and(DB::table('llm_budget_reservations')->count())->toBe(1);
    Http::assertNothingSent();
});

test('open finances or a remote operation prevent missing_linkage', function (bool $async): void {
    if ($async) {
        $this->requests->abandon($this->call, 'fixture', 'maximum', true);
        app(AsyncOperationRepository::class)->create($this->physical->value, 'fixture', hash('sha256', 'wire'), null, 600);
    }
    expect(app(RecoveryReconciler::class)->recoverBlockedProvider())->toBe(0)
        ->and($this->stateRow->exists())->toBeFalse()
        ->and(ExecutionFixtures::work($this->work)->reason_code)->toBe('provider_result_unknown');
    Http::assertNothingSent();
})->with([false, true]);

test('recovery protects async, scope, and put-before-ref receipt across TTL and cancellation', function (): void {
    $id = $this->physical->value;
    app(AsyncOperationRepository::class)->create($id, 'fixture', hash('sha256', 'wire'), null, 600);
    $scopes = app(CallScopeRepository::class);
    $scopes->putProviderState($id, '{"reference_file_ids":["fixture"]}', now()->subDays(31));
    app(CancelWork::class)->execute($this->work, 'stop recovery consumer', ExecutionFixtures::work($this->work)->transition_seq);
    expect(ExecutionFixtures::work($this->work)->state)->toBe('cancelled');
    app(ReceiptStore::class)->put($this->call, 200, FinancialFixtures::body());
    expect($this->call->receiptDisk)->toBe('s3')
        ->and(ProviderEvidenceRetention::canRelease($id))->toBeFalse()
        ->and(ProviderEvidenceRetention::canReleaseReceipt($this->call->receiptDisk, $this->call->receiptUploadKey))->toBeFalse();
    DB::transaction(function () use ($id): void {
        expect(ProviderEvidenceRetention::canReleaseLocked($id))->toBeFalse()
            ->and(ProviderEvidenceRetention::canReleaseReceipt($this->call->receiptDisk, $this->call->receiptUploadKey, locked: true))->toBeFalse();
    });
    $scopes->pruneExpired(now()->addDays(90)->toImmutable());
    expect($scopes->getProviderState($id))->toContain('reference_file_ids')
        ->and(DB::table('llm_async_operations')->where('physical_call_id', $id)->exists())->toBeTrue()
        ->and(Storage::disk($this->call->receiptDisk)->exists($this->call->receiptUploadKey))->toBeTrue();
});

test('declared loss is versioned, audited and requires independent authorization for a fresh logical request', function (bool $retry): void {
    $this->requests->abandon($this->call, 'fixture', 'maximum', true);
    stableMissingLinkage($this->physical->value);
    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $command = ProcessUuid::random();
    $seq = ExecutionFixtures::work($this->work)->transition_seq;
    $decision = fn (User $actor, int $version, bool $again) => app(DeclareProviderLoss::class)->execute(
        $actor, $this->work, $this->physical, $version, $command, 'confirmed loss', $again);
    expect(fn () => $decision($operator, $seq, true))->toThrow(AuthorizationException::class)
        ->and(fn () => $decision($admin, $seq - 1, $retry))->toThrow(OperationDenied::class, 'provider_owner_changed');
    if ($retry) {
        ExecutionFixtures::setMode('documents', ControlMode::Paused);
        expect(fn () => $decision($admin, $seq, true))->toThrow(OperationDenied::class, 'provider_retry_paused');
        ExecutionFixtures::setMode('documents', ControlMode::Enabled);
    }
    $decision($admin, $seq, $retry);
    $decision($admin, $seq, $retry);
    expect(ExecutionFixtures::work($this->work)->state)->toBe($retry ? 'ready' : 'cancelled')
        ->and(DB::table('prc_process_transitions')->where('event_id', $command->value)->count())->toBe(1)
        ->and(DB::table('prc_analysis_llm_requests')->where('recovery_active', true)->count())->toBe(0)
        ->and(FinancialFixtures::claim($this->operation))->toBeFalse();
    app(RequestLedger::class)->capture($this->call, 200, FinancialFixtures::body());
    app(RequestLedger::class)->capture($this->call, 200, FinancialFixtures::body());
    expect($this->requests->get($this->physical->value)->receiptHash)->not->toBeNull()
        ->and(DB::table('llm_financial_actions')->where('physical_call_id', $this->physical->value)
            ->where('action', 'receipt_reconciliation')->count())->toBe(1)
        ->and(ProviderEvidenceRetention::canReleaseReceipt($this->call->receiptDisk, $this->call->receiptUploadKey))->toBeFalse()
        ->and(json_decode($this->stateRow->value('payload'), true, flags: JSON_THROW_ON_ERROR)['receipt_id'])->toBe($this->call->receiptId)
        ->and(app(RecoveryReconciler::class)->recoverBlockedProvider())->toBe(0)
        ->and(DB::table('p39_receipt_publications')->count())->toBe(0);
    if ($retry) {
        $lease = FinalizeFixtures::running($this->work);
        $source = $this->plan;
        expect(fn () => app(AnalysisCallCoordinator::class)->authorize($lease, $this->window->run->id, $source, $this->period))
            ->toThrow(OperationDenied::class, 'request_not_retry_eligible');
        $identity = LogicalRetry::forRequest($this->work, $source->identity);
        $new = app(AnalysisCallCoordinator::class)->authorize($lease, $this->window->run->id,
            new ProviderOperationPlan($identity, $source->context, $source->pricing, $source->consumerCorrelationId), $this->period);
        expect($new->logicalRequestId)->not->toBe($this->operation->logicalRequestId)
            ->and($new->physicalCallId)->not->toBe($this->physical->value)
            ->and($new->reservationId)->not->toBe($this->operation->reservationId)
            ->and(DB::table('llm_budget_reservations')->count())->toBe(2);
    }
    Http::assertNothingSent();
})->with([true, false]);

test('a late orphan upload blocks loss even after a full observation window', function (): void {
    $this->requests->abandon($this->call, 'fixture', 'maximum', true);
    stableMissingLinkage($this->physical->value);
    $user = User::factory()->create();
    $user->assignRole(SuperAdminRole::class);
    app(ReceiptStore::class)->put($this->call, 200, FinancialFixtures::body());
    $version = ExecutionFixtures::work($this->work)->transition_seq;
    expect(fn () => app(DeclareProviderLoss::class)->execute($user, $this->work, $this->physical, $version,
        ProcessUuid::random(), 'late upload', true))->toThrow(OperationDenied::class, 'provider_receipt_available')
        ->and(ExecutionFixtures::work($this->work)->state)->toBe('blocked')
        ->and(DB::table('llm_provider_calls')->count())->toBe(1);
});

test('missing pinned payload and unreadable bytes are distinct from missing remote linkage', function (bool $lost): void {
    app(RequestLedger::class)->capture($this->call, 200, FinancialFixtures::body());
    $disk = Storage::disk($this->call->receiptDisk);
    if ($lost) {
        $disk->delete($this->call->receiptUploadKey);
    } else {
        $disk->put($this->call->receiptUploadKey, 'corrupt');
    }
    expect(app(RecoveryReconciler::class)->recoverBlockedProvider())->toBe(0);
    $state = json_decode($this->stateRow->value('payload'), true, flags: JSON_THROW_ON_ERROR);
    expect($state['reason_code'])->toBe($lost ? 'payload_lost' : 'inspect_failed')
        ->and($state['checks_since_progress'] ?? 0)->toBe(0)
        ->and(ExecutionFixtures::work($this->work)->reason_code)->toBe('provider_result_unknown');
})->with([false, true]);

test('new async evidence wakes a cold call and preserves its first unknown timestamp', function (): void {
    $this->requests->abandon($this->call, 'fixture', 'maximum', true);
    stableMissingLinkage($this->physical->value);
    $before = json_decode($this->stateRow->value('payload'), true, flags: JSON_THROW_ON_ERROR);
    app(AsyncOperationRepository::class)->create($this->physical->value, 'new-async', hash('sha256', 'wire'), null, 900);
    expect(app(RecoveryReconciler::class)->recoverBlockedProvider())->toBe(0);
    $after = json_decode($this->stateRow->value('payload'), true, flags: JSON_THROW_ON_ERROR);
    expect($after['first_unknown_at'])->toBe($before['first_unknown_at'])
        ->and($after['mode'])->toBe('active')
        ->and($after['checks_since_progress'])->toBe(0);
    Http::assertNothingSent();
});

test('zero settlement without proof of zero cost stays under financial review', function (): void {
    DB::transaction(function (): void {
        $call = $this->requests->lock($this->call);
        app(FinancialReservationRepository::class)->releaseUnknownLocked($call);
    });
    expect(app(RecoveryReconciler::class)->recoverBlockedProvider())->toBe(0)
        ->and($this->stateRow->exists())->toBeFalse()
        ->and(ProviderEvidenceRetention::canRelease($this->physical->value))->toBeFalse();
    Http::assertNothingSent();
});

test('verified receipt remains pinned through recovery until the exact consumer completes', function (): void {
    $id = $this->physical->value;
    $scopes = app(CallScopeRepository::class);
    $scopes->putProviderState($id, '{"reference_file_ids":["fixture"]}', ttlDays: null);
    app(RequestLedger::class)->capture($this->call, 200, FinancialFixtures::body());
    expect(app(RecoveryReconciler::class)->recoverBlockedProvider())->toBe(1)
        ->and(ProviderEvidenceRetention::canRelease($id))->toBeFalse();
    $lease = FinalizeFixtures::running($this->work);
    app(AnalysisCallCoordinator::class)->consumeSettledOperation($lease, $id);
    expect(ProviderEvidenceRetention::canRelease($id))->toBeTrue()
        ->and(DB::transaction(fn () => ProviderEvidenceRetention::canReleaseReceipt(
            $this->call->receiptDisk, $this->call->receiptUploadKey, locked: true)))->toBeTrue();
    $scopes->pruneExpired(now()->addDays(90)->toImmutable());
    expect($scopes->getProviderState($id))->toBeNull();
});

test('loss cannot authorize spending after cancellation, head drift or before the SLA', function (string $change): void {
    $this->requests->abandon($this->call, 'fixture', 'maximum', true);
    stableMissingLinkage($this->physical->value);
    $user = User::factory()->create();
    $user->assignRole(SuperAdminRole::class);
    $version = ExecutionFixtures::work($this->work)->transition_seq;
    if ($change === 'cancel') {
        app(CancelWork::class)->execute($this->work, 'stop', $version);
    } elseif ($change === 'head') {
        DB::update('UPDATE prc_documents SET head_generation=head_generation+1
            WHERE id=(SELECT document_id FROM prc_document_versions WHERE id=?)', [$this->window->run->documentVersionId]);
    } else {
        DB::update("UPDATE prc_work_runtime_states SET payload=payload || jsonb_build_object(
            'observed_at',clock_timestamp()-interval '2 hours') WHERE namespace='provider_recovery' AND state_key=?",
            [$this->physical->value]);
    }
    expect(fn () => app(DeclareProviderLoss::class)->execute($user, $this->work, $this->physical, $version,
        ProcessUuid::random(), 'stale approval', true))->toThrow(OperationDenied::class)
        ->and(DB::table('llm_provider_calls')->count())->toBe(1)
        ->and(DB::table('prc_process_transitions')->where('reason_code', 'provider_logical_retry')->count())->toBe(0);
    Http::assertNothingSent();
})->with(['cancel', 'head', 'early']);
