<?php

declare(strict_types=1);

use App\Services\Ops\Checks\Measurements;
use App\Services\Ops\Data\Checker;
use App\Services\Ops\Data\Policy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

it('filters paused purposes, stages, cohorts and pending work in the balance checker', function (): void {
    DB::unprepared(<<<'SQL'
        CREATE TEMP TABLE prc_control_scopes AS
            SELECT 'documents' AS scope_key, 'paused' AS desired_mode
            UNION ALL SELECT 'acquisition:stage:listing', 'paused'
            UNION ALL SELECT 'acquisition:platform:other', 'paused';
        CREATE TEMP TABLE prc_operation_intents AS SELECT 1 AS id, 'pending' AS state, 'detail' AS stage;
        CREATE TEMP TABLE prc_process_work AS
            SELECT gen_random_uuid() AS id, 'detail' AS stage, cohort_key, 'ready' AS state, intent_id,
                   now()-interval '31 min' AS created_at, now()-interval '31 min' AS updated_at,
                   NULL::timestamptz AS due_at, NULL::timestamptz AS lease_until
            FROM (VALUES ('platform:eis',NULL::int),('platform:eis',1),('platform:other',NULL)) w(cohort_key,intent_id);
        SQL);
    $measure = fn () => app(Measurements::class)->collect(Checker::Balance, CarbonImmutable::now(), new Policy, null);
    $checks = $measure();
    expect($checks)->toHaveCount(1)
        ->and($checks[0]->stage)->toBe('detail')
        ->and($checks[0]->metrics['ready'])->toBe(1)
        ->and($checks[0]->diagnostic)->toContain('no_progress_30m');
    DB::statement("INSERT INTO pg_temp.prc_control_scopes VALUES ('system','paused')");
    expect($measure())->toBe([]);
});
