<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Repositories\Procurement\Document\Storage\RetentionStorageSnapshot;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use Illuminate\Support\Facades\DB;

/** Physical content is shared, but a proof is scoped to a single immutable observation. */
final readonly class IrReceiptRepository
{
    public function pendingPageEnd(int $after): int
    {
        // Bound the SQL scan as well as S3 reads, even when every version already has a receipt.
        $last = DB::scalar('SELECT max(id) FROM (SELECT id FROM prc_document_versions WHERE id>? ORDER BY id LIMIT 2000) page', [$after]);

        return is_int($last) ? $last : 0;
    }

    /** @return \Generator<int, \stdClass> */
    public function candidates(int $after, int $end, int $limit, bool $pending): \Generator
    {
        $receipt = RetentionStorageSnapshot::receiptIdentity();
        $filter = $pending ? <<<SQL
            AND r.id IS NOT NULL AND b.id IS NOT NULL AND b.evicted_at IS NULL AND b.deletion_marked_at IS NULL
            AND NOT EXISTS (SELECT FROM prc_document_version_runtime_states proof
                WHERE proof.document_version_id=v.id AND proof.namespace='document_ir_receipt'
                  AND {$receipt} AND proof.payload->>'prepared'=encode(r.content_hash,'hex'))
            SQL : '';

        return DB::cursor(<<<SQL
            SELECT v.id,encode(v.content_hash,'hex') AS source,v.extension,
                   r.kind,r.mime,r.disk,r.storage_path,r.size_bytes,encode(r.content_hash,'hex') AS prepared,
                   r.meta::text AS meta, r.coverage_manifest::text AS coverage,
                   r.coverage_manifest @> '{"pages":[{"status":"ocr_text"}]}'::jsonb AS ocr, b.deletion_marked_at IS NULL AND b.evicted_at IS NULL AND b.id IS NOT NULL AS readable
            FROM prc_document_versions v
            JOIN prc_documents d ON d.current_version_id=v.id AND d.id=v.document_id AND d.status='prepared'
            LEFT JOIN prc_analysis_runs a ON a.id=v.current_analysis_run_id
            LEFT JOIN LATERAL (
                SELECT rep.* FROM prc_document_representations rep
                WHERE rep.document_version_id=v.id AND (a.id IS NULL OR a.representation_id=rep.id)
                AND rep.coverage_manifest_schema_version=1 AND rep.range_key='complete'
                AND rep.coverage_manifest->'complete'='true'::jsonb AND rep.coverage_manifest->'missing'='[]'::jsonb
                AND COALESCE(rep.coverage_manifest->>'quality_label','complete')='complete'
                ORDER BY rep.id DESC LIMIT 1
            ) r ON true
            LEFT JOIN prc_document_blobs b ON b.id=r.blob_id AND b.content_hash=r.content_hash
                AND b.disk=r.disk AND b.object_key=r.storage_path AND b.size_bytes=r.size_bytes
            WHERE v.id>? AND v.id<=? {$filter} ORDER BY v.id LIMIT ?
            SQL, [$after, $end, $limit]);
    }

    public function matches(int $version, string $sha): bool
    {
        return DB::table('prc_document_versions')->where('id', $version)
            ->whereRaw("encode(content_hash,'hex')=?", [$sha])->exists();
    }

    public function get(int $version, string $sha): ?string
    {
        $payload = DB::table('prc_document_version_runtime_states as p')
            ->join('prc_document_versions as v', 'v.id', '=', 'p.document_version_id')
            ->where('v.id', $version)->whereNull('p.expires_at')->where('p.namespace', DocumentIrProof::KEY)
            ->whereRaw("encode(v.content_hash,'hex')=?", [$sha])->value('p.payload');

        return is_string($payload) ? $payload : null;
    }

    /** @param array<string,int|string|bool> $receipt */
    public function put(int $version, array $receipt): void
    {
        DB::table('prc_document_version_runtime_states')->upsert([[
            'document_version_id' => $version, 'namespace' => DocumentIrProof::KEY,
            'expires_at' => null, 'updated_at' => now(), 'payload' => json_encode($receipt, JSON_THROW_ON_ERROR),
        ]], ['document_version_id', 'namespace'], ['payload', 'expires_at', 'updated_at']);
    }
}
