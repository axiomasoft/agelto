<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Exceptions\Procurement\Process\ProxySlotUnavailable;
use App\Repositories\Procurement\Proxy\ProxyPoolRepository;
use App\Services\Procurement\Network\ProxyPool;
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
