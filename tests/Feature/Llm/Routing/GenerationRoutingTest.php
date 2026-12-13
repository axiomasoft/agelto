<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Admission\QueueLimits;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\PackageNetworkFacts;
use Tests\Support\ProcessCore\ProviderSendFixtures;
use Tests\Support\ProcessCore\ProxymaProviderFixtures;

pest()->group('analysis-execution', 'provider-send-fencing');

test('полный timeout не помещается: slice denial без network demand или paid send', function (): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        $context = new ExecutionContext($f->lease, app(LeaseKeeper::class), app(ProcessClock::class),
            Duration::seconds(1), Duration::seconds(390), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
        $gate = ProviderSendFixtures::gateFor($f->lease, $f->run, $f->target, $f->route, $f->profile, $server, $context);
        $wire = app(StructuredCallExecutor::class)->compileGeneration($f->plan, $server->url('/')->origin->value());
        expect($wire->fingerprint)->toBe($f->wire->fingerprint)
            ->and($gate->claimSend($f->operation, $wire)->denial)->toBe(ProviderSendDenial::SliceExhausted)
            ->and($server->receipts())->toBe([])
            ->and(PackageNetworkFacts::demands()->count())->toBe(0)
            ->and(DB::table('llm_provider_calls')->whereNotNull('send_claimed_at')->count())->toBe(0)
            ->and(app(RequestRepository::class)->get($f->operation->physicalCallId)->outcome)->toBe('not_sent')
            ->and(DB::table('llm_budget_reservations')->sole()->settled_amount)->toBe('0.00000000');
    } finally {
        $server->stop();
    }
});

test('потерянный lease сохраняет управляющий выход вместо financial denial', function (): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        $keeper = Mockery::mock(LeaseKeeper::class);
        $keeper->shouldReceive('heartbeat')->once()->andThrow(LeaseLost::forWork($f->work->value->value));
        $clock = Mockery::mock(ProcessClock::class);
        $clock->shouldReceive('monotonicNs')->andReturn(0, 20_000_000_000);
        $clock->shouldReceive('dbNow')->andReturn(new DbInstant($f->lease->leaseUntil->modify('-390 seconds')));
        $context = new ExecutionContext($f->lease, $keeper, $clock, Duration::seconds(300), Duration::seconds(390),
            Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
        $gate = ProviderSendFixtures::gateFor($f->lease, $f->run, $f->target, $f->route, $f->profile, $server, $context);
        expect(fn () => $gate->claimSend($f->operation, $f->wire))->toThrow(LeaseLost::class)
            ->and($server->receipts())->toBe([])
            ->and(PackageNetworkFacts::demands()->count())->toBe(0)
            ->and(DB::table('llm_provider_calls')->whereNotNull('send_claimed_at')->count())->toBe(0)
            ->and(DB::table('llm_budget_reservations')->sole()->settled_amount)->toBe('0.00000000');
    } finally {
        $server->stop();
    }
});

test('отказы gate сохраняют объявленную причину и точный retry instant', function (ProviderSendDenial $denial, string $reason): void {
    $retry = new DateTimeImmutable('+123 seconds');
    $denied = new AnalysisSendDenied(new SendClaimResult(null, $denial, $retry));
    foreach ([new ExtractionProgress, new ScreeningProgress] as $progress) {
        $outcome = app(AnalysisSendPolicy::class)->outcome($denied, $progress);
        expect($outcome)->toBeInstanceOf(StageDeferred::class)
            ->and($outcome->reason->value)->toBe($reason)
            ->and($outcome->retryAt->value)->toEqual($retry);
    }
})->with([[ProviderSendDenial::Network, 'no_route'], [ProviderSendDenial::Financial, 'provider_budget'],
    [ProviderSendDenial::RateLimit, 'rate_limit'], [ProviderSendDenial::CapacityWait, 'capacity_wait'],
    [ProviderSendDenial::TargetCooldown, 'target_cooldown'], [ProviderSendDenial::Dependency, 'provider_unavailable']]);

test('slice возврат сохраняет тот же stage progress вместо сброса checkpoint', function (): void {
    foreach ([new ExtractionProgress, new ScreeningProgress(reaskOrdinal: 1)] as $progress) {
        $outcome = app(AnalysisSendPolicy::class)->outcome(new AnalysisSendDenied(new SendClaimResult(null, ProviderSendDenial::SliceExhausted)), $progress);
        expect($outcome)->toBeInstanceOf(StagePartial::class)->and($outcome->checkpoint)->toBe($progress);
    }
});

test('ручные и configuration отказы не маскируются как автоматическое ожидание budget', function (ProviderSendDenial $denial, string $reason): void {
    $outcome = app(AnalysisSendPolicy::class)->outcome(new AnalysisSendDenied(new SendClaimResult(null, $denial)), new ExtractionProgress);
    expect($outcome)->toBeInstanceOf(StageBlocked::class)->and($outcome->reason->value)->toBe($reason);
})->with([[ProviderSendDenial::PolicyReview, 'policy_review'], [ProviderSendDenial::AlreadyClaimed, 'policy_review'],
    [ProviderSendDenial::Paused, 'paused'], [ProviderSendDenial::HandlerHold, 'handler_hold'],
    [ProviderSendDenial::Configuration, 'invalid_recipe_configuration'],
    [ProviderSendDenial::Unsupported, 'invalid_recipe_configuration'], [ProviderSendDenial::WireMismatch, 'invalid_recipe_configuration']]);

test('revoked authority остаётся управляющим выходом runner', function (): void {
    expect(fn () => app(AnalysisSendPolicy::class)->outcome(new AnalysisSendDenied(new SendClaimResult(null, ProviderSendDenial::Revoked)), new ExtractionProgress))
        ->toThrow(LeaseLost::class);
});

test('guard_denied при рассинхронизированном профиле отменяет pxm_demand без утечки в очередь', function (): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        $mismatched = TransportFixtures::profile(['total_seconds' => 240, 'low_speed_seconds' => 180]);
        $gate = ProviderSendFixtures::gateFor($f->lease, $f->run, $f->target, $f->route, $mismatched, $server);
        $claim = $gate->claimSend($f->operation, $f->wire);

        expect($claim->denial)->toBe(ProviderSendDenial::Configuration)
            ->and(PackageNetworkFacts::demands()->whereIn('state', ['active', 'admitted'])->count())->toBe(0)
            ->and(PackageNetworkFacts::demands()->where('state', 'cancelled')->count())->toBe(1)
            ->and(app(RequestRepository::class)->get($f->operation->physicalCallId)->outcome)->toBe('not_sent');
    } finally {
        $server->stop();
    }
});

test('ProviderNetwork ограничивает totalTimeoutMs под QueueLimits::ticketTtlMs вместо reservation_deadline', function (): void {
    $server = new WireFixture;
    $originalLimits = app(QueueLimits::class);
    try {
        $f = new ProviderSendFixtures($server);
        app()->instance(QueueLimits::class, new QueueLimits(ticketTtlMs: 25_000));
        $longProfile = TransportFixtures::profile(['connect_seconds' => 5, 'low_speed_seconds' => 180, 'total_seconds' => 240]);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey('fixture-provider'), [
            new SourceTargetDefinition('provider:fixture-provider:generate', 'provider', $server->url('/')->origin, [$longProfile], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        $f->target = new ProcessUuid(
            DB::table('prc_source_targets')->where('provider_key', 'fixture-provider')->sole()->id,
        );
        new ProxymaProviderFixtures($f);

        $gate = ProviderSendFixtures::gateFor($f->lease, $f->run, $f->target, $f->route, $longProfile, $server);
        $result = app(StructuredCallExecutor::class)->execute($f->operation, $f->wire, $gate);

        expect($result->status)->toBe(200)
            ->and(DB::table('pxm_operations')->where('id', $f->operation->physicalCallId)->soleValue('request_timeout_ms'))->toBeLessThanOrEqual(9_000);
    } finally {
        app()->instance(QueueLimits::class, $originalLimits);
        $server->stop();
    }
});

test('inline-ожидание ограничивается запасом ticket TTL, отменяет demand и отдаёт RateLimit или CapacityWait вместо InvalidRecipeConfiguration', function (string $budgetMode, ProviderSendDenial $expectedDenial, string $expectedReason): void {
    $server = new WireFixture;
    $originalLimits = app(QueueLimits::class);
    try {
        $f = new ProviderSendFixtures($server);
        // ticketTtlMs=20s при total=4s и cleanup=15s оставляет ~1s (< maxInlineWaitSeconds=20s).
        app()->instance(QueueLimits::class, new QueueLimits(ticketTtlMs: 20_000));
        if ($budgetMode === 'rate') {
            DB::table('pxm_budgets')->update([
                'tat' => DB::raw("clock_timestamp() + interval '10 seconds'"),
                'send_tat' => DB::raw("clock_timestamp() + interval '10 seconds'"),
            ]);
        } else {
            DB::table('pxm_budgets')->update(['inflight' => DB::raw('max_inflight')]);
        }

        $claim = $f->gate()->claimSend($f->operation, $f->wire);
        $outcome = app(AnalysisSendPolicy::class)->outcome(new AnalysisSendDenied($claim), new ScreeningProgress);

        expect($claim->denial)->toBe($expectedDenial)
            ->and($outcome)->toBeInstanceOf(StageDeferred::class)
            ->and($outcome->reason->value)->toBe($expectedReason)
            ->and(PackageNetworkFacts::demands()->whereIn('state', ['active', 'admitted'])->count())->toBe(0)
            ->and(PackageNetworkFacts::demands()->where('state', 'cancelled')->count())->toBe(1);
    } finally {
        app()->instance(QueueLimits::class, $originalLimits);
        $server->stop();
    }
})->with([
    'rate limit' => ['rate', ProviderSendDenial::RateLimit, 'rate_limit'],
    'capacity wait' => ['capacity', ProviderSendDenial::CapacityWait, 'capacity_wait'],
]);

test('handler_hold в RuntimeCaller сохраняет blocked(handler_hold) вместо invalid_recipe_configuration', function (): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        ExecutionFixtures::holdHandler(StageCode::Screening);
        $claim = $f->gate()->claimSend($f->operation, $f->wire);
        $outcome = app(AnalysisSendPolicy::class)->outcome(new AnalysisSendDenied($claim), new ScreeningProgress);

        expect($claim->denial)->toBe(ProviderSendDenial::HandlerHold)
            ->and($outcome)->toBeInstanceOf(StageBlocked::class)
            ->and($outcome->reason)->toBe(BlockedReason::HandlerHold);
    } finally {
        $server->stop();
    }
});

test('ordinary llm-вызов игнорирует исчерпанные probe:* бюджеты в pxm_budgets', function (): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        DB::table('pxm_budgets')->insert([
            'tenant_key' => 'system',
            'scope_key' => 'probe:'.hash('sha256', 'https://unrelated-probe-target.example:443'),
            'emission_interval_us' => 4_000_000,
            'burst' => 1,
            'max_inflight' => 1,
            'mandatory' => true,
            'inflight' => 1,
            'tat' => DB::raw("clock_timestamp() + interval '10 seconds'"),
            'send_tat' => DB::raw("clock_timestamp() + interval '10 seconds'"),
        ]);

        $result = app(StructuredCallExecutor::class)->execute($f->operation, $f->wire, $f->gate());

        expect($result->status)->toBe(200)
            ->and(count($server->receipts()))->toBe(1)
            ->and(PackageNetworkFacts::attempts()->count())->toBe(1);
    } finally {
        $server->stop();
    }
});

test('прерывание после фиксации резерва до передачи в gate освобождает очередь и не допускает отправку', function (): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        $reserved = false;
        // Первая сверка времени вне транзакции после выдачи permit. Остановка без гонки по таймеру.
        DB::listen(static function (QueryExecuted $query) use (&$reserved, $f): void {
            if (str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'pxm_permits')) {
                $reserved = true;
            } elseif ($reserved && $query->connection->transactionLevel() === 0 && str_contains($query->sql, 'clock_timestamp()')) {
                $reserved = false;
                throw LeaseLost::forWork($f->work->value->value);
            }
        });

        expect(fn () => $f->gate()->claimSend($f->operation, $f->wire))->toThrow(LeaseLost::class)
            ->and(PackageNetworkFacts::permits()->soleValue('state'))->toBe('cancelled_before_send')
            ->and(PackageNetworkFacts::demands()->soleValue('state'))->toBe('cancelled')
            ->and(DB::table('pxm_budgets')->where('inflight', '>', 0)->exists())->toBeFalse()
            ->and(DB::table('pxm_reservations')->where('state', '!=', 'released')->exists())->toBeFalse()
            ->and(PackageNetworkFacts::attempts()->count())->toBe(0)
            ->and(app(RequestRepository::class)->get($f->operation->physicalCallId)->outcome)->toBe('not_sent')
            ->and($server->receipts())->toBe([]);
    } finally {
        $server->stop();
    }
});

test('ProviderNetwork отменяет permit и откладывает вызов до ClaimSend при нехватке post-claim headroom', function (): void {
    $server = new WireFixture;
    $originalLimits = app(QueueLimits::class);
    try {
        $f = new ProviderSendFixtures($server);
        // ticketTtlMs=20s при total=4s и cleanup=15s даёт slack=1000ms и dispatchReserve=500ms; slotAt=+800ms не оставляет headroom.
        app()->instance(QueueLimits::class, new QueueLimits(ticketTtlMs: 20_000));
        DB::table('pxm_budgets')->update([
            'tat' => DB::raw("clock_timestamp() + interval '800 milliseconds'"),
            'send_tat' => DB::raw("clock_timestamp() + interval '800 milliseconds'"),
        ]);

        $claim = $f->gate()->claimSend($f->operation, $f->wire);
        $outcome = app(AnalysisSendPolicy::class)->outcome(new AnalysisSendDenied($claim), new ScreeningProgress);

        expect($claim->denial)->toBe(ProviderSendDenial::RateLimit)
            ->and($outcome)->toBeInstanceOf(StageDeferred::class)
            ->and($outcome->reason->value)->toBe('rate_limit')
            ->and(PackageNetworkFacts::permits()->where('state', 'cancelled_before_send')->count())->toBe(1)
            ->and(PackageNetworkFacts::demands()->where('state', 'cancelled')->count())->toBe(1)
            ->and(DB::table('llm_provider_calls')->whereNotNull('send_claimed_at')->count())->toBe(0)
            ->and(app(RequestRepository::class)->get($f->operation->physicalCallId)->outcome)->toBe('not_sent')
            ->and($server->receipts())->toBe([]);
    } finally {
        app()->instance(QueueLimits::class, $originalLimits);
        $server->stop();
    }
});

test('сохраняет код API и статус по физическому запросу без текста отказа', function (): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        $server->respond('/v1beta/models/fixture-model:generateContent',
            '{"error":{"code":429,"status":"RESOURCE_EXHAUSTED","message":"secret-text"}}',
            429, ['Content-Type' => 'application/json'], method: 'POST', replace: true);
        app(StructuredCallExecutor::class)->execute($f->operation, $f->wire, $f->gate());
        $call = DB::table('llm_provider_calls')->where('physical_call_id', $f->operation->physicalCallId)->sole();
        $attempt = DB::table('prc_process_attempts')->find($call->owner_attempt_id);
        expect($call->http_status)->toBe(429)
            ->and($call->failure_code)->toBe('resource_exhausted')
            ->and($attempt->failure_context)->toContain('RESOURCE_EXHAUSTED')->not->toContain('secret-text');
    } finally {
        $server->stop();
    }
});

test('истёкший или освобождённый финансовый резерв при ClaimSend откладывает работу как Financial, а не блокирует конфигурацию', function (): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        DB::table('llm_budget_reservations')
            ->where('id', $f->operation->reservationId)
            ->update(['state' => 'released']);

        $claim = $f->gate()->claimSend($f->operation, $f->wire);
        $outcome = app(AnalysisSendPolicy::class)->outcome(new AnalysisSendDenied($claim), new ScreeningProgress);

        expect($claim->denial)->toBe(ProviderSendDenial::Financial)
            ->and($outcome)->toBeInstanceOf(StageDeferred::class)
            ->and($outcome->reason->value)->toBe('provider_budget')
            ->and(PackageNetworkFacts::permits()->where('state', 'cancelled_before_send')->count())->toBe(1)
            ->and($server->receipts())->toBe([]);
    } finally {
        $server->stop();
    }
});
