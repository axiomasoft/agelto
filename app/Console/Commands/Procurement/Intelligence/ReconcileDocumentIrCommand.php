<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Intelligence;

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'intel:ir:reconcile')]
#[Signature('intel:ir:reconcile {--after=0} {--limit=100} {--apply} {--pending}')]
final class ReconcileDocumentIrCommand extends Command
{
    private const string CURSOR = 'intel.ir.pending.cursor';

    public function handle(DocumentIrStore $store, DocumentIrProof $proof): int
    {
        $after = filter_var($this->option('after'), FILTER_VALIDATE_INT);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $apply = $this->option('apply') === true;
        $pending = $this->option('pending') === true;
        if ($after === false || $after < 0 || ! $limit || $limit < 1 || $limit > 10000 || ! $store->isEnabled()) {
            return self::INVALID;
        }
        // Missing receipts survive worker death. A rotating cursor keeps a bad input from starving the tail.
        if ($pending && $apply) {
            $cursor = filter_var(Cache::get(self::CURSOR, 0), FILTER_VALIDATE_INT);
            $after = $cursor === false ? 0 : max(0, $cursor);
        }
        // Bound the SQL scan as well as S3 reads, even when every version already has a receipt.
        $end = PHP_INT_MAX;
        if ($pending) {
            $last = DB::scalar('SELECT max(id) FROM (SELECT id FROM prc_document_versions WHERE id>? ORDER BY id LIMIT 2000) page', [$after]);
            $end = is_int($last) ? $last : 0;
        }
        $filter = $pending ? <<<'SQL'
            AND r.id IS NOT NULL AND b.id IS NOT NULL AND b.evicted_at IS NULL AND b.deletion_marked_at IS NULL
            AND NOT EXISTS (SELECT FROM prc_document_version_runtime_states proof
                WHERE proof.document_version_id=v.id AND proof.namespace='document_ir_receipt'
                  AND proof.expires_at IS NULL AND proof.payload->>'source'=encode(v.content_hash,'hex')
                  AND proof.payload->>'prepared'=encode(r.content_hash,'hex') AND proof.payload->>'builder'=?
                  AND jsonb_typeof(proof.payload->'structure_checked')='boolean')
            SQL : '';
        $counts = ['exact' => 0, 'repaired' => 0, 'unresolved' => 0, 'failed' => 0];
        $bindings = [$after, $end];
        if ($pending) {
            $bindings[] = DocumentIrEnvelope::BUILDER_VERSION;
        }
        $bindings[] = $limit;
        $rows = DB::cursor(<<<SQL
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
            SQL, $bindings);
        /** @var object{id:int, source:string, prepared:?string, extension:?string, kind:string, disk:string, storage_path:string, mime:string, meta:?string, coverage:string, ocr:bool, readable:bool, size_bytes:int}&\stdClass $row */
        foreach ($rows as $row) {
            $after = $row->id;
            try {
                $existing = $row->prepared === null ? null : $proof->verifiedEnvelope($row->id, $row->source, $row->prepared);
                if ($pending && $existing !== null && $existing->builderVersion !== DocumentIrEnvelope::BUILDER_VERSION) {
                    $counts['unresolved']++;
                    $this->warn("legacy version={$after}");

                    continue;
                }
                if ($row->prepared !== null && $existing !== null && PreparedIrBytes::restore($existing, $row->prepared) !== null) {
                    $counts['exact']++;

                    continue;
                }
                if ($apply && $row->prepared !== null && $row->readable && $row->size_bytes > 0 && $row->size_bytes <= 8388608) {
                    $stream = Storage::disk($row->disk)->readStream($row->storage_path);
                    if (! is_resource($stream)) {
                        throw new RuntimeException('unavailable');
                    }
                    try {
                        $bytes = stream_get_contents($stream, $row->size_bytes + 1);
                    } finally {
                        fclose($stream);
                    }
                    if (! is_string($bytes) || strlen($bytes) !== $row->size_bytes || ! hash_equals($row->prepared, hash('sha256', $bytes))) {
                        throw new RuntimeException('hash mismatch');
                    }
                    $meta = json_decode($row->meta ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($meta) || array_filter(array_keys($meta), 'is_int') !== [] || $row->kind === RepresentationKind::PdfOcr->value) {
                        throw new RuntimeException('Text representation required');
                    }
                    $coverage = json_decode($row->coverage, true, flags: JSON_THROW_ON_ERROR);
                    $meta['proved_blank_pages'] = [];
                    if (is_array($coverage) && is_array($coverage['pages'] ?? null)) {
                        foreach ($coverage['pages'] as $page) {
                            if (is_array($page) && ($page['status'] ?? null) === 'proved_blank'
                                && is_string($page['evidence'] ?? null) && str_starts_with($page['evidence'], 'raster_blank:')) {
                                $meta['proved_blank_pages'][] = $page['page'] ?? null;
                            }
                        }
                    }
                    // PreparedArtifactPublisher uses a one-unit checkpoint for unpaginated grids and XML.
                    if (in_array($row->kind, [RepresentationKind::TextGrid->value, RepresentationKind::StructuredXml->value], true)) {
                        $meta['page_count'] = 1;
                    }
                    if ($row->ocr || ($meta['tool'] ?? null) === 'ocrmypdf' || ($meta['ocr_page_ratio'] ?? 0) > 0) {
                        if (! $row->ocr || ! is_array($coverage) || ! is_array($coverage['pages'] ?? null)
                            || count($coverage['pages']) !== ($coverage['source_units'] ?? null)) {
                            throw new RuntimeException('OCR checkpoint required');
                        }
                        $meta['page_count'] = $coverage['source_units'];
                        $meta['ocr_quality'] ??= ($meta['ocr_conf'] ?? 1) < 0.7 ? 'ocr_low' : 'ocr_high';
                    }
                    /** @var array<string,mixed> $meta */
                    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::from($row->kind), $bytes, $row->extension, $row->mime, $meta);
                    if ($proof->publish($row->id, $row->source, $row->prepared, $ir)) {
                        $counts['repaired']++;

                        continue;
                    }
                }
                $counts['unresolved']++;
                $this->warn("unresolved version={$after}");
            } catch (Throwable $failure) {
                $counts['failed']++;
                $this->error("failed version={$after} ".$failure::class);
            }
        }
        $checked = array_sum($counts);
        if ($pending && $apply) {
            Cache::put(self::CURSOR, $checked < $limit ? $end : $after, now()->addDay());
        }
        $this->line(json_encode(['after' => $after, 'checked' => $checked] + $counts, JSON_THROW_ON_ERROR));

        return $counts['failed'] + $counts['unresolved'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
