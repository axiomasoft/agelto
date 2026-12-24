<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\ProxySlotUnavailable;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Network\BrowserProfileCapacity;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\DocumentFeederFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('document-processing', 'admission-fairness', 'sustained-workload');
beforeEach(function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});
afterEach(function (): void {
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

test('два feeder W10 W20 ограничивают reservations трёх cohorts и running C без Redis authority', function (int $width): void {
    $limits = ['max_outstanding' => $width, 'max_running' => 10, 'low_watermark' => intdiv($width, 2), 'refill_max' => intdiv($width, 2)];
    FinalizeFixtures::authority([StageCode::Screening], ['analysis' => $limits, 'analysis.screening' => $limits]);
    DB::table('prc_process_lanes')
        ->whereIn('lane_key', ['analysis', 'analysis.screening'])
        ->update($limits);
    foreach (['analysis', 'analysis.screening'] as $laneKey) {
        $lane = DB::table('prc_process_lanes')->where('lane_key', $laneKey)->sole();
        expect([$lane->max_outstanding, $lane->max_running, $lane->low_watermark, $lane->refill_max])
            ->toBe([$limits['max_outstanding'], $limits['max_running'], $limits['low_watermark'], $limits['refill_max']]);
    }
    foreach (['manual', 'platform:aaa', 'platform:bbb'] as $cohort) {
        for ($i = 0; $i < $width; $i++) {
            DocumentFeederFixtures::analysis($cohort);
        }
    }
    $workers = [];
    foreach (['one', 'two'] as $name) {
        $workers[$name] = sprintf('config(["process.lanes" => %s]);
            \Tests\Support\ProcessCore\DocumentFeederFixtures::bindAnalysis();
            $sum=0; for ($i=0;$i<4;$i++) { $sum+=app(\App\Services\Procurement\Process\Execution\WorkFeeder::class)->tick("analysis"); }
            return ["granted"=>$sum,"pid"=>\Illuminate\Support\Facades\DB::selectOne("SELECT pg_backend_pid() AS pid")->pid];',
            var_export(config('process.lanes'), true));
    }
    // Each process reconstructs policy from its testing config and uses independent PG connections.
    $result = ConcurrentTransactions::concurrently($workers);
    expect($result['one']['pid'])->not->toBe($result['two']['pid'])
        ->and($result['one']['granted'] + $result['two']['granted'])->toBe($width)
        ->and(ExecutionFixtures::laneCounts('analysis')['outstanding'])->toBe($width)
        ->and(ExecutionFixtures::laneCounts('analysis.screening')['outstanding'])->toBe($width)
        ->and(DB::table('prc_admission_groups')->where('state', 'admitted')->count())->toBe($width);
    $cohorts = DB::table('prc_process_work')->where('state', 'admitted')->selectRaw('cohort_key,count(*) AS total')->groupBy('cohort_key')->pluck('total', 'cohort_key');
    expect($cohorts)->toHaveCount(3)->and(max($cohorts->all()))->toBeLessThanOrEqual((int) ceil($width / 2));
    $claimed = 0;
    foreach (DB::table('prc_process_work')->where('state', 'admitted')->get() as $row) {
        $id = new WorkId(new ProcessUuid($row->id));
        $claimed += (int) (app(WorkStoreRepository::class)->claim($id, ExecutionFixtures::delivery($id))->lease !== null);
    }
    expect($claimed)->toBe(10)->and(ExecutionFixtures::laneCounts('analysis')['running'])->toBe(10)
        ->and(ExecutionFixtures::laneCounts('analysis.screening')['running'])->toBe(10)
        ->and(DB::table('prc_process_outbox')->where('kind', 'work_wake')->count())->toBeGreaterThanOrEqual($width)
        ->and(DB::table('pxm_attempts')->count())->toBe(0);
})->with([10, 20]);

test('age900 сохраняет старый analysis перед новым ingress внутри выбранного cohort', function (): void {
    FinalizeFixtures::authority([StageCode::Screening], ['analysis' => ['refill_max' => 1]]);
    DB::table('prc_process_lanes')
        ->where('lane_key', 'analysis')
        ->update(['refill_max' => 1]);
    expect(DB::table('prc_process_lanes')->where('lane_key', 'analysis')->value('refill_max'))->toBe(1);
    $old = DocumentFeederFixtures::analysis('manual');
    ExecutionFixtures::age($old, 1000);
    $new = DocumentFeederFixtures::analysis('manual');
    DB::table('prc_process_work')->where('id', $old->value->value)->update(['priority' => 1]);
    DB::table('prc_process_work')->where('id', $new->value->value)->update(['priority' => 999]);
    expect(app(WorkFeeder::class)->tick('analysis'))->toBe(1)
        ->and(ExecutionFixtures::work($old)->state)->toBe('admitted')
        ->and(ExecutionFixtures::work($new)->state)->toBe('ready');
});

test('два document producers атомарно activate один intent и создают один missing prepare', function (): void {
    $doc = DocumentStorageFixtures::document();
    $revision = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null),
        DocumentStorageFixtures::upload('immutable source', DocumentStorageFixtures::domain()));
    $intent = LedgerFixtures::uuid();
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeIntent($intent,
        LedgerFixtures::hash('pending'), StageCode::Download,
        new SubjectKey(SubjectKind::Document, $doc->id),
        LedgerFixtures::hash('semantic'), LedgerFixtures::hash('access'),
        1, $revision->head->generation, IntentState::Pending));
    $body = 'return ["created" => app(\\App\\Services\\Procurement\\Document\\DocumentFeeder::class)->reconcile(),
        "pid" => \\Illuminate\\Support\\Facades\\DB::selectOne("SELECT pg_backend_pid() AS pid")->pid];';
    $results = ConcurrentTransactions::concurrently(['one' => $body, 'two' => $body]);
    expect($results['one']['pid'])->not->toBe($results['two']['pid'])
        ->and($results['one']['created'] + $results['two']['created'])->toBe(2)
        ->and(DB::table('prc_process_work')->where('stage', 'download')->count())->toBe(1)
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->count())->toBe(1)
        ->and(DB::table('prc_operation_intents')->where('id', $intent->value)->value('state'))->toBe('active')
        ->and(DB::table('prc_process_reservations')->count())->toBe(0)
        ->and(DB::table('pxm_attempts')->count())->toBe(0);
});

/** @param array<string,string> $workers */
function raceAtLedgerLock(array $workers, string $key): array
{
    $name = 'race_'.bin2hex(random_bytes(6));
    $setup = <<<PHP
        pcntl_alarm(25);
        // Fail even when ProcessTransaction would silently retry a 40P01.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class,
            static fn () => throw new \RuntimeException("Unexpected ledger rollback during race"));
        \Illuminate\Support\Facades\DB::unprepared("SET application_name='$name'; SET deadlock_timeout='100ms'; SET lock_timeout='10s'; SET statement_timeout='15s'");
        PHP;
    DB::selectOne('SELECT pg_advisory_lock(hashtextextended(?,0))', [$key]);
    $unlock = static fn () => DB::selectOne('SELECT pg_advisory_unlock(hashtextextended(?,0))', [$key]);
    $released = false;
    try {
        return ConcurrentTransactions::concurrently(array_map(fn ($code) => $setup.$code, $workers), function () use ($name, $unlock, &$released): void {
            $deadline = hrtime(true) + 8_000_000_000;
            do {
                $graph = DB::select("SELECT pid,pg_blocking_pids(pid) blockers FROM pg_stat_activity WHERE application_name=? AND wait_event_type='Lock' AND cardinality(pg_blocking_pids(pid))>0", [$name]);
                if (count($graph) === 2) {
                    $unlock();
                    $released = true;

                    return;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);
            throw new RuntimeException('Contenders did not overlap: '.json_encode($graph));
        });
    } finally {
        if (! $released) {
            $unlock();
        }
    }
}

test('два download конкурируют за последний слот рядом с BrowseHub', function (): void {
    config(['process.proxy_pool.slots' => 2]);
    FinalizeFixtures::authority([StageCode::Listing, StageCode::Detail, StageCode::Download]);
    $pool = app(ProxyPool::class);
    $listing = FinalizeFixtures::running(ExecutionFixtures::listingWork());
    $pool->enqueueBrowser($listing, new BrowserProfileCapacity(1, ['cards']), fn () => app(AgeltoBrowseHubTasks::class)->enqueueTextTaskForWork(
        workId: $listing->workId->value, platformCode: 'eis', sourceUrl: 'https://example.test/list.csv',
        refererUrl: null, expectedFilename: 'list.csv', routeProfileKey: 'cards', maxBytes: 1024, lease: $listing,
    ));
    $holder = FinalizeFixtures::running(DB::transaction(fn () => ExecutionFixtures::detailWork()));
    $pool->acquire($holder);
    $old = DB::transaction(fn () => ExecutionFixtures::detailWork());
    $lease = FinalizeFixtures::running($old);
    expect(fn () => $pool->acquire($lease))->toThrow(ProxySlotUnavailable::class);
    $finalizer = app(WorkFinalizer::class);
    $finalizer->finish($lease, new StageDeferred(DeferralReason::ProxyWait, new RetryAt(new DateTimeImmutable('+1 minute'))));
    $finalizer->finish($holder, FinalizeFixtures::succeeded(StageCode::Detail, 'holder'));
    $admitted = DB::transaction(fn () => ExecutionFixtures::detailWork());
    app(WorkFeeder::class)->tick('acquisition');
    DB::table('prc_process_work')->where('id', $old->value->value)->update([
        'proxy_wait_since' => DB::raw("clock_timestamp() - interval '1 hour'"),
        'due_at' => DB::raw("clock_timestamp() - interval '1 minute'"),
    ]);
    $age = ExecutionFixtures::work($old)->proxy_wait_since;
    foreach (['left', 'right'] as $name) {
        $leases[$name] = FinalizeFixtures::running(DB::transaction(fn () => DocumentFeederFixtures::work(StageCode::Download)));
        $workers[$name] = sprintf('config(["process.proxy_pool.slots"=>2]);
            try {
                app(\App\Services\Procurement\Network\ProxyPool::class)->acquire(\Tests\Support\ProcessCore\FinalizeFixtures::import("%s"));
                return ["won"=>true];
            } catch (\App\Exceptions\Procurement\Process\ProxySlotUnavailable) {return ["won"=>false];}', FinalizeFixtures::export($leases[$name]));
    }
    $result = raceAtLedgerLock($workers, 'prc_proxy_pool');
    expect(array_column($result, 'won'))->toEqualCanonicalizing([true, false])
        ->and(DB::table('prc_process_work')->whereNotNull('proxy_owner_generation')->count())->toBe(1);
    expect(ExecutionFixtures::work($old)->state)->toBe('deferred')
        ->and(ExecutionFixtures::work($old)->proxy_wait_since)->toBe($age)
        ->and(ExecutionFixtures::work($admitted)->state)->toBe('admitted')
        ->and(collect($pool->status())->sum(fn ($row) => $row->int('occupied')))->toBe(2);
    [$winner, $waiting] = $result['left']['won'] ? ['left', 'right'] : ['right', 'left'];
    app(WorkFinalizer::class)->finish($leases[$winner], FinalizeFixtures::succeeded(StageCode::Download, 'first'));
    $pool->acquire($leases[$waiting]);
    expect(ExecutionFixtures::work($leases[$waiting]->workId)->proxy_owner_generation)->toBe($leases[$waiting]->generation);
});

test('tick и адресный wake соблюдают D ≤ 4 и D + prepare + screening ≤ 6', function (): void {
    config(['documents.backpressure.initial_source_buffer' => 2]);
    DetailFixtures::bind();
    FinalizeFixtures::authority([StageCode::Download, StageCode::Prepare, StageCode::Screening]);
    $documents = array_map(fn ($i) => DocumentFeederFixtures::reference("race-$i-".bin2hex(random_bytes(5))), range(1, 7));
    expect(DocumentFeederFixtures::sourceProducer()->reconcile())->toBe(4);
    $start = static function (int $doc) {
        $id = DB::table('prc_process_work')->where('stage', 'download')->where('document_id', $doc)->soleValue('id');

        return FinalizeFixtures::running(new WorkId(new ProcessUuid($id)));
    };
    $downloads = array_map($start, array_slice($documents, 0, 4));
    $race = static function (int $expected, int $active, int $prepare, int $screening): void {
        $before = app(DocumentBackpressure::class)->snapshot(6);
        expect($before->initialDownloads)->toBe($active - $expected)
            ->and(ExecutionFixtures::laneCounts('download')['outstanding'])->toBe($active - $expected);
        // Demand uses try-lock. Release both producers from a separate shared barrier.
        $common = <<<'CODE'
            // These sync workers bootstrap outside Tests\TestCase and run without Horizon.
            config(['documents.backpressure.initial_source_buffer'=>2,
                'documents.backpressure.require_consumers'=>config('queue.default') !== 'sync']);
            \Tests\Support\ProcessCore\DetailFixtures::bind();
            \Tests\Support\ProcessCore\FinalizeFixtures::bind(\App\Enums\Procurement\Process\Core\StageCode::Download);
            $producer=\Tests\Support\ProcessCore\DocumentFeederFixtures::sourceProducer();
            $db=\Illuminate\Support\Facades\DB::class;
            $db::selectOne("SELECT pg_advisory_xact_lock_shared(hashtextextended('source_race',0))");
            return [$producer->reconcile()];
            CODE;
        $results = raceAtLedgerLock(['first' => $common, 'second' => $common], 'source_race');
        expect(array_sum(array_column($results, 0)))->toBe($expected);
        $common = <<<'CODE'
            // These sync workers bootstrap outside Tests\TestCase and run without Horizon.
            config(['documents.backpressure.initial_source_buffer'=>2,
                'documents.backpressure.require_consumers'=>config('queue.default') !== 'sync']);
            \Tests\Support\ProcessCore\FinalizeFixtures::bind(\App\Enums\Procurement\Process\Core\StageCode::Download);
            $db=\Illuminate\Support\Facades\DB::class;
            $feeder=app(\App\Services\Procurement\Process\Execution\WorkFeeder::class);
            $ids=$db::table('prc_process_work')->where('stage','download')->whereIn('state',['running','ready'])->pluck('id')
                ->map(fn($id)=>new \App\Dto\Procurement\Process\Primitives\WorkId(new \App\Dto\Procurement\Process\Primitives\ProcessUuid($id)))->all();
            $db::selectOne("SELECT pg_advisory_xact_lock_shared(hashtextextended('source_race',0))");
            CODE;
        $results = raceAtLedgerLock([
            'tick' => $common.'return [$feeder->tick("download")];',
            'wake' => $common.'return [$feeder->admitTargeted("download",$ids)];',
        ], 'source_race');
        $snapshot = app(DocumentBackpressure::class)->snapshot(6);
        expect(array_sum(array_column($results, 0)))->toBe($expected)
            ->and($snapshot->initialOccupied)->toBe($active + $prepare + $screening)
            ->and([$snapshot->initialDownloads, $snapshot->initialPreparing, $snapshot->initialScreening])->toBe([$active, $prepare, $screening])
            ->and(ExecutionFixtures::laneCounts('download')['outstanding'])->toBe($active);
    };
    $race(0, 4, 0, 0);
    $finalizer = app(WorkFinalizer::class);
    foreach ([StageCode::Prepare, StageCode::Screening, StageCode::Prepare] as $i => $stage) {
        $finalizer->finish($downloads[$i], FinalizeFixtures::succeeded(StageCode::Download, "download-$i"));
        DB::table('prc_documents')->where('id', $documents[$i])->increment('head_generation');
        $buffer[$i] = FinalizeFixtures::running(DB::transaction(fn () => DocumentFeederFixtures::work($stage, $documents[$i])));
        expect(ExecutionFixtures::work($buffer[$i]->workId)->document_version_id)
            ->toBe(DB::table('prc_documents')->where('id', $documents[$i])->soleValue('current_version_id'));
        if ($i < 2) {
            $race(1, 4, 1, $i);
            $start($documents[4 + $i]);
        }
    }
    $race(0, 3, 2, 1);
    $finalizer->finish($buffer[0], FinalizeFixtures::succeeded(StageCode::Prepare, 'drain'));
    $race(1, 4, 1, 1);
    $start($documents[6]);
    expect(DB::table('prc_process_work')->where('stage', 'download')->pluck('document_id')->all())->toEqualCanonicalizing($documents);
});
