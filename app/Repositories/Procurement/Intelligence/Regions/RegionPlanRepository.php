<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Regions;

use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use Illuminate\Support\Facades\DB;

/** Хранит координаты и отпечатки без второй копии текста. */
final readonly class RegionPlanRepository
{
    public function __construct(private RegionPlanner $planner) {}

    public function record(int $version, string $preparedHash, DocumentIrEnvelope $ir): void
    {
        if ($ir->builderVersion !== DocumentIrEnvelope::BUILDER_VERSION || ($ir->meta['prepared_sha256'] ?? null) !== $preparedHash) {
            return;
        }
        $digest = hash('sha256', $ir->toCanonicalJson());
        $rows = [];
        foreach ($this->planner->plan($ir) as $region) {
            $rows[] = [
                'document_version_id' => $version, 'prepared_hash' => $preparedHash, 'ir_hash' => $digest,
                'planner' => RegionPlanner::VERSION, 'analyzer' => $region['analyzer'],
                'addresses' => json_encode($region['addresses'], JSON_THROW_ON_ERROR),
                'evidence' => $region['evidence'], 'input_hash' => hash('sha256', $region['text']),
                'input_bytes' => strlen($region['text']),
            ];
        }
        if ($rows !== []) {
            DB::table('prc_analysis_regions')->insertOrIgnore($rows);
            if (in_array('estimate', array_column($rows, 'analyzer'), true)) {
                app(RegionEstimateBatch::class)->prepare($version, $ir, $digest);
            }
        }
    }

    /** @return list<array{id:int,analyzer:string,input_hash:string,input_bytes:int}> */
    public function forVersion(int $version, string $preparedHash): array
    {
        $rows = LedgerRow::all("SELECT r.id,r.analyzer,r.input_hash,r.input_bytes FROM prc_analysis_regions r
            JOIN prc_document_versions v ON v.id=r.document_version_id
            JOIN prc_document_version_runtime_states s ON s.document_version_id=v.id AND s.namespace=? AND s.expires_at IS NULL
            WHERE r.document_version_id=? AND r.prepared_hash=? AND r.planner=?
              AND s.payload->>'version'=v.id::text
              AND s.payload->>'digest'=r.ir_hash AND s.payload->>'prepared'=r.prepared_hash
              AND s.payload->>'source'=encode(v.content_hash,'hex') AND s.payload @> '{\"exact\":true,\"structure_checked\":true}'::jsonb
            ORDER BY r.id", [DocumentIrProof::KEY, $version, $preparedHash, RegionPlanner::VERSION]);

        return array_map(static fn (LedgerRow $r) => [
            'id' => $r->int('id'), 'analyzer' => $r->string('analyzer'),
            'input_hash' => $r->string('input_hash'), 'input_bytes' => $r->int('input_bytes'),
        ], $rows);
    }

    public function isBound(int $key, string $parent): bool
    {
        return DB::table('prc_region_runs')->where('region_id', $key)->where('parent_run_id', $parent)->exists();
    }

    public function hasChild(int $key, string $parent): bool
    {
        return DB::table('prc_region_runs')->where('region_id', $key)->where('parent_run_id', $parent)
            ->where('analysis_run_id', '<>', $parent)->exists();
    }

    public function bind(int $key, string $parent, string $child): void
    {
        $this->link($key, $parent, $child, null);
    }

    public function skip(int $key, string $parent, string $reason): void
    {
        $this->link($key, $parent, null, $reason);
    }

    private function link(int $key, string $parent, ?string $child, ?string $reason): void
    {
        CallerTransaction::require('Region run binding');
        $count = DB::affectingStatement('INSERT INTO prc_region_runs(region_id,document_version_id,parent_run_id,analysis_run_id,reason)
            SELECT id,document_version_id,?,?,? FROM prc_analysis_regions WHERE id=?', [$parent, $child, $reason, $key]);
        if ($count !== 1) {
            throw new \LogicException('Unknown region.');
        }
    }

    public function forChild(string $run): ?LedgerRow
    {
        return LedgerRow::one("SELECT r.*,d.procurement_id,encode(v.content_hash,'hex') AS source_hash FROM prc_region_runs b
            JOIN prc_analysis_regions r ON r.id=b.region_id
            JOIN prc_document_versions v ON v.id=r.document_version_id AND v.current_analysis_run_id=b.parent_run_id
            JOIN prc_analysis_runs a ON a.id=b.analysis_run_id AND a.basis_run_id=b.parent_run_id
            JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id AND d.removed_at IS NULL
                AND d.head_generation=a.expected_document_head_generation AND v.analysis_generation=a.expected_analysis_generation
            WHERE b.analysis_run_id=? AND r.planner=? AND a.run_role='candidate'
              AND a.requested_reason='ir-region:'||r.input_hash AND a.representation_hash=decode(r.prepared_hash,'hex')
              AND a.screening_result->>'document_type'=r.analyzer AND v.content_hash IS NOT NULL", [$run, RegionPlanner::VERSION]);
    }
}
