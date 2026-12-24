<?php

declare(strict_types=1);

use App\Repositories\Procurement\BrowseHub\BrowseHubTaskReadRepository;
use App\Services\Procurement\Network\BrowserProfileCapacity;
use BrowseHub\Application\Sync\WorkstationSyncService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Proxyma\Configuration\ProxymaOptions;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// CLI on a separate pilot. Only aggregate values leave the process.
if (DB::connection()->getDatabaseName() !== 'agelto_clean' || app(ProxymaOptions::class)->audit->recordReads) {
    throw new RuntimeException('Requires agelto_clean with read audit disabled.');
}
DB::statement('SET default_transaction_read_only TO on');
$tasks = app(BrowseHubTaskReadRepository::class);
$sync = app(WorkstationSyncService::class);
$binding = $tasks->appliedProfiles('eis')[0] ?? throw new RuntimeException('No applied EIS profile.');
$pool = $binding->string('route_pool_key');
$sql = 0;
$milliseconds = 0.0;
DB::listen(static function (QueryExecuted $query) use (&$sql, &$milliseconds): void {
    $sql++;
    $milliseconds += $query->time;
});
$state = static fn () => DB::selectOne(<<<'SQL'
    SELECT pg_current_wal_lsn() AS lsn,
           pg_total_relation_size('pxm_audit_events') AS bytes,
           (SELECT count(*) FROM pxm_audit_events WHERE event_kind='read') AS reads,
           (SELECT count(*) FROM pxm_attempts) AS attempts
    SQL);

$eligible = static fn (string $key): int => (int) $sync->checkClaimEligibility(
    $binding->string('workstation_id'), $binding->string('profile_name'), $key,
)['eligible'];
foreach ([
    'capacity' => static fn (): int => BrowserProfileCapacity::forRoute($tasks, $sync, 'eis', $pool, false)->profiles,
    'eligible' => static fn (): int => $eligible($pool),
    'wrong_pool' => static fn (): int => $eligible($pool.'-unknown'),
    'no_capacity' => static fn (): int => BrowserProfileCapacity::forRoute($tasks, $sync, 'eis', $pool.'-unknown', false)->profiles,
] as $path => $run) {
    $run();
    $before = $state();
    $sql = $total = 0;
    $milliseconds = 0.0;
    $latency = [];
    for ($i = 0; $i < 100; $i++) {
        $started = hrtime(true);
        $total += $run();
        $latency[] = (hrtime(true) - $started) / 1e6;
    }
    sort($latency);
    $report = ['path' => $path, 'runs' => 100, 'profiles' => $total, 'queries' => $sql,
        'sql_ms' => round($milliseconds, 2), 'p95_ms' => round($latency[94], 2)];
    $after = $state();
    foreach (['bytes', 'reads', 'attempts'] as $field) {
        $report[$field.'_delta'] = $after->$field - $before->$field;
    }
    $report['cluster_wal_delta'] = DB::scalar('SELECT pg_wal_lsn_diff(?::pg_lsn, ?::pg_lsn)', [$after->lsn, $before->lsn]);
    echo json_encode($report, JSON_THROW_ON_ERROR)."\n";
    if ($report['reads_delta'] !== 0 || $report['attempts_delta'] !== 0) {
        exit(1);
    }
}
