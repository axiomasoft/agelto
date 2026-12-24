<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use Aws\S3\S3Client;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();
// The framework's console exception renderer may finish a standalone script with status zero.
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, $failure::class.' '.$failure->getMessage().PHP_EOL);
    exit(1);
});

// Disposable fixture only. No original files, operational queue or production credentials.
$fill = match ($argv[1]) {
    'fill' => true,
    'drain', 'remove', 'damage', 'repair', 'crash', 'stale', 'reissue', 'offline' => false,
};
$database = $fill ? 'intel_synthesis_bench_group' : 'intel_synthesis_restore';
if (getenv('SYNTHESIS_FIXTURE') !== 'isolated' || ! is_file('/.dockerenv')
    || config('database.connections.pgsql.host') !== 'trial-pg'
    || DB::scalar('SELECT current_database()') !== ($fill ? 'synthesis_receipt' : 'synthesis_core_restore')
    || config('database.connections.intel.host') !== 'trial-pg'
    || DB::connection('intel')->scalar('SELECT current_database()') !== $database) {
    throw new RuntimeException('Expected disposable synthesis test.');
}
if ($argv[1] === 'offline') {
    // Redis and Silo are still stopped. Check every restored head and read the 8 x 30 fixture by source address.
    $start = hrtime(true);
    $proof = app(DocumentIrProof::class);
    $heads = DB::select(<<<'SQL'
        SELECT v.id, encode(v.content_hash,'hex') AS sha, v.size_bytes
        FROM prc_document_versions v JOIN prc_documents d ON d.current_version_id=v.id AND d.id=v.document_id
        JOIN prc_document_blobs b ON b.id=v.blob_id AND b.content_hash=v.content_hash AND b.size_bytes=v.size_bytes
        JOIN prc_document_representations r ON r.document_version_id=v.id AND r.blob_id=b.id AND r.content_hash=b.content_hash
        WHERE d.status='prepared' AND r.range_key='complete' AND b.evicted_at IS NULL
        SQL);
    if (count($heads) !== 128 || count(array_unique(array_column($heads, 'sha'))) !== 128) {
        throw new RuntimeException('Invalid restored source ownership.');
    }
    $parser = new FlowEstimateParser;
    $rows = 0;
    foreach ($heads as $head) {
        $ir = $proof->verifiedEnvelope($head->id, $head->sha, $head->sha);
        $text = $ir === null ? null : PreparedIrBytes::restore($ir, $head->sha);
        if ($text === null || strlen($text) !== $head->size_bytes || hash('sha256', $text) !== $head->sha) {
            throw new RuntimeException('Missing or incomplete restored text.');
        }
        $parsed = $parser->parse($ir);
        if (count($parsed['items']) !== 240 || $parsed['issues'] !== 0) {
            throw new RuntimeException('Unexpected item count or issues.');
        }
        $lines = explode("\n", $text);
        foreach ($parsed['items'] as $i => $item) {
            $page = intdiv($i, 30);
            $line = $i % 30 + 2;
            $raw = explode(' | ', $lines[$page * 32 + $line]);
            if ($raw !== [$item['source_position_number'], $item['name'], $item['unit'], $item['quantity'],
                $item['unit_price_curr'], $item['total_price_curr']]
                || (int) $raw[3] * (int) $raw[4] !== (int) $raw[5]
                || $item['source_location'] !== 'page:'.($page + 1).':line:'.$line
                || $item['cells']['quantity'] !== [[$page, $line - 1, 3]]) {
                throw new RuntimeException('Restored item disagrees with source.');
            }
            $rows++;
        }
    }
    echo json_encode(['offline_sources' => count($heads), 'items' => $rows, 'peak' => memory_get_peak_usage(true),
        'elapsed_ms' => (hrtime(true) - $start) / 1e6], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}
$client = new S3Client([
    'version' => 'latest', 'region' => 'us-east-1',
    'endpoint' => 'http://trial-silo:9000', 'use_path_style_endpoint' => true,
    'credentials' => ['key' => 'core_test', 'secret' => 'core-test-only'],
    'retries' => 0,
]);
$redis = new Redis;
$redis->connect('trial-redis', 6379, 3);
$queue = 'synthesis:fixture';
$bucket = ['Bucket' => 'agelto-trial'];
$store = app(DocumentIrStore::class);
$keys = DB::connection('intel')->table('intel_document_ir')->where('pii_state', 1)
    ->orderBy('content_sha256')->limit(128)->pluck('content_sha256')->all();
if (count($keys) !== 128 || $redis->lLen($queue) !== ($fill ? 0 : 1024)) {
    throw new RuntimeException('Unexpected fixture size.');
}
$bytes = 0;
$restore = static function (string $sha) use ($store): string {
    $text = PreparedIrBytes::restore($store->get($sha), $sha);
    if (! is_string($text) || hash('sha256', $text) !== $sha) {
        throw new RuntimeException('Invalid IR.');
    }

    return $text;
};
$proof = app(DocumentIrProof::class);
$pressure = app(DocumentBackpressure::class);
if ($fill) {
    $client->createBucket($bucket);
    $platform = DB::table('prc_platforms')->insertGetId(['uuid' => DB::raw('gen_random_uuid()'), 'code' => 'fixture', 'name' => 'Fixture']);
    $domain = DB::table('prc_storage_domains')->where('domain_key', 'documents.originals')->soleValue('id');
    $coverage = (new RepresentationCoverage(CoverageUnit::Page, 8, [new DocumentRange(0, 8)], []))->json();
    foreach ($keys as $sha) {
        $text = $restore($sha);
        $length = strlen($text);
        $bytes += $length;
        $client->putObject($bucket + ['Key' => $sha, 'Body' => $text]);
        // Synthetic, reversible TXT: one physical object backs both logical references.
        $version = DB::transaction(static function () use ($sha, $length, $platform, $domain, $coverage): int {
            $document = DB::table('prc_documents')->insertGetId(['uuid' => DB::raw('gen_random_uuid()'),
                'platform_id' => $platform, 'title' => 'fixture.txt', 'status' => 'prepared']);
            $blob = DB::scalar('SELECT gen_random_uuid()');
            $identity = ['content_hash' => '\\x'.$sha, 'size_bytes' => $length, 'disk' => 'trial-silo'];
            DB::table('prc_document_blobs')->insert($identity + ['id' => $blob, 'storage_domain_id' => $domain,
                'object_key' => $sha, 'verified_at' => now()]);
            $reference = $identity + ['blob_id' => $blob, 'storage_path' => $sha, 'mime' => 'text/plain'];
            $version = DB::table('prc_document_versions')->insertGetId($reference + ['document_id' => $document,
                'revision_no' => 1, 'first_seen_at' => now(), 'filename' => 'fixture.txt', 'extension' => 'txt', 'downloaded_at' => now()]);
            DB::table('prc_document_representations')->insert($reference + ['document_version_id' => $version, 'kind' => 'text',
                'preparation_recipe_hash' => '\\x'.hash('sha256', 'fixture'), 'range_key' => 'complete',
                'tool_version' => 'fixture', 'coverage_manifest' => $coverage, 'coverage_manifest_schema_version' => 1,
                'generated_at' => now(), 'meta' => '{"ir_required":true}']);
            DB::table('prc_documents')->where('id', $document)->update(['current_version_id' => $version]);

            return $version;
        });
        $versions[$sha] = $version;
    }
    DB::table('prc_storage_domains')->where('id', $domain)->update(['capacity_bytes' => $bytes,
        'high_watermark_bytes' => $bytes, 'accounted_durable_bytes' => $bytes]);
    if ($pressure->snapshot(report: true)->quarantineBytes !== $bytes) {
        throw new RuntimeException('Missing receipts did not retain the entire batch.');
    }
    foreach ($versions as $sha => $version) {
        if (! $proof->verifyExisting($version, $sha, $sha)) {
            throw new RuntimeException('Failed to issue receipt from existing IR.');
        }
    }
} else {
    $versions = DB::table('prc_document_versions')->selectRaw("id, encode(content_hash,'hex') AS sha")->pluck('id', 'sha')->all();
    if (count($versions) !== 128) {
        throw new RuntimeException('Core restore incomplete.');
    }
}
if ($argv[1] === 'stale' || $argv[1] === 'reissue') {
    $sha = $keys[0];
    $version = $versions[$sha];
    if ($argv[1] === 'stale') {
        DB::table('prc_document_version_runtime_states')->where('document_version_id', $version)
            ->where('namespace', DocumentIrProof::KEY)->update(['payload->version' => $version + 1]);
        if ($pressure->snapshot(report: true)->quarantineBytes !== strlen($restore($sha))) {
            throw new RuntimeException('Stale receipt not quarantined.');
        }
        if (Artisan::call('intel:ir:reconcile --pending') !== 1 || ! str_contains(Artisan::output(), '"unresolved":1')) {
            throw new RuntimeException('Stale receipt omitted from pending repairs.');
        }
    } elseif (! $proof->verifyExisting($version, $sha, $sha) || $pressure->snapshot(report: true)->quarantineBytes !== 0) {
        throw new RuntimeException('Failed to reconcile stale receipt.');
    }

    exit(0);
}
if (in_array($argv[1], ['remove', 'damage', 'repair'], true)) {
    // Exercise loss and corruption only for the first message of the disposable copy.
    $first = $bucket + ['Key' => $keys[0]];
    if ($argv[1] === 'remove') {
        $client->deleteObject($first);
    } else {
        $text = $restore($keys[0]);
        if ($argv[1] === 'damage') {
            $text[0] = chr(ord($text[0]) ^ 1);
        }
        $client->putObject($first + ['Body' => $text]);
    }

    exit(0);
}
$start = hrtime(true);
for ($i = 0; $i < 1024; $i++) {
    $sha = $keys[$i % 128];
    $item = json_encode(['sequence' => $i, 'sha' => $sha], JSON_THROW_ON_ERROR);
    if ($fill) {
        $redis->rPush($queue, $item);

        continue;
    }
    if ($redis->lIndex($queue, 0) !== $item) {
        throw new RuntimeException('Unexpected message order.');
    }
    $text = $proof->recover($versions[$sha], $sha, $sha);
    if ($text === null || hash('sha256', $text) !== $sha) {
        throw new RuntimeException('Restored core receipt and IR disagree.');
    }
    if ($text !== (string) $client->getObject($bucket + ['Key' => $sha])['Body']) {
        throw new RuntimeException('Object and IR disagree.');
    }
    if ($argv[1] === 'crash') {
        fwrite(STDERR, "before acknowledgement\n");
        posix_kill(getmypid(), SIGKILL);
        throw new RuntimeException('Worker survived SIGKILL.');
    }
    $bytes += strlen($text);
    if ($redis->lPop($queue) !== $item) {
        throw new RuntimeException('Invalid acknowledgement.');
    }
}
$elapsed = (hrtime(true) - $start) / 1e6;
if ($redis->lLen($queue) !== ($fill ? 1024 : 0) || $bytes <= 0) {
    throw new RuntimeException('Incomplete trial.');
}
echo json_encode(['bytes' => $bytes, 'quarantine' => $pressure->snapshot(report: true)->quarantineBytes, 'elapsed_ms' => $elapsed,
    'depth' => $redis->lLen($queue), 'peak' => memory_get_peak_usage(true),
    'aof' => $redis->info('persistence')['aof_current_size']], JSON_THROW_ON_ERROR).PHP_EOL;
