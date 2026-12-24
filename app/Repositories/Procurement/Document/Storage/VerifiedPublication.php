<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Storage;

use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Enums\Procurement\Document\RetentionMode;
use App\Repositories\Procurement\Estimate\Publication\EstimatePublicationReceipt;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use Illuminate\Support\Facades\Config;

/** Один контракт для оригинала, представления и вложений. v, a и rep относятся к одной версии. */
final class VerifiedPublication
{
    public const string FIELDS = <<<'SQL'
                   a.id AS publication_run_id,
                   CASE WHEN a.publication_status='published' THEN (rep.meta->'position_manifest')::text END AS positions,
                   CASE WHEN a.publication_status='published' THEN (SELECT jsonb_agg(item.analysis_provenance->>'source_anchor' ORDER BY e.id,item.row_index)::text
                       FROM prc_estimates e JOIN prc_estimate_items item ON item.estimate_id=e.id
                       WHERE e.document_version_id=v.id AND e.analysis_run_id=a.id) END AS anchors
        SQL;

    public static function completeAnchors(LedgerRow $row): bool
    {
        $raw = json_decode($row->nullableString('positions') ?? 'null', true);
        $manifest = PositionManifest::fromMeta(['position_manifest' => $raw], $row->string('repr_hash'));
        $anchors = json_decode($row->nullableString('anchors') ?? 'null', true);
        if ($manifest === null || $manifest->confidence !== 'exact' || ! is_array($anchors) || ! array_is_list($anchors)
            || count($anchors) !== count($manifest->entries)) {
            return false;
        }

        $strings = array_values(array_filter($anchors, 'is_string'));

        return count(array_unique($strings)) === count($anchors)
            && $manifest->missing($strings, windowed: true) === []
            && EstimatePublicationReceipt::matches($row->string('publication_run_id'));
    }

    public static function predicate(BlobRetentionPolicy $policy): string
    {
        $strict = Config::boolean('intel.ir.enabled') ? 'TRUE' : 'FALSE';
        $hours = max(0, $policy->ttlHours ?? 0);

        return $policy->mode === RetentionMode::Combined ? <<<SQL
            ({$strict} AND a.id=v.published_analysis_run_id AND a.publication_status='published'
            AND a.publication_digest IS NOT NULL AND a.screening_disposition='extract'
            AND (SELECT p.to_run_id=a.id AND p.to_publication_digest=a.publication_digest
                 FROM prc_analysis_promotions p WHERE p.document_version_id=v.id ORDER BY p.selection_revision DESC LIMIT 1)
            AND EXISTS (SELECT FROM prc_ai_analyses x WHERE x.document_version_id=v.id AND x.analysis_run_id=a.id
                AND x.step='extraction' AND x.superseded_at IS NULL AND x.status='succeeded' AND x.document_type='estimate'
                AND x.result->'schema_version'='3'::jsonb AND x.result->>'analysis_run_id'=a.id::text
                AND x.result->>'publication_digest'=encode(a.publication_digest,'hex'))
            AND rep.document_version_id=v.id AND rep.id=a.representation_id AND rep.content_hash=a.representation_hash
            AND rep.range_key='complete' AND rep.coverage_manifest_schema_version=1
            AND rep.coverage_manifest->'complete'='true'::jsonb AND rep.coverage_manifest->'missing'='[]'::jsonb
            AND COALESCE(rep.coverage_manifest->'quality_label','"complete"'::jsonb)='"complete"'::jsonb
            AND rep.meta->'position_manifest'->>'confidence'='exact'
            AND EXISTS (SELECT FROM prc_estimates e WHERE e.document_version_id=v.id AND e.analysis_run_id=a.id)
            AND NOT EXISTS (SELECT FROM prc_estimates e WHERE e.document_version_id=v.id AND (
                e.analysis_run_id IS DISTINCT FROM a.id OR e.validation_status IS DISTINCT FROM 'valid' OR e.duplicate_of_estimate_id IS NOT NULL
                OR e.verified_at IS NULL OR e.verified_by IS NULL OR e.created_at IS NULL OR e.verified_at<e.created_at
                OR e.verified_at>statement_timestamp()-make_interval(hours => {$hours})
                OR e.rows_expected IS NULL OR e.rows_expected<=0 OR e.rows_expected IS DISTINCT FROM e.rows_extracted
                OR e.rows_expected<>(SELECT count(*) FROM prc_estimate_items item WHERE item.estimate_id=e.id)))
            AND EXISTS (SELECT FROM prc_process_work w WHERE w.analysis_run_id=a.id AND w.stage='publication'
                AND w.state='succeeded' AND w.updated_at<=statement_timestamp()-make_interval(hours => {$hours}))
            AND NOT EXISTS (SELECT FROM prc_process_work w WHERE w.analysis_run_id=a.id
                AND (w.state<>'succeeded' OR w.updated_at>statement_timestamp()-make_interval(hours => {$hours}))))
            SQL : 'FALSE';
    }
}
