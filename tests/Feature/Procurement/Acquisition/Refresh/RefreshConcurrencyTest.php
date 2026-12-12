<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\ConcurrentTransactions;

test('two schedulers allocate one due status cycle under the same real PostgreSQL head lock', function (): void {
    $existingPlatformIds = DB::table('prc_platforms')->where('code', 'eis')->pluck('id')->all();
    $result = ConcurrentTransactions::execute(<<<'PHP'
\Tests\Support\ProcessCore\ExecutionFixtures::truncateLedger();
$registry=null;
$platform=null;
try {
    \Tests\Support\ProcessCore\DetailFixtures::bind();
    $platform = \App\Models\Procurement\Platform\Platform::query()->firstOrCreate(
        ['code' => 'eis'],
        ['name' => 'Единая информационная система', 'base_url' => 'https://zakupki.gov.ru', 'is_active' => true, 'is_public' => true],
    );
    $registry = \App\Models\Procurement\Platform\Registry::factory()->for($platform)->create();
    $f=\Tests\Support\ProcessCore\DetailFixtures::work($registry);
    app(\App\Services\Procurement\Process\Execution\WorkFinalizer::class)->finish(\Tests\Support\ProcessCore\FinalizeFixtures::running($f['work']),
        new \App\Dto\Procurement\Process\Outcomes\StageSucceeded(new \App\Dto\Procurement\Acquisition\Detail\DetailResult(
            \Tests\Support\ProcessCore\DetailFixtures::snapshot($f['request'],'attributes'),new \App\Dto\Procurement\Acquisition\Detail\DetailProgress,\App\Enums\Procurement\Platform\SnapshotConsistency::BoundedRevalidated,new DateTimeImmutable)));
    $call='fn()=>app(\App\Repositories\Procurement\Crawler\RefreshRepository::class)->scheduleStatus('.$f['p']->id.')?->value->value';
    $bind='\Tests\Support\ProcessCore\DetailFixtures::bindLocal(); ';
    $results=\Tests\Support\Postgres\ConcurrentTransactions::concurrently([
        'holder'=>$bind.'return ["work"=>\Tests\Support\ProcessCore\FinalizeFixtures::holdUntilWaiter('.$call.')];',
        'waiter'=>$bind.'return ["work"=>\Tests\Support\ProcessCore\FinalizeFixtures::afterHolder('.$call.')];',
    ]);
    return ['created'=>is_string($results['holder']['work']),'duplicate'=>$results['waiter']['work'],
        'cycles'=>\Illuminate\Support\Facades\DB::table('prc_status_refreshes')->count(),
        'work'=>\Illuminate\Support\Facades\DB::table('prc_process_work')->where('stage','status_refresh')->count(),
        'links'=>\Illuminate\Support\Facades\DB::table('prc_process_run_work')->count()];
} finally {
    \Tests\Support\ProcessCore\ExecutionFixtures::truncateLedger();
    \Illuminate\Support\Facades\DB::statement('TRUNCATE prc_procurements CASCADE');
    $registry?->delete();
    if ($platform?->wasRecentlyCreated) {
        $platform->delete();
    }
}
PHP);
    expect($result)->toBe(['created' => true, 'duplicate' => null, 'cycles' => 1, 'work' => 1, 'links' => 1]);
    expect(DB::table('prc_platforms')->where('code', 'eis')->pluck('id')->all())->toBe($existingPlatformIds);
})->group('acquisition-operations');
