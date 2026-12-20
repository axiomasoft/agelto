<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Enums\Cleanup\CleanupHandlerKey;
use App\Models\Procurement\Procurement;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Repositories\Cleanup\OperationalRetentionRepository;
use App\Repositories\Procurement\Process\Infrastructure\ProcessTransactionTimeoutRepository;
use App\Services\Cleanup\CleanupBudget;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupPolicy;
use App\Services\Cleanup\CleanupRegistry;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\Procurement\Process\Projection\ProjectionFixtures;

function insertBrowseHubTask(string $id, string $status, string $updatedAt): void
{
    $isUploadedOrConsumed = in_array($status, ['uploaded', 'consumed'], true);
    $isLeased = $status === 'leased';
    $workstationId = null;

    if ($isLeased) {
        $workstationId = (string) Str::uuid();
        DB::table('bh_workstations')->insert([
            'id' => $workstationId,
            'name' => 'ws-'.$workstationId,
            'token_hash' => hash('sha256', $workstationId),
            'enabled' => true,
            'created_at' => $updatedAt,
            'updated_at' => $updatedAt,
        ]);
    }

    DB::table('bh_tasks')->insert([
        'id' => $id,
        'consumer_key' => 'agelto-retention-test',
        'consumer_ref' => 'ref-'.$id,
        'idempotency_key' => 'idem-'.$id,
        'operation_kind' => 'fetch_text',
        'target_url' => 'https://example.test/item/'.$id,
        'route_pool_key' => 'default',
        'status' => $status,
        'assigned_workstation_id' => $workstationId,
        'assigned_profile_name' => $isLeased ? 'profile-1' : null,
        'lease_until' => $isLeased ? $updatedAt : null,
        'artifact_ref' => $isUploadedOrConsumed ? 'artifacts/'.$id.'.bin' : null,
        'artifact_sha256' => $isUploadedOrConsumed ? DB::raw("decode('".str_repeat('ab', 32)."', 'hex')") : null,
        'artifact_size_bytes' => $isUploadedOrConsumed ? 128 : null,
        'created_at' => $updatedAt,
        'updated_at' => $updatedAt,
    ]);
}

function insertOperationIntent(string $id, int $procurementId, string $state, string $requestedAt): void
{
    DB::table('prc_operation_intents')->insert([
        'id' => $id,
        'intent_key' => DB::raw("decode('".hash('sha256', 'intent:'.$id)."', 'hex')"),
        'stage' => 'detail',
        'subject_kind' => 'prc_procurements',
        'subject_id' => (string) $procurementId,
        'semantic_policy_hash' => DB::raw("decode('".str_repeat('11', 32)."', 'hex')"),
        'access_policy_hash' => DB::raw("decode('".str_repeat('22', 32)."', 'hex')"),
        'cycle_seq' => 1,
        'expected_head_generation' => 1,
        'state' => $state,
        'requested_at' => $requestedAt,
    ]);
}

function insertDetailSnapshot(int $procurementId, int $revision, string $partKey, string $completeness, string $createdAt): string
{
    $id = (string) Str::uuid();
    DB::table('prc_detail_snapshots')->insert([
        'id' => $id,
        'procurement_id' => $procurementId,
        'input_revision' => $revision,
        'part_key' => $partKey,
        'completeness' => $completeness,
        'result_ref' => json_encode(['ok' => true], JSON_THROW_ON_ERROR),
        'result_ref_schema_version' => 1,
        'source_version' => 'v'.$revision,
        'created_at' => $createdAt,
    ]);

    return $id;
}

test('реестр retention, фасад ops:retention и расписание соответствуют контракту', function (): void {
    expect(config('retention.default_batch_size'))->toBeGreaterThanOrEqual(5000)
        ->and(config('retention.default_batch_size'))->toBeLessThanOrEqual(10000)
        ->and(array_keys(config('retention.tables')))->toBe([
            'prc_admission_groups',
            'prc_storage_reservations',
            'bh_tasks',
            'prc_detail_snapshots',
        ]);

    $registry = app(CleanupRegistry::class);
    expect($registry->operationalTables())->toBe([
        'prc_admission_groups' => CleanupHandlerKey::OperationalAdmissionGroups->value,
        'prc_storage_reservations' => CleanupHandlerKey::OperationalStorageReservations->value,
        'bh_tasks' => CleanupHandlerKey::OperationalBrowseHubTasks->value,
        'prc_detail_snapshots' => CleanupHandlerKey::OperationalDetailSnapshots->value,
    ]);

    // routes/console.php не трогается — сохраняется ровно 2 расписания cleanup:run.
    $cleanupEvents = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains($event->command ?? '', 'cleanup:run'));
    expect($cleanupEvents)->toHaveCount(2);

    $this->artisan('ops:retention --dry-run --apply')->assertExitCode(2);
    $this->artisan('ops:retention --table=prc_process_work --apply')->assertExitCode(2);
    $this->artisan('ops:retention --limit=0')->assertExitCode(2);
});

test('ops:retention --dry-run, --metrics и --apply очищают ровно 4 таблицы, защищают активные данные и идемпотентны', function (): void {
    $now = new DateTimeImmutable('2026-12-20T12:00:00Z');
    $clock = Mockery::mock(ProcessClock::class);
    $clock->allows('dbNow')->andReturn(new DbInstant($now));
    $clock->allows('monotonicNs')->andReturn(100);
    app()->instance(ProcessClock::class, $clock);

    // 1. prc_admission_groups (+ CASCADE prc_process_reservations)
    ['work' => $workExpired] = ProjectionFixtures::workInRun();
    ['work' => $workFresh] = ProjectionFixtures::workInRun();
    ['work' => $workActive] = ProjectionFixtures::workInRun();

    $laneId = (string) Str::uuid();
    DB::table('prc_process_lanes')->insert([
        'id' => $laneId,
        'lane_key' => 'retention:test:'.$laneId,
        'max_outstanding' => 10,
        'max_running' => 5,
        'low_watermark' => 2,
        'refill_max' => 5,
        'policy_version' => 1,
        'fairness_cursor' => '{}',
        'fairness_cursor_schema_version' => 1,
    ]);

    $expiredGroupId = (string) Str::uuid();
    $freshGroupId = (string) Str::uuid();
    $activeGroupId = (string) Str::uuid();
    foreach ([
        [$expiredGroupId, $workExpired->value->value, 'released', $now->modify('-80 hours')->format('c')],
        [$freshGroupId, $workFresh->value->value, 'released', $now->modify('-12 hours')->format('c')],
        [$activeGroupId, $workActive->value->value, 'admitted', null],
    ] as [$groupId, $workId, $state, $releasedAt]) {
        DB::table('prc_admission_groups')->insert([
            'id' => $groupId,
            'work_id' => $workId,
            'dispatch_generation' => 1,
            'required_lane_set_hash' => DB::raw("decode('".str_repeat('aa', 32)."', 'hex')"),
            'state' => $state,
            'version' => 1,
            'admitted_at' => $now->modify('-90 hours')->format('c'),
            'released_at' => $releasedAt,
            'release_reason' => $releasedAt !== null ? 'completed' : null,
        ]);
        DB::table('prc_process_reservations')->insert([
            'admission_group_id' => $groupId,
            'lane_id' => $laneId,
            'work_id' => $workId,
            'stage' => 'listing',
            'state' => $state === 'released' ? 'released' : 'admitted',
        ]);
    }

    // 2. prc_storage_reservations (терминальные >24ч vs свежие, живые блобы и активные + unconfirmed tool)
    Storage::fake('local');
    Storage::fake('p31_tmp');
    config()->set(['documents.disk' => 'local', 'documents.download.disk' => 'local']);
    $domain = DocumentStorageFixtures::domain(1_000_000);

    $cleanedExpired = DocumentStorageFixtures::reservation($domain, 128);
    DB::table('prc_storage_reservations')->where('id', $cleanedExpired->id->value)->update([
        'status' => 'cleaned',
        'cleanup_verified_at' => $now->modify('-30 hours')->format('c'),
        'created_at' => $now->modify('-30 hours')->format('c'),
    ]);

    $transferredNoBlobExpired = DocumentStorageFixtures::reservation($domain, 128);
    DB::table('prc_storage_reservations')->where('id', $transferredNoBlobExpired->id->value)->update([
        'status' => 'transferred',
        'created_at' => $now->modify('-30 hours')->format('c'),
    ]);

    $cleanedFresh = DocumentStorageFixtures::reservation($domain, 128);
    DB::table('prc_storage_reservations')->where('id', $cleanedFresh->id->value)->update([
        'status' => 'cleaned',
        'cleanup_verified_at' => $now->modify('-4 hours')->format('c'),
        'created_at' => $now->modify('-4 hours')->format('c'),
    ]);

    $liveBlobReservation = DocumentStorageFixtures::reservation($domain, 128);
    DB::table('prc_storage_reservations')->where('id', $liveBlobReservation->id->value)->update([
        'status' => 'transferred',
        'created_at' => $now->modify('-48 hours')->format('c'),
    ]);
    DB::table('prc_document_blobs')->insert([
        'id' => $liveBlobReservation->id->value,
        'storage_domain_id' => $domain->value,
        'content_hash' => DB::raw("decode('".hash('sha256', 'keep-blob-body')."', 'hex')"),
        'disk' => $liveBlobReservation->disk,
        'object_key' => $liveBlobReservation->objectKey(),
        'size_bytes' => 128,
        'verified_at' => $now->modify('-48 hours')->format('c'),
    ]);

    $activeReservations = [];
    foreach (['reserved', 'writing', 'staged', 'cleaning'] as $status) {
        $req = DocumentStorageFixtures::reservation($domain, 128);
        DB::table('prc_storage_reservations')->where('id', $req->id->value)->update([
            'status' => $status,
            'created_at' => $now->modify('-72 hours')->format('c'),
        ]);
        $activeReservations[$status] = $req->id->value;
    }

    // S14 I4: unconfirmed tool marker workspace remains untouched alongside its active reservation.
    $unconfirmedWorkspace = PipelineTemporaryFile::createDirectory('retention_unconfirmed_');
    $unconfirmedMarker = $unconfirmedWorkspace.'/tool-test0001.active';
    file_put_contents($unconfirmedMarker, 'unconfirmed');

    // 3. bh_tasks (consumed >14d, failed >30d vs fresh, active statuses & active prc_browsehub_task_links)
    $bhConsumedExpired = (string) Str::uuid();
    $bhConsumedInactiveLink = (string) Str::uuid();
    $bhFailedExpired = (string) Str::uuid();
    $bhConsumedFresh = (string) Str::uuid();
    $bhFailedFresh = (string) Str::uuid();
    $bhConsumedActiveLink = (string) Str::uuid();
    $bhFailedActiveLink = (string) Str::uuid();
    $bhPendingOld = (string) Str::uuid();
    $bhLeasedOld = (string) Str::uuid();
    $bhUploadedOld = (string) Str::uuid();

    insertBrowseHubTask($bhConsumedExpired, 'consumed', $now->modify('-15 days')->format('c'));
    insertBrowseHubTask($bhConsumedInactiveLink, 'consumed', $now->modify('-20 days')->format('c'));
    insertBrowseHubTask($bhFailedExpired, 'failed', $now->modify('-35 days')->format('c'));
    insertBrowseHubTask($bhConsumedFresh, 'consumed', $now->modify('-5 days')->format('c'));
    insertBrowseHubTask($bhFailedFresh, 'failed', $now->modify('-20 days')->format('c'));
    insertBrowseHubTask($bhConsumedActiveLink, 'consumed', $now->modify('-25 days')->format('c'));
    insertBrowseHubTask($bhFailedActiveLink, 'failed', $now->modify('-40 days')->format('c'));
    insertBrowseHubTask($bhPendingOld, 'pending', $now->modify('-45 days')->format('c'));
    insertBrowseHubTask($bhLeasedOld, 'leased', $now->modify('-45 days')->format('c'));
    insertBrowseHubTask($bhUploadedOld, 'uploaded', $now->modify('-45 days')->format('c'));

    ['work' => $bhWork1] = ProjectionFixtures::workInRun();
    ['work' => $bhWork2] = ProjectionFixtures::workInRun();
    ['work' => $bhWork3] = ProjectionFixtures::workInRun();
    DB::table('prc_browsehub_task_links')->insert([
        [
            'task_id' => $bhConsumedInactiveLink,
            'work_id' => $bhWork1->value->value,
            'document_id' => null,
            'task_kind' => 'listing_csv',
            'is_active' => false,
            'created_at' => $now->modify('-20 days')->format('c'),
            'updated_at' => $now->modify('-20 days')->format('c'),
        ],
        [
            'task_id' => $bhConsumedActiveLink,
            'work_id' => $bhWork2->value->value,
            'document_id' => null,
            'task_kind' => 'listing_csv',
            'is_active' => true,
            'created_at' => $now->modify('-25 days')->format('c'),
            'updated_at' => $now->modify('-25 days')->format('c'),
        ],
        [
            'task_id' => $bhFailedActiveLink,
            'work_id' => $bhWork3->value->value,
            'document_id' => null,
            'task_kind' => 'detail_part',
            'is_active' => true,
            'created_at' => $now->modify('-40 days')->format('c'),
            'updated_at' => $now->modify('-40 days')->format('c'),
        ],
    ]);

    // 4. prc_detail_snapshots (>30d non-latest/terminal vs latest published & active intent :request/:reference)
    $procurementA = Procurement::factory()->create();
    $procurementB = Procurement::factory()->create();

    $terminalIntent = (string) Str::uuid();
    $activeIntent = (string) Str::uuid();
    $pendingIntent = (string) Str::uuid();
    insertOperationIntent($terminalIntent, $procurementA->id, 'terminal', $now->modify('-45 days')->format('c'));
    insertOperationIntent($activeIntent, $procurementA->id, 'active', $now->modify('-45 days')->format('c'));
    insertOperationIntent($pendingIntent, $procurementB->id, 'pending', $now->modify('-45 days')->format('c'));

    $snapOldPublishedSuperseded = insertDetailSnapshot($procurementA->id, 1, $terminalIntent.':published', 'complete', $now->modify('-45 days')->format('c'));
    $snapLatestPublishedA = insertDetailSnapshot($procurementA->id, 2, $terminalIntent.':v2:published', 'complete', $now->modify('-35 days')->format('c'));
    $snapOldTerminalRequest = insertDetailSnapshot($procurementA->id, 1, $terminalIntent.':request', 'not_applicable', $now->modify('-45 days')->format('c'));
    $snapOldTerminalReference = insertDetailSnapshot($procurementA->id, 1, $terminalIntent.':reference', 'not_applicable', $now->modify('-45 days')->format('c'));
    $snapFreshPart = insertDetailSnapshot($procurementA->id, 3, $terminalIntent.':1:main', 'complete', $now->modify('-10 days')->format('c'));

    $snapActiveRequest = insertDetailSnapshot($procurementA->id, 4, $activeIntent.':request', 'not_applicable', $now->modify('-45 days')->format('c'));
    $snapActiveReference = insertDetailSnapshot($procurementA->id, 4, $activeIntent.':reference', 'not_applicable', $now->modify('-45 days')->format('c'));
    $snapPendingReference = insertDetailSnapshot($procurementB->id, 1, $pendingIntent.':reference', 'not_applicable', $now->modify('-45 days')->format('c'));
    $snapOnlyPublishedB = insertDetailSnapshot($procurementB->id, 1, $pendingIntent.':published', 'complete', $now->modify('-60 days')->format('c'));

    try {
        // AC-1 + negative: --dry-run deletes 0 rows and reports exact counts + 4 metrics.
        $this->artisan('ops:retention --dry-run')
            ->expectsOutputToContain('dry-run prc_admission_groups operational.admission_groups success eligible=1 deleted=0')
            ->expectsOutputToContain('dry-run prc_storage_reservations operational.storage_reservations success eligible=2 deleted=0')
            ->expectsOutputToContain('dry-run bh_tasks operational.bh_tasks success eligible=3 deleted=0')
            ->expectsOutputToContain('dry-run prc_detail_snapshots operational.detail_snapshots success eligible=3 deleted=0')
            ->expectsOutputToContain('lag_seconds=')
            ->expectsOutputToContain('saturated=')
            ->expectsOutputToContain('oldest_row_age_seconds=')
            ->expectsOutputToContain('table_bytes=')
            ->assertSuccessful();

        expect(DB::table('cleanup_runs')->count())->toBe(0)
            ->and(DB::table('prc_admission_groups')->where('id', $expiredGroupId)->exists())->toBeTrue()
            ->and(DB::table('prc_storage_reservations')->where('id', $cleanedExpired->id->value)->exists())->toBeTrue()
            ->and(DB::table('bh_tasks')->where('id', $bhConsumedExpired)->exists())->toBeTrue()
            ->and(DB::table('prc_detail_snapshots')->where('id', $snapOldPublishedSuperseded)->exists())->toBeTrue();

        // --metrics outputs structured JSON with all 4 metrics for all 4 tables.
        expect(Artisan::call('ops:retention --metrics'))->toBe(0);
        $metricsBefore = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        expect(array_keys($metricsBefore))->toBe([
            'prc_admission_groups',
            'prc_storage_reservations',
            'bh_tasks',
            'prc_detail_snapshots',
        ]);
        foreach ($metricsBefore as $table => $metric) {
            expect($metric)->toHaveKeys(['handler', 'lag_seconds', 'saturated', 'oldest_row_age_seconds', 'table_bytes'])
                ->and($metric['lag_seconds'])->toBeGreaterThan(0, "expected lag > 0 for {$table}")
                ->and($metric['oldest_row_age_seconds'])->toBeGreaterThan(0, "expected oldest_row_age_seconds > 0 for {$table}")
                ->and($metric['table_bytes'])->toBeGreaterThan(0, "expected table_bytes > 0 for {$table}")
                ->and($metric['saturated'])->toBeFalse();
        }

        // AC-1 & AC-2: --apply cleans only eligible rows, cascades prc_process_reservations, protects active/latest rows.
        $this->artisan('ops:retention --apply')
            ->expectsOutputToContain('apply prc_admission_groups operational.admission_groups success eligible=1 deleted=1')
            ->expectsOutputToContain('apply prc_storage_reservations operational.storage_reservations success eligible=2 deleted=2')
            ->expectsOutputToContain('apply bh_tasks operational.bh_tasks success eligible=3 deleted=3')
            ->expectsOutputToContain('apply prc_detail_snapshots operational.detail_snapshots success eligible=3 deleted=3')
            ->assertSuccessful();

        // Verify CleanupPipeline recorded the run history.
        expect(DB::table('cleanup_runs')->count())->toBe(1)
            ->and(DB::table('cleanup_handler_runs')->count())->toBe(4);

        // Verify prc_admission_groups + CASCADE prc_process_reservations.
        expect(DB::table('prc_admission_groups')->where('id', $expiredGroupId)->exists())->toBeFalse()
            ->and(DB::table('prc_process_reservations')->where('admission_group_id', $expiredGroupId)->exists())->toBeFalse()
            ->and(DB::table('prc_admission_groups')->where('id', $freshGroupId)->exists())->toBeTrue()
            ->and(DB::table('prc_process_reservations')->where('admission_group_id', $freshGroupId)->exists())->toBeTrue()
            ->and(DB::table('prc_admission_groups')->where('id', $activeGroupId)->exists())->toBeTrue()
            ->and(DB::table('prc_process_reservations')->where('admission_group_id', $activeGroupId)->exists())->toBeTrue();

        // Verify prc_storage_reservations & S14 I4 protection.
        expect(DB::table('prc_storage_reservations')->where('id', $cleanedExpired->id->value)->exists())->toBeFalse()
            ->and(DB::table('prc_storage_reservations')->where('id', $transferredNoBlobExpired->id->value)->exists())->toBeFalse()
            ->and(DB::table('prc_storage_reservations')->where('id', $cleanedFresh->id->value)->exists())->toBeTrue()
            ->and(DB::table('prc_storage_reservations')->where('id', $liveBlobReservation->id->value)->exists())->toBeTrue()
            ->and(PrepareWorkspace::directoryHasActiveTools($unconfirmedWorkspace))->toBeTrue()
            ->and(file_get_contents($unconfirmedMarker))->toBe('unconfirmed');
        foreach ($activeReservations as $status => $reservationId) {
            expect(DB::table('prc_storage_reservations')->where('id', $reservationId)->exists())
                ->toBeTrue("active storage reservation status={$status} must never be deleted");
        }

        // Verify bh_tasks & active link protection.
        expect(DB::table('bh_tasks')->whereIn('id', [$bhConsumedExpired, $bhConsumedInactiveLink, $bhFailedExpired])->count())->toBe(0)
            ->and(DB::table('bh_tasks')->whereIn('id', [
                $bhConsumedFresh,
                $bhFailedFresh,
                $bhConsumedActiveLink,
                $bhFailedActiveLink,
                $bhPendingOld,
                $bhLeasedOld,
                $bhUploadedOld,
            ])->count())->toBe(7);

        // Verify prc_detail_snapshots & latest published + active intent protection.
        expect(DB::table('prc_detail_snapshots')->whereIn('id', [
            $snapOldPublishedSuperseded,
            $snapOldTerminalRequest,
            $snapOldTerminalReference,
        ])->count())->toBe(0)
            ->and(DB::table('prc_detail_snapshots')->whereIn('id', [
                $snapLatestPublishedA,
                $snapFreshPart,
                $snapActiveRequest,
                $snapActiveReference,
                $snapPendingReference,
                $snapOnlyPublishedB,
            ])->count())->toBe(6);

        // Post-apply metrics show lag_seconds = 0 and saturated = false.
        expect(Artisan::call('ops:retention --metrics'))->toBe(0);
        $metricsAfter = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        foreach ($metricsAfter as $table => $metric) {
            expect($metric['lag_seconds'])->toBe(0, "expected lag = 0 after apply for {$table}")
                ->and($metric['saturated'])->toBeFalse();
        }

        // Idempotency: second --apply deletes 0 rows cleanly.
        $this->artisan('ops:retention --apply')
            ->expectsOutputToContain('apply prc_admission_groups operational.admission_groups success eligible=0 deleted=0')
            ->expectsOutputToContain('apply prc_storage_reservations operational.storage_reservations success eligible=0 deleted=0')
            ->expectsOutputToContain('apply bh_tasks operational.bh_tasks success eligible=0 deleted=0')
            ->expectsOutputToContain('apply prc_detail_snapshots operational.detail_snapshots success eligible=0 deleted=0')
            ->assertSuccessful();
    } finally {
        PipelineTemporaryFile::deleteDirectory($unconfirmedWorkspace);
    }
});

test('ops:retention --table фильтрует целевую таблицу, уважает CleanupBudget, saturated и восстанавливает таймауты', function (): void {
    $now = new DateTimeImmutable('2026-12-20T12:00:00Z');
    $clock = Mockery::mock(ProcessClock::class);
    $clock->allows('dbNow')->andReturn(new DbInstant($now));
    $clock->allows('monotonicNs')->andReturn(100);
    app()->instance(ProcessClock::class, $clock);

    $bh1 = (string) Str::uuid();
    $bh2 = (string) Str::uuid();
    insertBrowseHubTask($bh1, 'consumed', $now->modify('-20 days')->format('c'));
    insertBrowseHubTask($bh2, 'consumed', $now->modify('-21 days')->format('c'));

    // Снижаем batch_limit до 2 -> при 2 просроченных строках метрика saturated = true.
    $policies = app(CleanupPolicyRepository::class);
    $key = CleanupHandlerKey::OperationalBrowseHubTasks->value;
    $policies->save($key, CleanupPolicy::from(['batch_limit' => 2] + $policies->get($key)->toArray()));

    $repo = app(OperationalRetentionRepository::class);
    expect($repo->collectMetrics(['bh_tasks'], $now)['bh_tasks']['saturated'])->toBeTrue();

    // Проверка исчерпанного бюджета времени (CleanupBudget = 0s) и восстановления локальных таймаутов.
    $timeouts = app(ProcessTransactionTimeoutRepository::class);
    $beforeTimeouts = $timeouts->readLocalTimeouts();
    $expiredBudget = new CleanupBudget($clock, 0);
    $budgetResult = $repo->batchDeleteBrowseHubTasks(
        new CleanupContext($now, 336, 2, false, $expiredBudget),
        720,
    );
    expect($budgetResult->reason)->toBe('partial_budget')
        ->and($budgetResult->deleted)->toBe(0)
        ->and($timeouts->readLocalTimeouts())->toBe($beforeTimeouts)
        ->and(DB::table('bh_tasks')->whereIn('id', [$bh1, $bh2])->count())->toBe(2);

    // Точечное применение --table=bh_tasks --limit=1 удаляет ровно 1 строку и не трогает остальные таблицы.
    $this->artisan('ops:retention --table=bh_tasks --limit=1 --apply')
        ->expectsOutputToContain('apply bh_tasks operational.bh_tasks success eligible=1 deleted=1')
        ->doesntExpectOutputToContain('prc_admission_groups')
        ->assertSuccessful();

    expect(DB::table('bh_tasks')->whereIn('id', [$bh1, $bh2])->count())->toBe(1)
        ->and($repo->collectMetrics(['bh_tasks'], $now)['bh_tasks']['saturated'])->toBeFalse();
});

test('миграция operational_retention_tuning создаёт 4 индекса, задаёт fillfactor/autovacuum и чисто откатывается', function (): void {
    $migration = require database_path('migrations/2026_12_20_110000_operational_retention_tuning.php');
    $indexExists = static fn (string $name): bool => (bool) DB::scalar(
        "SELECT EXISTS (SELECT 1 FROM pg_indexes WHERE schemaname = 'public' AND indexname = ?)",
        [$name],
    );
    $admissionOptions = static fn (): ?string => DB::scalar(
        "SELECT reloptions::text FROM pg_class WHERE oid = 'prc_admission_groups'::regclass",
    );

    $expectedIndexes = [
        'prc_admission_groups_retention_released_idx',
        'prc_storage_reservations_retention_terminal_idx',
        'bh_tasks_retention_terminal_idx',
        'prc_detail_snapshots_retention_created_idx',
    ];

    foreach ($expectedIndexes as $name) {
        expect($indexExists($name))->toBeTrue("expected index {$name} after up()");
    }
    expect($admissionOptions())->toContain('fillfactor=75', 'autovacuum_vacuum_scale_factor=0.01');

    $migration->down();
    foreach ($expectedIndexes as $name) {
        expect($indexExists($name))->toBeFalse("expected index {$name} removed after down()");
    }
    expect($admissionOptions())->toBeNull();

    $migration->up();
    foreach ($expectedIndexes as $name) {
        expect($indexExists($name))->toBeTrue("expected index {$name} restored after re-up()");
    }
    expect($admissionOptions())->toContain('fillfactor=75', 'autovacuum_vacuum_scale_factor=0.01');
});
