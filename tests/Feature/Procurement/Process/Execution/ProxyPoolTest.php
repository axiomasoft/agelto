<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Exceptions\Procurement\Process\ProxySlotUnavailable;
use App\Repositories\Procurement\Proxy\ProxyPoolRepository;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;

test('приоритет, старение и потеря владельца общего слота прокси', function (): void {
    config(['process.proxy_pool.slots' => 1]);
    FinalizeFixtures::authority([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh]);
    $pool = app(ProxyPool::class);
    $first = ExecutionFixtures::statusWork();
    $lease = FinalizeFixtures::running($first);
    $pool->acquire($lease);
    $pool->acquire($lease);
    $listing = ExecutionFixtures::listingWork();
    $slow = FinalizeFixtures::running($listing);
    $detail = ExecutionFixtures::detailWork();
    $fast = FinalizeFixtures::running($detail);
    expect(fn () => $pool->acquire($slow))->toThrow(ProxySlotUnavailable::class)
        ->and(fn () => $pool->acquire($fast))->toThrow(ProxySlotUnavailable::class)
        ->and(app(ProxyPoolRepository::class)->status())->toHaveCount(3);
    FinalizeFixtures::expire($first);
    expect(fn () => $pool->acquire($lease))->toThrow(LeaseLost::class)
        ->and(fn () => $pool->acquire($slow))->toThrow(ProxySlotUnavailable::class);
    DB::update("UPDATE prc_process_work SET proxy_wait_since = clock_timestamp() - interval '1 minute' WHERE id=?", [$listing->value->value]);
    expect(fn () => $pool->acquire($fast))->toThrow(ProxySlotUnavailable::class);
    $pool->acquire($slow);
    expect(DB::table('prc_process_work')->where('id', $listing->value->value)->value('proxy_owner_generation'))->toBe($slow->generation);
});

test('ожидание переживает отсрочку, но просроченная попытка не удерживает очередь до прихода reconciler', function (): void {
    config(['process.proxy_pool.slots' => 1]);
    FinalizeFixtures::authority([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh]);
    $pool = app(ProxyPool::class);
    $holder = ExecutionFixtures::statusWork();
    $pool->acquire(FinalizeFixtures::running($holder));
    $detail = ExecutionFixtures::detailWork();
    $priority = FinalizeFixtures::running($detail);
    expect(fn () => $pool->acquire($priority))->toThrow(ProxySlotUnavailable::class);
    $row = DB::table('prc_process_work')->where('id', $detail->value->value);
    $since = $row->value('proxy_wait_since');
    app(WorkFinalizer::class)->finish($priority, new StageDeferred(DeferralReason::ProxyWait, new RetryAt(new DateTimeImmutable('+3 seconds'))));
    $candidate = FinalizeFixtures::running(ExecutionFixtures::listingWork());
    $renewed = FinalizeFixtures::rerun($detail);
    FinalizeFixtures::expire($holder);
    expect($since)->not->toBeNull()
        ->and(fn () => $pool->acquire($candidate))->toThrow(ProxySlotUnavailable::class);
    expect($row->value('proxy_wait_since'))->toBe($since);
    FinalizeFixtures::expire($detail);
    $pool->acquire($candidate);
    $status = app(ProxyPoolRepository::class)->status();
    expect(fn () => $pool->acquire($renewed))->toThrow(LeaseLost::class)
        ->and($status)->toHaveCount(1)
        ->and($status[0]->string('stage'))->toBe('listing')
        ->and($status[0]->int('occupied'))->toBe(1)
        ->and($status[0]->int('waiting'))->toBe(0);
});

test('истечение аренды во время ожидания блокировки пула откатывает постановку и выдачу', function (): void {
    FinalizeFixtures::authority([StageCode::Listing]);
    $work = ExecutionFixtures::listingWork();
    $lease = FinalizeFixtures::running($work);
    DB::listen(static function (QueryExecuted $query) use ($work): void {
        if (str_contains($query->sql, 'pg_advisory_xact_lock') && str_contains($query->sql, 'prc_proxy_pool')) {
            FinalizeFixtures::expire($work);
        }
    });

    expect(fn () => app(ProxyPool::class)->acquire($lease))->toThrow(LeaseLost::class);
    $row = DB::table('prc_process_work')->find($work->value->value);
    expect($row->proxy_wait_since)->toBeNull()->and($row->proxy_owner_generation)->toBeNull();
});

test('переход работы из proxy_wait в другую причину очищает proxy_wait_since, а status скрывает устаревшие ожидания', function (): void {
    config(['process.proxy_pool.slots' => 1]);
    FinalizeFixtures::authority([StageCode::Listing, StageCode::Detail]);
    $pool = app(ProxyPool::class);
    $holder = FinalizeFixtures::running(ExecutionFixtures::listingWork());
    $pool->acquire($holder);

    $detail = ExecutionFixtures::detailWork();
    $waiter = FinalizeFixtures::running($detail);
    expect(fn () => $pool->acquire($waiter))->toThrow(ProxySlotUnavailable::class)
        ->and(DB::table('prc_process_work')->where('id', $detail->value->value)->value('proxy_wait_since'))->not->toBeNull();

    app(WorkFinalizer::class)->finish($waiter, new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(new DateTimeImmutable('+60 seconds'))));
    expect(DB::table('prc_process_work')->where('id', $detail->value->value)->value('proxy_wait_since'))->toBeNull();

    $staleWork = ExecutionFixtures::detailWork();
    $stale = FinalizeFixtures::running($staleWork);
    expect(fn () => $pool->acquire($stale))->toThrow(ProxySlotUnavailable::class);
    app(WorkFinalizer::class)->finish($stale, new StageDeferred(DeferralReason::ProxyWait, new RetryAt(new DateTimeImmutable('+3 seconds'))));
    DB::update("UPDATE prc_process_work SET updated_at = clock_timestamp() - interval '31 seconds' WHERE id = ?", [$staleWork->value->value]);
    $status = collect(app(ProxyPoolRepository::class)->status())->keyBy(static fn ($row): string => $row->string('stage'));
    expect($status->has('detail'))->toBeFalse();
});
