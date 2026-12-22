<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$options = getopt('', ['after:', 'limit:', 'apply']);
$after = filter_var($options['after'] ?? 0, FILTER_VALIDATE_INT);
$limit = filter_var($options['limit'] ?? 100, FILTER_VALIDATE_INT);
if ($after === false || $after < 0 || ! $limit || $limit < 1 || $limit > 10000 || ! app(DocumentIrStore::class)->isEnabled()) {
    exit(2);
}
$proof = app(DocumentIrProof::class);
$counts = ['exact' => 0, 'repaired' => 0, 'unresolved' => 0, 'failed' => 0];
$rows = DB::cursor(<<<'SQL'
    SELECT v.id,encode(v.content_hash,'hex') AS source,v.extension,
           r.kind,r.mime,r.disk,r.storage_path,r.size_bytes,encode(r.content_hash,'hex') AS prepared,
           jsonb_build_object('merged_ranges',r.meta->'merged_ranges','orientation_fixed',r.meta->'orientation_fixed',
               'ocr_quality',r.meta->'ocr_quality','ocr_conf',r.meta->'ocr_conf','page_count',r.meta->'page_count') AS meta,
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
    WHERE v.id>? ORDER BY v.id LIMIT ?
    SQL, [$after, $limit]);
foreach ($rows as $row) {
    $after = $row->id;
    try {
        if ($row->prepared !== null && $proof->recover($row->id, $row->source, $row->prepared) !== null) {
            $counts['exact']++;

            continue;
        }
        if (isset($options['apply']) && $row->readable && $row->size_bytes > 0 && $row->size_bytes <= 8388608) {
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
            if ($row->ocr || $row->kind === RepresentationKind::PdfOcr->value) {
                // A missing OCR checkpoint cannot safely be inferred from plain text.
                throw new RuntimeException('OCR checkpoint required');
            }
            $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::from($row->kind), $bytes, $row->extension, $row->mime, $meta);
            if ($proof->publish($row->id, $row->source, $row->prepared, $ir)) {
                $counts['repaired']++;

                continue;
            }
        }
        $counts['unresolved']++;
        echo "unresolved version={$after}\n";
    } catch (Throwable $failure) {
        $counts['failed']++;
        echo "failed version={$after} ".$failure::class."\n";
    }
}
echo json_encode(['after' => $after, 'checked' => array_sum($counts)] + $counts, JSON_THROW_ON_ERROR).PHP_EOL;
exit($counts['failed'] + $counts['unresolved'] === 0 ? 0 : 1);
