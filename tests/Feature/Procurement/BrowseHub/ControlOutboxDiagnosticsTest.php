<?php

declare(strict_types=1);

use App\Repositories\Procurement\BrowseHub\BrowseHubTaskRepository;
use App\Services\Procurement\Process\Diagnostics\ProcessDiagnosticsInspector;
use App\Services\Procurement\Process\Diagnostics\ProcessLedgerInspector;
use BrowseHub\Database\SchemaTables;
use Illuminate\Support\Facades\DB;

test('диагностика bh_control_outbox возвращает null и без предупреждений на пустой очереди или выключенном push', function (): void {
    $table = SchemaTables::table('control_outbox');
    DB::table($table)->delete();

    config([
        'browsehub.centrifugo.push_enabled' => true,
        'services.desktop_centrifugo.push_enabled' => true,
    ]);

    $repository = app(BrowseHubTaskRepository::class);
    $inspector = app(ProcessLedgerInspector::class);

    expect($repository->oldestControlOutboxAgeSeconds())->toBeNull()
        ->and($repository->controlOutboxBacklog())->toBe(['oldest_age_seconds' => null, 'pending_count' => 0])
        ->and($inspector->staleControlOutbox())->toBe([]);

    DB::table($table)->insert([
        'method' => 'publish',
        'payload' => json_encode(['channel' => 'browsehub:ws-1', 'data' => ['type' => 'ping']], JSON_THROW_ON_ERROR),
        'partition' => 0,
        'created_at' => DB::raw("clock_timestamp() - interval '600 seconds'"),
    ]);

    config([
        'browsehub.centrifugo.push_enabled' => false,
        'services.desktop_centrifugo.push_enabled' => false,
    ]);

    expect($repository->oldestControlOutboxAgeSeconds())->toBeGreaterThanOrEqual(590)
        ->and($inspector->staleControlOutbox())->toBe([]);
});

test('диагностика bh_control_outbox предупреждает с oldest_age_seconds и pending_count при устаревших строках', function (): void {
    $table = SchemaTables::table('control_outbox');
    DB::table($table)->delete();

    config([
        'browsehub.centrifugo.push_enabled' => true,
        'services.desktop_centrifugo.push_enabled' => false,
    ]);

    DB::table($table)->insert([
        'method' => 'publish',
        'payload' => json_encode(['channel' => 'browsehub:ws-1', 'data' => ['type' => 'wake']], JSON_THROW_ON_ERROR),
        'partition' => 0,
        'created_at' => DB::raw("clock_timestamp() - interval '60 seconds'"),
    ]);

    $inspector = app(ProcessLedgerInspector::class);
    expect($inspector->staleControlOutbox())->toBe([]);

    DB::table($table)->insert([
        'method' => 'publish',
        'payload' => json_encode(['channel' => 'browsehub:ws-2', 'data' => ['type' => 'wake']], JSON_THROW_ON_ERROR),
        'partition' => 0,
        'created_at' => DB::raw("clock_timestamp() - interval '450 seconds'"),
    ]);

    $findings = $inspector->staleControlOutbox();

    expect($findings)->toHaveKey('stale_control_outbox')
        ->and($findings['stale_control_outbox'])->toContain('oldest_age_seconds=')
        ->and($findings['stale_control_outbox'])->toContain('pending_count=2')
        ->and(app(ProcessDiagnosticsInspector::class)->inspectAll())->toHaveKey('stale_control_outbox');
});
