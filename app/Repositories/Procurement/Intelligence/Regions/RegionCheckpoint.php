<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Regions;

use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;

/**
 * Единица фиксации — целая область. Префикс незаконченной области не виден.
 * У партии смет один прогон и по одной контрольной точке на каждую смету.
 * В состояние попадают счётчики и отпечатки, без текста и значений.
 */
final class RegionCheckpoint
{
    public const string KEY = 'region_publication_v1';

    public static function commitLocked(string $run, bool $replay = false): void
    {
        CallerTransaction::require('Region publication checkpoint');
        $rows = self::snapshot($run, lock: true);
        if ($rows === []) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        foreach ($rows as $row) {
            if (! $row->bool('ready') || ! $row->bool('current_owner')) {
                throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
            }
            if ($replay ? ! $row->bool('verified') : ! (new PipelineRunStateRepository)->insertRunStateIfAbsent(
                $run, self::KEY, $row->string('checkpoint'), (string) $row->int('region_id'), ttlDays: null,
            )) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
        }
    }

    /**
     * После проверки прав и отзыва. Сверка и чтение адресов из одного снимка core.
     *
     * @return array<int,array{current:bool,sources:list<string>,kinds:list<string>,cursor:int}>
     */
    public static function verified(string $run): array
    {
        $results = [];
        foreach (self::snapshot($run) as $row) {
            if (! $row->bool('ready') || ! $row->bool('verified')) {
                return [];
            }
            /** @var list<string> $sources */
            $sources = json_decode($row->string('sources'), true, flags: JSON_THROW_ON_ERROR);
            /** @var list<string> $kinds */
            $kinds = json_decode($row->string('kinds'), true, flags: JSON_THROW_ON_ERROR);
            $results[$row->int('region_id')] = [
                'current' => $row->bool('current_owner'), 'sources' => $sources,
                'kinds' => $kinds, 'cursor' => $row->int('cursor'),
            ];
        }

        return $results;
    }

    /** @return list<LedgerRow> */
    private static function snapshot(string $run, bool $lock = false): array
    {
        // Привязка к прогону неизменна. Последнюю исправную публикацию можно
        // показать как историческую, пока готовится новый прогон той же версии.
        $receiptLock = $lock ? 'FOR SHARE OF s' : '';

        return LedgerRow::all(<<<SQL
            WITH regions AS (
                SELECT r.id AS region_id,b.analysis_run_id AS run,r.analyzer,r.addresses,
                    coalesce(v.current_analysis_run_id=b.parent_run_id
                      AND d.head_generation=a.expected_document_head_generation
                      AND v.analysis_generation=a.expected_analysis_generation,false) AS current_owner,
                    jsonb_build_object(
                        'version',v.id,'procurement',d.procurement_id,'source',s.payload->>'source',
                        'parent',b.parent_run_id,'run',a.id,'generation',a.generation,'region',r.id,
                        'ir',r.ir_hash,'prepared',r.prepared_hash,'planner',r.planner,
                        'builder',s.payload->>'builder','schema',s.payload->>'schema',
                        'analyzer',r.analyzer,'input',r.input_hash,'recipe',encode(a.recipe_hash,'hex'),
                        'publication',encode(a.publication_digest,'hex'),
                        'address_hash',encode(sha256(convert_to(r.addresses::text,'UTF8')),'hex'),
                        'next_address',jsonb_array_length(r.addresses)
                    ) AS binding
                FROM prc_region_runs b
                JOIN prc_analysis_regions r ON r.id=b.region_id
                JOIN prc_analysis_runs a ON a.id=b.analysis_run_id AND a.publication_status='published'
                JOIN prc_document_versions v ON v.id=b.document_version_id
                JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id AND d.removed_at IS NULL
                JOIN prc_document_version_runtime_states s ON s.document_version_id=v.id AND s.namespace=?
                    AND s.expires_at IS NULL AND s.payload->>'version'=v.id::text
                    AND s.payload->>'source'=encode(v.content_hash,'hex')
                    AND s.payload->>'digest'=r.ir_hash AND s.payload->>'prepared'=r.prepared_hash
                    AND s.payload @> '{"exact":true,"structure_checked":true}'::jsonb
                WHERE b.analysis_run_id=? AND r.planner=? AND a.representation_hash=decode(r.prepared_hash,'hex')
                  AND a.screening_result->>'document_type'=r.analyzer
                  AND (a.id=b.parent_run_id OR (a.basis_run_id=b.parent_run_id AND a.requested_reason='ir-region:'||r.input_hash))
                {$receiptLock}
            ), facts AS (
                SELECT r.region_id,ARRAY[t.ordinal,0,0]::bigint[] AS ordinal,t.source_address,t.fact_kind,to_jsonb(t) AS fact
                FROM regions r JOIN prc_technical_requirements t ON t.analysis_run_id=r.run WHERE r.analyzer='tech_spec'
                UNION ALL
                SELECT r.region_id,ARRAY[t.ordinal,0,0]::bigint[],t.source_address,t.fact_kind,to_jsonb(t)
                FROM regions r JOIN prc_contract_terms t ON t.analysis_run_id=r.run WHERE r.analyzer='contract_draft'
                UNION ALL
                SELECT r.region_id,ARRAY[i.row_index,0,0]::bigint[],i.analysis_provenance->>'source_address','estimate_item',
                    jsonb_build_array(e.document_version_id,e.procurement_id,e.ordinal,e.currency,e.total_amount,
                        e.estimate_number,e.analysis_provenance,to_jsonb(i))
                FROM regions r JOIN prc_estimates e ON e.analysis_run_id=r.run
                JOIN prc_estimate_items i ON i.estimate_id=e.id
                WHERE r.analyzer='estimate' AND i.analysis_provenance->>'region_id'=r.region_id::text
                UNION ALL
                SELECT r.region_id,ARRAY[i.row_index,1,x.id],x.analysis_provenance->>'source_address','estimate_resource',to_jsonb(x)
                FROM regions r JOIN prc_estimates e ON e.analysis_run_id=r.run
                JOIN prc_estimate_items i ON i.estimate_id=e.id
                JOIN prc_estimate_resources x ON x.item_id=i.id
                WHERE r.analyzer='estimate' AND i.analysis_provenance->>'region_id'=r.region_id::text
                UNION ALL
                SELECT r.region_id,ARRAY[2147483648,2,t.id],t.analysis_provenance->>'source_address','estimate_total',
                    jsonb_build_array(e.calc_method,e.passport,to_jsonb(t))
                FROM regions r JOIN prc_estimates e ON e.analysis_run_id=r.run
                JOIN prc_estimate_totals t ON t.estimate_id=e.id
                WHERE r.analyzer='estimate' AND e.analysis_provenance->>'region_id'=r.region_id::text
            ), summaries AS (
                SELECT region_id, jsonb_agg(source_address ORDER BY ordinal)::text AS sources,
                    jsonb_agg(DISTINCT fact_kind ORDER BY fact_kind)::text AS kinds,
                    count(source_address)=count(*) AS addressed,
                    jsonb_build_object('next_fact',count(*),'facts_hash',
                        encode(sha256(string_agg(sha256(convert_to(fact::text,'UTF8')),''::bytea ORDER BY ordinal)),'hex')) AS summary
                FROM facts GROUP BY region_id
            )
            SELECT r.region_id,r.current_owner,jsonb_array_length(r.addresses) AS cursor,
                s.sources,s.kinds,coalesce(s.addressed,false) AS ready,
                (r.binding||s.summary||batch.size)::text AS checkpoint,
                coalesce(c.payload=(r.binding||s.summary||batch.size),false) AS verified
            FROM regions r LEFT JOIN summaries s USING (region_id)
            CROSS JOIN (SELECT jsonb_build_object('batch_size',count(*)) AS size FROM regions) batch
            LEFT JOIN prc_analysis_run_states c ON c.analysis_run_id=r.run AND c.namespace=? AND c.state_key=r.region_id::text
                AND c.locked AND c.expires_at IS NULL
            ORDER BY r.region_id
            SQL, [DocumentIrProof::KEY, $run, RegionPlanner::VERSION, self::KEY]);
    }
}
