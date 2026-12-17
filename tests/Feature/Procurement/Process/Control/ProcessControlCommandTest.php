<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\User;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FixtureProviderRecoveryResolver;

use function Pest\Laravel\artisan;

pest()->group('acquisition-operations');

// CLI process:control использует тот же шлюз, что и UI: RBAC от имени --user, версия обязательна.

test('process:control pause/resume: код 0 для settled, 1 для конфликта версии, 2 для аргументов и RBAC', function (): void {
    FinalizeFixtures::authority([StageCode::Listing]);
    ExecutionFixtures::ensureWorkScopes(StageCode::Listing, 'manual');
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    $version = (int) DB::table('prc_control_scopes')->where('scope_key', 'acquisition')->value('control_version');

    artisan('process:control', ['action' => 'pause', 'target' => 'acquisition', '--user' => (string) $operator->id, '--reason' => 'cli', '--expected' => (string) $version])
        ->expectsOutputToContain('pause: applied')->assertExitCode(0);
    artisan('process:control', ['action' => 'pause', 'target' => 'acquisition', '--user' => $operator->email, '--reason' => 'cli', '--expected' => (string) $version])
        ->expectsOutputToContain('version_conflict')->assertExitCode(1);
    artisan('process:control', ['action' => 'resume', 'target' => 'acquisition', '--user' => (string) $analyst->id, '--reason' => 'cli', '--expected' => (string) ($version + 1)])
        ->assertExitCode(2);
    artisan('process:control', ['action' => 'resume', 'target' => 'acquisition', '--user' => (string) $operator->id, '--expected' => (string) ($version + 1)])
        ->assertExitCode(2);
    artisan('process:control', ['action' => 'explode', 'target' => 'acquisition', '--user' => (string) $operator->id, '--reason' => 'x', '--expected' => '1'])
        ->assertExitCode(2);
    artisan('process:control', ['action' => 'resume', 'target' => 'acquisition', '--user' => (string) $operator->id, '--reason' => 'cli done', '--expected' => (string) ($version + 1)])
        ->expectsOutputToContain('resume: applied')->assertExitCode(0);
});

test('process:control release-handler-hold: RBAC (только SuperAdmin), optimistic version, resolve инцидента и возврат blocked(handler_hold) в работу', function (): void {
    FinalizeFixtures::authority([StageCode::Listing]);
    ExecutionFixtures::ensureWorkScopes(StageCode::Listing, 'manual');
    FixtureProviderRecoveryResolver::install();

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);

    // Взятая в работу задача до срабатывания hold; после sweepHandlerFaults финализируется в blocked(handler_hold).
    $heldWork = ExecutionFixtures::listingWork();
    $heldLease = FinalizeFixtures::running($heldWork);

    // Зафиксируем handler_hold на listing:fixture-listing/1 через 3 distinct handler_fault.
    foreach (['1', '2', '3'] as $ignored) {
        $w = ExecutionFixtures::listingWork();
        app(WorkFinalizer::class)->finishHandlerFault(FinalizeFixtures::running($w), FinalizeFixtures::fault('sig-cli-hold'));
    }
    DB::update("UPDATE prc_process_attempts SET finished_at = finished_at - interval '10 minutes' WHERE fault_signature IS NOT NULL");
    app(RecoveryReconciler::class)->sweepHandlerFaults();

    app(WorkFinalizer::class)->finish($heldLease, new StageBlocked(BlockedReason::HandlerHold));
    expect(ExecutionFixtures::work($heldWork)->state)->toBe('blocked');

    $hold = DB::table('prc_process_handler_holds')->where('stage', 'listing')->where('handler_version', 'fixture-listing/1')->sole();
    expect($hold->state)->toBe('held');

    // RBAC и валидация аргументов → exit code 2.
    artisan('process:control', ['action' => 'release-handler-hold', 'target' => 'listing:fixture-listing/1', '--user' => (string) $operator->id, '--reason' => 'no perm', '--expected' => (string) $hold->version])
        ->assertExitCode(2);
    artisan('process:control', ['action' => 'release-handler-hold', 'target' => 'listing:fixture-listing/1', '--user' => (string) $analyst->id, '--reason' => 'no perm', '--expected' => (string) $hold->version])
        ->assertExitCode(2);
    artisan('process:control', ['action' => 'release-handler-hold', 'target' => 'invalid-target', '--user' => (string) $admin->id, '--reason' => 'bad', '--expected' => (string) $hold->version])
        ->assertExitCode(2);

    // Конфликт версии и несуществующий target → exit code 1.
    artisan('process:control', ['action' => 'release-handler-hold', 'target' => 'listing:fixture-listing/1', '--user' => (string) $admin->id, '--reason' => 'stale', '--expected' => (string) ($hold->version - 1)])
        ->expectsOutputToContain('version_conflict')->assertExitCode(1);
    artisan('process:control', ['action' => 'release-handler-hold', 'target' => 'listing:missing/9', '--user' => (string) $admin->id, '--reason' => 'missing', '--expected' => '1'])
        ->expectsOutputToContain('not_found')->assertExitCode(1);

    // Снятие hold суперадмином через CLI → exit code 0, hold=healthy, incident=resolved, work после reconcile снова ready.
    artisan('process:control', ['action' => 'release-handler-hold', 'target' => 'listing:fixture-listing/1', '--user' => $admin->email, '--reason' => 'root cause fixed', '--expected' => (string) $hold->version])
        ->expectsOutputToContain('release-handler-hold: applied (control_version '.($hold->version + 1).')')->assertExitCode(0);

    $released = DB::table('prc_process_handler_holds')->where('id', $hold->id)->sole();
    $incident = DB::table('prc_process_incidents')->where('id', $hold->incident_id)->sole();
    expect([$released->state, (int) $released->version, $released->incident_id])->toBe(['healthy', (int) $hold->version + 1, null])
        ->and($incident->state)->toBe('resolved');

    // Повторный вызов на уже healthy hold → unchanged, exit code 0.
    artisan('process:control', ['action' => 'release-handler-hold', 'target' => $hold->id, '--user' => (string) $admin->id, '--reason' => 'idempotent', '--expected' => (string) $released->version])
        ->expectsOutputToContain('release-handler-hold: unchanged')->assertExitCode(0);

    expect(app(RecoveryReconciler::class)->releaseBlocked())->toBeGreaterThanOrEqual(1)
        ->and(ExecutionFixtures::work($heldWork)->state)->toBe('ready');
});
