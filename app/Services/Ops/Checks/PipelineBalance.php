<?php

declare(strict_types=1);

namespace App\Services\Ops\Checks;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Ops\PipelineReadRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\Severity;
use App\Services\Ops\Data\Status;
use App\Services\Procurement\Document\AutomaticDownloadPolicy;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Support\Database\SqlRow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use LogicException;

final readonly class PipelineBalance
{
    private const array COUNTERS = [
        'm30', 'h1', 'h24', 'ready', 'ready_s', 'oldest_active_s', 'admitted', 'admitted_s', 'leased', 'leased_s',
        'expired', 'blocked', 'blocked_m30', 'blocked_s', 'deferred', 'deferred_s', 'due', 'overdue_s',
        'max_running', 'max_outstanding', 'parent_running', 'parent_running_limit',
        'parent_outstanding', 'parent_outstanding_limit', 'attempts', 'errors', 'retries', 'waits',
        'bh_failed', 'bh_terminal',
    ];

    public function __construct(private StageRegistry $registry, private DocumentBackpressure $pressure, private AutomaticDownloadPolicy $downloads, private PipelineReadRepository $pipeline) {}

    /** @return list<CheckResult> */
    public function collect(CarbonImmutable $at): array
    {
        $rows = $this->pipeline->stages($at);
        if ($rows === []) {
            return [];
        }
        $output = $this->pipeline->output($at);

        $stages = [];
        $results = [];
        foreach ($rows as $row) {
            $stage = $row->string('stage');
            $m = [];
            foreach (self::COUNTERS as $name) {
                $m[$name] = $row->nullableInt($name) ?? 0;
            }
            if ($row->bool('source_active') && ($stage === 'listing' || $stage === 'detail')) {
                $m['profiles'] = $output->int('profiles');
                $key = $stage === 'listing' ? 'procurements' : 'links';
                $m[$key] = $output->int($key);
            }
            if ($stage === 'download' && $row->bool('source_active') && $output->bool('automatic')) {
                $m['pending_download'] = $output->int('pending_download');
                $m['links_m30'] = $output->int('links');
                $m['source_limit'] = $this->downloads->initialDemandLimit();
                $occupied = array_count_values(DocumentWorkRepository::initialSourceStages($m['source_limit']));
                foreach (['download', 'prepare', 'screening'] as $owner) {
                    $m['slots_'.$owner] = $occupied[$owner] ?? 0;
                }
            }
            $stages[$stage] = $row;
            $expected = $this->registry->handlerVersion(StageCode::from($stage));
            $results[] = self::stage($at, $stage, $m, $row->nullableString('versions'), $expected, $row->nullableString('blocked_reason'));
        }

        if (isset($stages['publication'], $stages['extraction'])) {
            $metrics = [];
            foreach (['estimates_m30', 'estimates_h1', 'estimates_h24', 'procurements_h24'] as $name) {
                $metrics[$name] = $output->int($name);
            }
            $expectedOutput = ($stages['extraction']->nullableInt('m30') ?? 0) > 0 || ($stages['publication']->nullableInt('m30') ?? 0) > 0
                || ($stages['extraction']->nullableInt('oldest_active_s') ?? 0) >= 1800 || ($stages['publication']->nullableInt('oldest_active_s') ?? 0) >= 1800;
            $results[] = self::result($at, 'estimates', $metrics,
                $expectedOutput && $metrics['estimates_m30'] === 0 ? ['no_estimates_30m'] : []);
        }
        if (isset($stages['download']) || isset($stages['prepare'])) {
            $results[] = $this->storage($at, isset($stages['download']), isset($stages['prepare']), $output->bool('automatic'));
        }

        return $results;
    }

    /** @param array<string,int> $m */
    public static function stage(CarbonImmutable $at, string $stage, array $m, ?string $versions, ?string $expected, ?string $blockedReason = null): CheckResult
    {
        $issues = [];
        $demand = $m['ready'] + $m['due'] + $m['admitted'] + $m['leased'];
        $age = max($m['ready_s'], $m['overdue_s'], $m['admitted_s'], $m['leased_s']);
        if ($m['max_running'] === 0 || $m['max_outstanding'] === 0) {
            $issues[] = 'missing_lane';
        } elseif ($m['leased'] > $m['max_running'] || $m['max_outstanding'] < $m['leased'] + $m['admitted']) {
            $issues[] = 'lane_over_capacity';
        }
        if ($m['blocked_m30'] > 0 && $m['m30'] === 0) {
            $issues[] = 'blocked_without_output';
        } elseif ($m['blocked_m30'] >= 20 && $m['blocked_m30'] > $m['m30']) {
            $issues[] = 'blocked_exceed_output';
        }
        if ($m['expired'] > 0) {
            $issues[] = 'expired_lease';
        }
        if ($demand > 0 && $m['m30'] === 0 && max($age, $m['oldest_active_s']) >= 1800) {
            $issues[] = 'no_progress_30m';
        } elseif ($demand > 0 && $age >= 1800) {
            $issues[] = 'queue_age_30m';
        }
        if ($demand > max(100, 10 * $m['max_outstanding'])) {
            $issues[] = 'queue_depth';
        }
        if ($m['attempts'] >= 20 && $m['attempts'] <= $m['errors'] * 10) {
            $issues[] = 'errors_ge_10pct';
        }
        if ($m['attempts'] >= 20 && $m['attempts'] <= $m['retries'] * 5) {
            $issues[] = 'retries_ge_20pct';
        }
        if ($m['bh_failed'] >= 5 && 2 * $m['bh_failed'] >= $m['bh_terminal']) {
            $issues[] = 'browsehub_failures';
        }
        if (($demand > 0 || $m['attempts'] > 0) && ($m['profiles'] ?? 1) === 0) {
            $issues[] = 'no_live_profiles';
        }
        if ($m['m30'] > 0 && ($m['procurements'] ?? $m['links'] ?? 1) === 0) {
            $issues[] = $stage === 'listing' ? 'no_new_procurements' : 'no_document_links';
        }
        if (($m['pending_download'] ?? 0) > 0 && $m['links_m30'] > 0 && $m['m30'] === 0) {
            $issues[] = match (true) {
                $m['source_limit'] === 0 => 'no_source_capacity',
                $m['slots_prepare'] === $m['source_limit'] => 'source_slots_waiting_prepare',
                $m['slots_screening'] === $m['source_limit'] => 'source_slots_waiting_screening',
                default => 'pending_download_without_output',
            };
        }
        if ($expected === null || ($versions !== null && $versions !== $expected)) {
            $issues[] = 'handler_version_mismatch';
        }

        return self::result($at, $stage, $m + [
            'util_pct' => round(100 * $m['leased'] / max(1, $m['max_running']), 1),
            'error_pct' => round(100 * $m['errors'] / max(1, $m['attempts']), 1),
            'retry_pct' => round(100 * $m['retries'] / max(1, $m['attempts']), 1),
            'versions' => $versions, 'expected' => $expected, 'blocked_reason' => $blockedReason,
        ], $issues, $stage);
    }

    private function storage(CarbonImmutable $at, bool $download, bool $prepare, bool $automatic): CheckResult
    {
        $gc = SqlRow::one(<<<'SQL'
            WITH observation AS (SELECT ?::timestamptz AS at)
            SELECT (SELECT count(*) FROM prc_process_runs) runs,
                   count(*) FILTER (WHERE h.handler=? AND h.status='success') blob_gc_h1,
                   coalesce(sum(h.deleted),0) deleted_h1, coalesce(sum(h.failed),0) failed_h1,
                   string_agg(DISTINCT h.handler, ',') FILTER (WHERE h.failed>0 OR h.status='failed') failed_handlers
            FROM observation LEFT JOIN cleanup_handler_runs h ON h.started_at>=at-interval '1 hour' AND h.started_at<at
            SQL, [$at->toISOString(), CleanupHandlerKey::DocumentsBlobs->value]) ?? throw new LogicException('Missing GC aggregate');

        $metrics = $this->pressure->usage() + ['automatic' => $automatic];
        foreach (['runs', 'blob_gc_h1', 'deleted_h1', 'failed_h1'] as $key) {
            $metrics[$key] = $gc->int($key);
        }
        $metrics['failed_handlers'] = $gc->nullableString('failed_handlers');
        $issues = [];
        foreach (['max_downloaded' => 'downloaded', 'max_prepared' => 'prepared', 'download_bytes' => 'durable_reserved_bytes', 'prepare_bytes' => 'durable_reserved_bytes'] as $key => $name) {
            $limit = Config::integer('documents.backpressure.'.$key);
            $metrics[$key] = $limit;
            $enabled = match ($key) {
                'max_downloaded', 'download_bytes' => $download,
                'prepare_bytes' => $prepare,
                default => $download || $prepare,
            };
            if ($enabled && $limit > 0 && $metrics[$name] >= $limit) {
                $issues[] = $key;
            }
        }
        if ($metrics['failed_handlers'] !== null || ($metrics['blob_gc_h1'] === 0 && $metrics['durable_reserved_bytes'] > 0)) {
            $issues[] = 'check_cleanup';
        }

        return self::result($at, 'buffers', $metrics, $issues);
    }

    /**
     * @param  array<string,int|float|string|bool|null>  $metrics
     * @param  list<string>  $issues
     */
    private static function result(CarbonImmutable $at, string $scope, array $metrics, array $issues, ?string $stage = null): CheckResult
    {
        return new CheckResult('T14', 'balance:'.$scope, $at,
            $issues === [] ? Status::Ok : Status::Breach, $issues === [] ? null : Severity::Warning,
            $metrics, $issues === [] ? null : implode(',', $issues), $at->subMinutes(30), $stage);
    }
}
