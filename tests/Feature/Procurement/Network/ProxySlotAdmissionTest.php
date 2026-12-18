<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\ProxySlotUnavailable;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Network\BrowserProfileCapacity;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;

beforeEach(function (): void {
    config(['process.proxy_pool.slots' => 1, 'process.proxy_pool.aging_seconds' => 15]);
    FinalizeFixtures::authority([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh]);
});

test('первый proxy_wait переживает повтор и старый updated_at, listing обгоняет свежую detail', function (): void {
    $pool = app(ProxyPool::class);
    $holder = ExecutionFixtures::statusWork();
    $pool->acquire(FinalizeFixtures::running($holder));
    $listing = ExecutionFixtures::listingWork();
    $lease = FinalizeFixtures::running($listing);
    $row = DB::table('prc_process_work')->where('id', $listing->value->value);
    expect(fn () => $pool->acquire($lease))->toThrow(ProxySlotUnavailable::class);
    $row->update(['proxy_wait_since' => DB::raw("clock_timestamp() - interval '90 seconds'")]);
    $since = $row->value('proxy_wait_since');
    app(WorkFinalizer::class)->finish($lease, new StageDeferred(DeferralReason::ProxyWait, new RetryAt(new DateTimeImmutable('+3 seconds'))));
    $row->update(['updated_at' => DB::raw("clock_timestamp() - interval '60 seconds'")]);
    $status = collect($pool->status())->sole(fn ($entry) => $entry->string('stage') === 'listing');
    expect($status->int('waiting'))->toBe(1)->and($status->int('oldest_seconds'))->toBeGreaterThanOrEqual(90);

    $detail = FinalizeFixtures::running(ExecutionFixtures::detailWork());
    FinalizeFixtures::expire($holder);
    expect(fn () => $pool->acquire($detail))->toThrow(ProxySlotUnavailable::class);
    $again = FinalizeFixtures::rerun($listing);
    expect($row->value('proxy_wait_since'))->toBe($since);
    $pool->acquire($again);
    expect($row->value('proxy_wait_since'))->toBeNull()
        ->and($row->value('proxy_owner_generation'))->toBe($again->generation);
});

test('пауза старшего конкурента не оставляет свободный слот пустым', function (): void {
    $pool = app(ProxyPool::class);
    $holder = ExecutionFixtures::statusWork();
    $pool->acquire(FinalizeFixtures::running($holder));
    $detail = FinalizeFixtures::running(ExecutionFixtures::detailWork());
    expect(fn () => $pool->acquire($detail))->toThrow(ProxySlotUnavailable::class);
    $listing = FinalizeFixtures::running(ExecutionFixtures::listingWork());
    ExecutionFixtures::setMode('acquisition:stage:detail', ControlMode::Paused);
    FinalizeFixtures::expire($holder);
    $pool->acquire($listing);
    expect($pool->status())->toHaveCount(1)
        ->and($pool->status()[0]->int('running_attempt'))->toBe(1);
});

test('передача браузеру атомарна и при ошибке не оставляет владельца', function (): void {
    $pool = app(ProxyPool::class);
    $work = ExecutionFixtures::listingWork();
    $lease = FinalizeFixtures::running($work);
    $profiles = new BrowserProfileCapacity(1, ['cards']);
    $enqueue = fn () => app(AgeltoBrowseHubTasks::class)->enqueueTextTaskForWork(
        workId: $work->value, platformCode: 'eis', sourceUrl: 'https://example.test/list.csv',
        refererUrl: null, expectedFilename: 'list.csv', routeProfileKey: 'cards', maxBytes: 1024, lease: $lease,
    );
    expect(fn () => $pool->enqueueBrowser($lease, $profiles, function () use ($enqueue): never {
        $enqueue();
        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback')
        ->and($pool->status())->toBeEmpty()
        ->and(DB::table('prc_browsehub_task_links')->where('work_id', $work->value->value)->exists())->toBeFalse();
    $pool->enqueueBrowser($lease, $profiles, $enqueue);
    $status = $pool->status()[0];
    expect($status->int('occupied'))->toBe(1)
        ->and($status->int('bh_pending'))->toBe(1)
        ->and($status->int('running_attempt'))->toBe(0)
        ->and(DB::table('prc_process_work')->where('id', $work->value->value)->value('proxy_owner_generation'))->toBeNull()
        ->and(fn () => $pool->acquire($lease))->toThrow(ProxySlotUnavailable::class);
});

test('очередь занятых браузеров не занимает резерв HTTP даже при старшем listing', function (): void {
    config(['process.proxy_pool.slots' => 4, 'platforms.eis.listing_transport' => 'desktop_browser']);
    $pool = app(ProxyPool::class);
    $browser = FinalizeFixtures::running(ExecutionFixtures::listingWork('platform:eis'));
    $http = FinalizeFixtures::running(ExecutionFixtures::detailWork());
    foreach (range(1, 3) as $index) {
        app(AgeltoBrowseHubTasks::class)->enqueueTextTaskForWork(
            workId: ExecutionFixtures::listingWork()->value, platformCode: 'eis', sourceUrl: "https://example.test/{$index}.csv",
            refererUrl: null, expectedFilename: 'list.csv', routeProfileKey: 'cards', maxBytes: 1024,
        );
    }

    expect(fn () => $pool->enqueueBrowser($browser, new BrowserProfileCapacity(4, ['cards']),
        fn () => throw new LogicException('Browser reservation exceeded.')))->toThrow(ProxySlotUnavailable::class);
    DB::table('prc_process_work')->where('id', $browser->workId->value->value)
        ->update(['proxy_wait_since' => DB::raw("clock_timestamp() - interval '1 minute'")]);
    $pool->acquire($http);
    $status = collect($pool->status())->keyBy(fn ($row) => $row->string('stage'));
    expect($status['detail']->int('running_attempt'))->toBe(1)
        ->and($status['listing']->int('bh_pending'))->toBe(3)
        ->and($status['listing']->int('waiting'))->toBe(1);
});
