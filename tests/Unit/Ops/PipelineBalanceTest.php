<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Ops\Checks\PipelineBalance;
use App\Services\Ops\Data\Status;
use App\Services\Procurement\Process\Execution\StageRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

it('keeps an entirely paused pipeline quiet without reading further metrics', function (): void {
    DB::shouldReceive('select')->once()->andReturn([]);
    expect(app(PipelineBalance::class)->collect(CarbonImmutable::now()))->toBe([]);
});

it('separates normal waits and old blocked history from current SLO violations', function (array $changes, ?string $alarm): void {
    $sample = $changes + [
        'max_running' => 4, 'max_outstanding' => 8, 'ready' => 0, 'due' => 0, 'leased' => 0, 'admitted' => 0,
        'ready_s' => 0, 'oldest_active_s' => 0, 'overdue_s' => 0, 'leased_s' => 0, 'admitted_s' => 0, 'expired' => 0,
        'blocked' => 200, 'blocked_m30' => 0, 'attempts' => 20, 'waits' => 20, 'errors' => 0, 'retries' => 0,
        'm30' => 0, 'bh_failed' => 0, 'bh_terminal' => 0,
    ];
    $result = PipelineBalance::stage(CarbonImmutable::now(), 'detail', $sample, 'v1', 'v1');
    expect($result->status)->toBe($alarm === null ? Status::Ok : Status::Breach)
        ->and($result->diagnostic)->toBe($alarm);
})->with([
    [[], null],
    [['ready' => 1, 'ready_s' => 1799], null],
    [['ready' => 1, 'ready_s' => 1800], 'no_progress_30m'],
    [['due' => 1, 'overdue_s' => 1800, 'm30' => 1], 'queue_age_30m'],
    [['due' => 1, 'overdue_s' => 5, 'oldest_active_s' => 1800], 'no_progress_30m'],
    [['ready' => 101], 'queue_depth'],
    [['expired' => 1], 'expired_lease'],
    [['blocked_m30' => 1], 'blocked_without_output'],
    [['errors' => 2, 'attempts' => 19], null],
    [['errors' => 2], 'errors_ge_10pct'],
    [['errors' => 4, 'retries' => 4], 'errors_ge_10pct,retries_ge_20pct'],
    [['bh_failed' => 5, 'bh_terminal' => 10], 'browsehub_failures'],
    [['pending_download' => 100, 'links_m30' => 1, 'source_limit' => 4, 'slots_prepare' => 4], 'source_slots_waiting_prepare'],
    [['profiles' => 0], 'no_live_profiles'],
    [['links' => 0, 'm30' => 5], 'no_document_links'],
]);

it('checks estimates with extraction throughput even if the ready queue has drained', function (int $count, Status $expected): void {
    $registry = app(StageRegistry::class);
    foreach ([StageCode::Extraction, StageCode::Publication] as $stage) {
        $registry->register($stage, 'current');
    }
    $base = ['source_active' => true, 'max_running' => 2, 'max_outstanding' => 4];
    DB::shouldReceive('select')->once()->andReturn([
        (object) ($base + ['stage' => 'extraction', 'm30' => 12, 'versions' => 'old']),
        (object) ($base + ['stage' => 'publication']),
    ]);
    DB::shouldReceive('selectOne')->once()->andReturn((object) [
        'estimates_m30' => $count, 'estimates_h1' => 1, 'estimates_h24' => 10, 'procurements_h24' => 5,
    ]);
    $checks = app(PipelineBalance::class)->collect(CarbonImmutable::now());
    expect($checks[0]->diagnostic)->toBe('handler_version_mismatch')
        ->and($checks[1]->status)->toBe(Status::Ok)
        ->and($checks[2]->status)->toBe($expected);
})->with([[0, Status::Breach], [1, Status::Ok]]);
