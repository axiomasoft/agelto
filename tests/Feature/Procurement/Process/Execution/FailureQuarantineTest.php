<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\User;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;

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
