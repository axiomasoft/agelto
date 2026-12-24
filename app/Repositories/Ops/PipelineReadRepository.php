<?php

declare(strict_types=1);

namespace App\Repositories\Ops;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Support\Database\SqlRow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use LogicException;

final class PipelineReadRepository
{
    /** @return list<SqlRow> */
    public function stages(CarbonImmutable $at): array
    {
        $sql = file_get_contents(__DIR__.'/pipeline.sql');
        $source = Config::string('process.balance_platform');

        return SqlRow::all($sql ?: throw new LogicException('Missing pipeline.sql'), [$at->toISOString(), $source, $source, $source]);
    }

    public function output(CarbonImmutable $at): SqlRow
    {
        $intentPending = IntentState::Pending->value;
        $stageDownload = StageCode::Download->value;

        return SqlRow::one(<<<SQL
            WITH observation AS (SELECT ?::timestamptz AS at)
            SELECT (SELECT count(*) FROM prc_procurements WHERE created_at>=at-interval '30 min' AND created_at<at) procurements,
                   (SELECT count(*) FROM prc_procurement_documents WHERE observed_at>=at-interval '30 min' AND observed_at<at AND removed_at IS NULL) links,
                   (SELECT count(*) FROM bh_profile_bindings b JOIN bh_workstations w ON w.id=b.workstation_id
                    WHERE w.enabled AND w.last_seen_at>=at-interval '5 min' AND b.apply_status='applied'
                      AND b.namespace=? AND b.applied_generation=b.desired_generation) profiles,
                   (SELECT count(*) FROM prc_operation_intents WHERE stage='{$stageDownload}' AND state='{$intentPending}') pending_download,
                   EXISTS (SELECT FROM prc_settings WHERE "group"='pipeline_concurrency'
                          AND name='auto_analysis_enabled' AND payload::text='true') automatic,
                   count(*) FILTER (WHERE e.created_at>=at-interval '30 min') estimates_m30,
                   count(*) FILTER (WHERE e.created_at>=at-interval '1 hour') estimates_h1,
                   count(e.id) estimates_h24, count(DISTINCT e.procurement_id) procurements_h24
            FROM observation LEFT JOIN prc_estimates e ON e.created_at>=at-interval '1 day' AND e.created_at<at
            GROUP BY at
            SQL, [$at->toISOString(), Config::string('process.balance_platform')]) ?? throw new LogicException('Missing pipeline output');
    }

    public function cleanupSummary(CarbonImmutable $at): SqlRow
    {
        return SqlRow::one(<<<'SQL'
            WITH observation AS (SELECT ?::timestamptz AS at)
            SELECT (SELECT count(*) FROM prc_process_runs) runs,
                   count(*) FILTER (WHERE h.handler=? AND h.status='success') blob_gc_h1,
                   coalesce(sum(h.deleted),0) deleted_h1, coalesce(sum(h.failed),0) failed_h1,
                   string_agg(DISTINCT h.handler, ',') FILTER (WHERE h.failed>0 OR h.status='failed') failed_handlers
            FROM observation LEFT JOIN cleanup_handler_runs h ON h.started_at>=at-interval '1 hour' AND h.started_at<at
            SQL, [$at->toISOString(), CleanupHandlerKey::DocumentsBlobs->value]) ?? throw new LogicException('Missing GC aggregate');
    }
}
