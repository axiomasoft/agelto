<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Process\Work\AdmissionRepository;
use App\Services\Procurement\Document\DocumentFeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;

pest()->group('pipeline-liveness', 'admission-fairness');

test('страницы detail не теряют работы на границе возраста и приоритета', function (string $cohort): void {
    config(['process.admission.candidate_limit' => 2]);
    ExecutionFixtures::authority([StageCode::Detail]);
    $works = [];
    foreach ([[1300, 100], [1200, 50], [1100, 10], [50, 80], [40, 10], [30, 10], [20, 50]] as [$age, $priority]) {
        $work = ExecutionFixtures::detailWork($cohort, $priority);
        ExecutionFixtures::age($work, $age);
        $works[] = $work;
    }
    $admission = app(AdmissionRepository::class);
    $cursor = null;
    $seen = [];
    foreach ([2, 2, 2, 1] as $expected) {
        $page = $admission->candidates(StageCode::Detail, $cohort, $cursor);
        expect($page)->toHaveCount($expected);
        array_push($seen, ...$page);
    }
    expect($cursor)->toBeNull()
        ->and($seen)->toEqual($cohort === 'manual' ? $works : [
            $works[0], $works[1], $works[2], $works[4], $works[5], $works[6], $works[3],
        ]);
})->with(['manual', 'platform:eis']);

test('выборка detail использует индекс возраста и приоритета без сортировки всего накопленного потока', function (): void {
    ExecutionFixtures::authority([StageCode::Detail]);
    ExecutionFixtures::detailWork('platform:eis');
    $repository = app(AdmissionRepository::class);
    $queries = DB::pretend(fn () => $repository->candidates(StageCode::Detail, 'platform:eis'));
    $query = $queries[array_key_last($queries)];
    // На маленькой фикстуре проверяем доступность путей, а не стоимость или время в CI.
    DB::statement('SET LOCAL enable_seqscan = off');
    DB::statement('SET LOCAL enable_bitmapscan = off');
    DB::statement('SET LOCAL enable_sort = off');
    $plan = implode("\n", array_column(DB::select('EXPLAIN (COSTS OFF) '.$query['query']), 'QUERY PLAN'));
    expect($plan)->toContain('prc_process_work_fairness_idx', 'prc_work_priority_idx')
        ->toMatch('/Index Cond: .*created_at <=/');
});

test('пустые выборки DocumentFeeder оставляют точки heartbeat вне транзакций producer', function (): void {
    $steps = [];
    $level = DB::transactionLevel();
    DB::listen(static function (QueryExecuted $query) use (&$steps): void {
        if (str_contains($query->sql, 'FROM prc_process_work w JOIN prc_documents d')) {
            $steps[] = 'orphans';
        } elseif (str_contains($query->sql, 'FROM prc_documents d') && str_contains($query->sql, 'i.subject_id=d.id::text')) {
            $steps[] = 'pending';
        }
    });
    app(DocumentFeeder::class)->reconcile(static function (bool $interruptible = false) use (&$steps, $level): void {
        expect(DB::transactionLevel())->toBe($level);
        if ($interruptible) {
            $steps[] = 'heartbeat';
        }
    });
    expect(implode(' ', $steps))->toContain('orphans heartbeat pending');
});

test('поиск ручных загрузок использует частичный индекс вместо обхода истории запусков для каждого документа', function (): void {
    $repository = app(DocumentWorkRepository::class);
    $queries = DB::pretend(fn () => $repository->pendingManualDownloadDocumentIds());
    $query = $queries[array_key_last($queries)];

    DB::statement('SET LOCAL enable_seqscan = off');
    $plan = implode("\n", array_column(DB::select('EXPLAIN (COSTS OFF) '.$query['query']), 'QUERY PLAN'));

    expect($plan)->toMatch('/prc_(runs_manual_gc|retention_manual)_idx/')
        ->not->toContain('Seq Scan on prc_process_runs');
});
