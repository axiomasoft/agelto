<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate\Publication;

use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;

/** Сверка записанных значений и связей. Корректность извлечения подтверждается отдельно. */
final class EstimatePublicationReceipt
{
    private const string KEY = 'estimate_publication_v1';

    // PostgreSQL hashes one row at a time. The sorted stream contains only fixed-size digests.
    // Verification and deduplication happen later and have their own independent GC gates.
    private const string SNAPSHOT = <<<'SQL'
        WITH run AS (
            SELECT a.id,a.document_version_id,a.representation_id,encode(a.representation_hash,'hex') AS prepared,
                   encode(a.publication_digest,'hex') AS publication,rep.meta->'position_manifest' AS manifest
            FROM prc_analysis_runs a JOIN prc_document_representations rep ON rep.id=a.representation_id
            WHERE a.id=? AND a.publication_status='published'
        ), headers AS (
            SELECT e.* FROM prc_estimates e JOIN run ON e.analysis_run_id=run.id
        ), items AS (
            SELECT item.* FROM prc_estimate_items item JOIN headers ON item.estimate_id=headers.id
        ), facts AS (
            SELECT 0 AS kind,0 AS id,to_jsonb(run) AS fact FROM run
            UNION ALL SELECT 1,h.id,to_jsonb(h)-ARRAY['verified_at','verified_by','updated_at','duplicate_of_estimate_id']
                FROM headers h
            UNION ALL SELECT 2,t.id,to_jsonb(t) FROM items t
            UNION ALL SELECT 3,r.id,to_jsonb(r) FROM prc_estimate_resources r JOIN items t ON t.id=r.item_id
            UNION ALL SELECT 4,s.id,to_jsonb(s) FROM prc_estimate_sections s JOIN headers h ON h.id=s.estimate_id
            UNION ALL SELECT 5,w.id,to_jsonb(w) FROM prc_estimate_work_types w JOIN headers h ON h.id=w.estimate_id
            UNION ALL SELECT 6,n.id,to_jsonb(n) FROM prc_estimate_totals n JOIN headers h ON h.id=n.estimate_id
        )
        SELECT encode(sha256(string_agg(sha256(convert_to(kind::text||fact::text,'UTF8')), ''::bytea ORDER BY kind,id)),'hex') AS digest
        FROM facts HAVING count(*) FILTER (WHERE kind=2)>0
        SQL;

    public static function recordLocked(string $runId): void
    {
        CallerTransaction::require('Estimate publication receipt');
        $row = LedgerRow::one(self::SNAPSHOT, [$runId]);
        if ($row !== null) {
            (new PipelineRunStateRepository)->insertRunStateIfAbsent($runId, self::KEY,
                json_encode(['sha256' => $row->string('digest')], JSON_THROW_ON_ERROR), ttlDays: null);
        }
    }

    public static function matches(string $runId): bool
    {
        $stored = LedgerRow::one("SELECT payload->>'sha256' AS digest FROM prc_analysis_run_states
            WHERE analysis_run_id=? AND namespace=? AND state_key='' AND locked AND expires_at IS NULL", [$runId, self::KEY]);
        $digest = $stored?->nullableString('digest');

        return $digest !== null && $digest === LedgerRow::one(self::SNAPSHOT, [$runId])?->string('digest');
    }
}
