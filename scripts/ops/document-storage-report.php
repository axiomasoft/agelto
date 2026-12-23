<?php

declare(strict_types=1);

use App\Repositories\Procurement\Document\Admission\DocumentHolds;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Count each storage object once. These numbers do not establish eligibility for GC.
$groups = DB::connection('pgsql')->select(<<<'SQL'
    WITH versions AS (
        SELECT v.blob_id, bool_or(e.id IS NOT NULL) AS has_estimate,
               bool_or(v.published_analysis_run_id IS NOT NULL) AS published
        FROM prc_document_versions v
        LEFT JOIN prc_estimates e ON e.document_version_id = v.id
        GROUP BY v.blob_id
    ), prepared AS (
        SELECT DISTINCT blob_id FROM prc_document_representations
    )
    SELECT CASE WHEN v.has_estimate THEN 'estimate_original'
                WHEN v.published THEN 'other_published_original'
                WHEN v.blob_id IS NOT NULL THEN 'other_unpublished_original'
                WHEN p.blob_id IS NOT NULL THEN 'prepared_only'
                ELSE 'other_references_or_unlinked' END AS category,
           count(*) AS objects, sum(b.size_bytes) AS bytes
    FROM prc_document_blobs b
    LEFT JOIN versions v ON v.blob_id = b.id
    LEFT JOIN prepared p ON p.blob_id = b.id
    WHERE b.evicted_at IS NULL
    GROUP BY 1 ORDER BY 1
    SQL);
$bytes = DB::connection('pgsql')->scalar(DocumentHolds::quarantineBytes(), [DocumentIrEnvelope::BUILDER_VERSION]);
$limit = config()->integer('documents.backpressure.quarantine_bytes');
echo json_encode([
    'guard_disk' => config()->boolean('documents.backpressure.guard_disk'),
    'collection_stop' => app(DocumentBackpressure::class)->collectionStop(),
    'recorded_blobs' => $groups,
    'quarantine_source_bytes' => $bytes,
    'quarantine_stop_bytes' => $limit,
    'quarantine_full' => $limit > 0 && $bytes >= $limit,
], JSON_THROW_ON_ERROR).PHP_EOL;

if (! in_array('--verify-estimate-ir', $argv, true)) {
    exit(0);
}

$store = app(DocumentIrStore::class);
DB::connection('intel')->table('intel_document_ir')->exists();
$counts = ['verified' => 0, 'unavailable' => 0, 'empty_or_noise' => 0, 'errors' => 0];
$hashes = DB::connection('pgsql')->cursor(<<<'SQL'
    SELECT DISTINCT encode(v.content_hash, 'hex') AS sha
    FROM prc_estimates e JOIN prc_document_versions v ON v.id = e.document_version_id
    SQL);
foreach ($hashes as $row) {
    try {
        $ir = $store->get($row->sha);
        if ($ir === null) {
            $counts['unavailable']++;
        } elseif ($ir->parts === [] || ! array_filter($ir->outline, static fn (array $part) => ($part['noise_hint'] ?? null) === null)) {
            $counts['empty_or_noise']++;
        } else {
            $counts['verified']++;
        }
    } catch (Throwable) {
        $counts['errors']++;
    }
}
echo json_encode(['estimate_ir' => $counts], JSON_THROW_ON_ERROR).PHP_EOL;
exit($counts['verified'] > 0 && $counts['verified'] === array_sum($counts) ? 0 : 1);
