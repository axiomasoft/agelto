<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\ProxySlotUnavailable;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Network\BrowserProfileCapacity;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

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
    (clone $row)->update(['proxy_wait_since' => DB::raw("clock_timestamp() - interval '90 seconds'")]);
    $since = $row->value('proxy_wait_since');
    app(WorkFinalizer::class)->finish($lease, new StageDeferred(DeferralReason::ProxyWait, new RetryAt(new DateTimeImmutable('+3 seconds'))));
    (clone $row)->update(['updated_at' => DB::raw("clock_timestamp() - interval '60 seconds'")]);
    $status = collect($pool->status())->sole(fn ($entry) => $entry->string('stage') === 'listing');
    expect($status->int('waiting'))->toBe(1)->and($status->int('oldest_seconds'))->toBeGreaterThanOrEqual(90);

    $detail = FinalizeFixtures::running(ExecutionFixtures::detailWork());
    $again = FinalizeFixtures::rerun($listing);
    FinalizeFixtures::expire($holder);
    expect(fn () => $pool->acquire($detail))->toThrow(ProxySlotUnavailable::class);
    expect($row->value('proxy_wait_since'))->toBe($since);
    $pool->acquire($again);
    expect($row->value('proxy_wait_since'))->toBeNull()
        ->and($row->value('proxy_owner_generation'))->toBe($again->generation);
});

test('до claim старшие admitted и deferred с будущим due_at оставляют единственный слот свободным', function (): void {
    $pool = app(ProxyPool::class);
    $listing = FinalizeFixtures::running(ExecutionFixtures::listingWork());
    $admitted = ExecutionFixtures::detailWork();
    app(WorkFeeder::class)->tick('acquisition');
    expect(ExecutionFixtures::work($admitted)->state)->toBe('admitted');
    $future = ExecutionFixtures::detailWork();
    DB::table('prc_process_work')->where('id', $future->value->value)->update([
        'state' => 'deferred', 'reason_code' => 'proxy_wait',
        'due_at' => DB::raw("clock_timestamp() + interval '1 minute'"),
    ]);
    DB::table('prc_process_work')->whereIn('id', [$future->value->value, $admitted->value->value])
        ->update(['proxy_wait_since' => DB::raw("clock_timestamp() - interval '1 hour'")]);

    $pool->acquire($listing);
    $status = collect($pool->status())->keyBy(fn ($row) => $row->string('stage'));
    expect($status['detail']->int('waiting'))->toBe(2)
        ->and($status['listing']->int('running_attempt'))->toBe(1);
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

test('браузерный транспорт ЕИС не занимает резерв HTTP', function (StageCode $stage, string $variable): void {
    $previous = $_SERVER;
    try {
        $_SERVER[$variable] = 'http';
        $direct = require config_path('platforms/eis.php');
        $_SERVER[$variable] = 'desktop_browser';
        $desktop = require config_path('platforms/eis.php');
    } finally {
        $_SERVER = $previous;
    }
    config(['process.proxy_pool.slots' => 4, 'platforms.eis' => $desktop]);
    $pool = app(ProxyPool::class);
    $browser = FinalizeFixtures::running(match ($stage) {
        StageCode::Listing => ExecutionFixtures::listingWork('platform:eis'),
        StageCode::Detail => ExecutionFixtures::detailWork('platform:eis'),
        StageCode::StatusRefresh => ExecutionFixtures::statusWork('platform:eis'),
    });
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
    // При HTTP старший конкурент вправе занять последнее место, при BrowseHub действует резерв.
    config(['platforms.eis' => $direct]);
    expect(fn () => $pool->acquire($http))->toThrow(ProxySlotUnavailable::class);
    config(['platforms.eis' => $desktop]);
    $pool->acquire($http);
    $status = collect($pool->status())->keyBy(fn ($row) => $row->string('stage'));
    expect($status['detail']->int('running_attempt'))->toBe(1)
        ->and($status['listing']->int('bh_pending'))->toBe(3)
        ->and($status[$stage->value]->int('waiting'))->toBe(1);
})->with([
    [StageCode::Listing, 'EIS_LISTING_TRANSPORT'],
    [StageCode::Detail, 'EIS_DETAIL_TRANSPORT'],
    [StageCode::StatusRefresh, 'EIS_DETAIL_TRANSPORT'],
]);

test('отложенные detail и extraction не занимают 16 слотов до получения аренды', function (string $transport): void {
    config(['process.proxy_pool.slots' => 16, 'platforms.eis.detail_transport' => $transport]);
    FinalizeFixtures::authority([StageCode::Download, StageCode::Screening, StageCode::Extraction]);
    $pool = app(ProxyPool::class);
    $detail = FinalizeFixtures::running(ExecutionFixtures::detailWork('platform:eis'));
    $newExtraction = static function (): WorkId {
        $run = AiFixtures::pinScreening(DocumentRepresentation::factory()->create()->id);

        return LedgerFixtures::storeWork(new DocumentExtractionInput($run->id, $run->recipe->hash));
    };
    $extraction = FinalizeFixtures::running($newExtraction());
    $run = AiFixtures::pinScreening(DocumentRepresentation::factory()->create()->id);
    $work = new WorkId(LedgerFixtures::uuid());
    app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $work, input: new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash),
        inputRevision: $run->expectedAnalysisGeneration, intentId: null, cohortKey: 'manual', platformId: null,
        originRunId: null, priority: 100, eventId: LedgerFixtures::uuid(), projectionMessageId: LedgerFixtures::uuid(),
    ));
    $screening = FinalizeFixtures::running($work);
    $input = LedgerFixtures::downloadInput(Document::factory()->create()->id, LedgerFixtures::uuid());
    $download = FinalizeFixtures::running(LedgerFixtures::storeWork($input));

    $waiting = [$newExtraction()->value->value, $newExtraction()->value->value];
    foreach (range(1, 25) as $index) {
        $waiting[] = ExecutionFixtures::detailWork('platform:eis')->value->value;
    }
    DB::table('prc_process_work')->whereIn('id', $waiting)->update([
        'state' => 'deferred', 'reason_code' => 'proxy_wait',
        'proxy_wait_since' => DB::raw("clock_timestamp() - CASE WHEN stage='detail' THEN interval '4500 seconds' ELSE interval '900 seconds' END"),
        'due_at' => DB::raw("clock_timestamp() - interval '10 minutes'"),
    ]);

    foreach ([$extraction, $screening, $download] as $lease) {
        $pool->acquire($lease);
    }
    if ($transport === 'desktop_browser') {
        $pool->enqueueBrowser($detail, new BrowserProfileCapacity(7, ['cards']),
            fn () => app(AgeltoBrowseHubTasks::class)->enqueueTextTaskForWork(
                workId: $detail->workId->value, platformCode: 'eis', sourceUrl: 'https://example.test/card',
                refererUrl: null, expectedFilename: 'card.html', routeProfileKey: 'cards', maxBytes: 1024, lease: $detail,
            ));
    } else {
        $pool->acquire($detail);
    }

    $status = collect($pool->status())->keyBy(fn ($row) => $row->string('stage'));
    expect($status['detail']->int('waiting'))->toBe(25)
        ->and($status['detail']->int('occupied'))->toBe(1)
        ->and($status['detail']->int('bh_pending'))->toBe((int) ($transport === 'desktop_browser'))
        ->and($status['extraction']->int('waiting'))->toBe(2)
        ->and($status['extraction']->int('running_attempt'))->toBe(1)
        ->and($status['screening']->int('running_attempt'))->toBe(1)
        ->and($status['download']->int('running_attempt'))->toBe(1);
})->with(['desktop_browser', 'http']);
