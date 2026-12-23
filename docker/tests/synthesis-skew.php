<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;
use Aws\S3\S3Client;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error::class.' '.$error->getMessage().PHP_EOL);
    exit(1);
});

$mode = $argv[1];
[$core,$intel] = match ($mode) {
    'write' => ['synthesis_core_restore', 'intel_synthesis_restore'],
    'before' => ['synthesis_before', 'intel_after'],
    'missing' => ['synthesis_after', 'intel_before'],
    'recover' => ['synthesis_after', 'intel_after'],
};
if (getenv('SYNTHESIS_FIXTURE') !== 'isolated' || ! is_file('/.dockerenv')
    || config('database.connections.pgsql.host') !== 'trial-pg' || DB::scalar('SELECT current_database()') !== $core
    || config('database.connections.intel.host') !== 'trial-pg' || DB::connection('intel')->scalar('SELECT current_database()') !== $intel) {
    throw new RuntimeException('Expected disposable revision trial.');
}
$client = static fn (string $host) => new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'endpoint' => "http://$host:9000",
    'use_path_style_endpoint' => true, 'credentials' => ['key' => 'core_test', 'secret' => 'core-test-only'], 'retries' => 0]);
$bucket = ['Bucket' => 'agelto-trial'];
$text = "[page:1]\nНомер | Наименование | Единица | Количество | Цена | Сумма\n1 | Грунтование | м2 | 4 | 9 | 36";
$sha = hash('sha256', $text);
$key = $bucket + ['Key' => $sha];
$proof = app(DocumentIrProof::class);
$document = DB::table('prc_documents')->where('title', 'fixture.txt')->orderBy('id')->firstOrFail();
$old = DB::table('prc_document_versions')->where('document_id', $document->id)->where('revision_no', 1)
    ->selectRaw("id,encode(content_hash,'hex') AS sha")->sole();
if ($mode === 'write') {
    $client('trial-silo')->putObject($key + ['Body' => $text]);
    $version = DB::transaction(static function () use ($sha, $text, $document, $old): int {
        $domain = DB::table('prc_storage_domains')->where('domain_key', 'documents.originals')->soleValue('id');
        $blob = DB::scalar('SELECT gen_random_uuid()');
        $identity = ['content_hash' => '\\x'.$sha, 'size_bytes' => strlen($text), 'disk' => 'trial-silo'];
        DB::table('prc_document_blobs')->insert($identity + ['id' => $blob, 'storage_domain_id' => $domain, 'object_key' => $sha, 'verified_at' => now()]);
        $ref = $identity + ['blob_id' => $blob, 'storage_path' => $sha, 'mime' => 'text/plain'];
        $id = DB::table('prc_document_versions')->insertGetId($ref + ['document_id' => $document->id, 'revision_no' => 2,
            'first_seen_at' => now(), 'filename' => 'fixture.txt', 'extension' => 'txt', 'downloaded_at' => now()]);
        DB::table('prc_document_representations')->insert($ref + ['document_version_id' => $id, 'kind' => 'text',
            'preparation_recipe_hash' => '\\x'.hash('sha256', 'fixture'), 'range_key' => 'complete', 'tool_version' => 'fixture',
            'coverage_manifest' => (new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []))->json(),
            'coverage_manifest_schema_version' => 1, 'generated_at' => now(), 'meta' => '{"ir_required":true}']);
        if (DB::table('prc_documents')->where('id', $document->id)->where('current_version_id', $old->id)
            ->update(['current_version_id' => $id, 'head_generation' => DB::raw('head_generation+1')]) !== 1) {
            throw new RuntimeException('Unexpected revision.');
        }
        touch('/probe/revision-ready');
        for ($i = 0; $i < 1200; $i++) {
            if (is_file('/probe/revision-commit')) {
                return $id;
            }
            usleep(100000);
        }
        throw new RuntimeException('Concurrent dump timed out.');
    });
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text, 'txt');
    if (! $proof->publish($version, $sha, $sha, $ir)) {
        throw new RuntimeException('Revision publication failed.');
    }
    exit;
}
$early = $client('silo-before');
if ($early->doesObjectExistV2($bucket['Bucket'], $sha) || ! $early->doesObjectExistV2($bucket['Bucket'], $old->sha)) {
    throw new RuntimeException('Unexpected earlier object set.');
}
$oldText = $proof->recover($old->id, $old->sha, $old->sha);
if (! is_string($oldText) || $oldText !== (string) $early->getObject($bucket + ['Key' => $old->sha])['Body']) {
    throw new RuntimeException('History damaged.');
}
$current = $document->current_version_id;
if ($mode === 'before') {
    if ($current !== $old->id || DB::table('prc_document_versions')->where('document_id', $document->id)->count() !== 1
        || $proof->recover($current, $sha, $sha) !== null) {
        throw new RuntimeException('Uncommitted head leaked.');
    }
} else {
    if ($current === $old->id || ArchiveInventory::currentOwner($old->id) !== null || ! ArchiveInventory::currentOwner($current)
        || $proof->recover($current, $old->sha, $old->sha) !== null) {
        throw new RuntimeException('Stale version accepted.');
    }
    $bytes = $proof->recover($current, $sha, $sha);
    if ($mode === 'missing') {
        if ($bytes !== null) {
            throw new RuntimeException('Unrestored IR accepted.');
        }
    } else {
        $ir = $proof->verifiedEnvelope($current, $sha, $sha);
        $items = $ir ? (new FlowEstimateParser)->parse($ir)['items'] : [];
        if ($bytes !== $text || count($items) !== 1 || $items[0]['total_price_curr'] !== '36'
            || $items[0]['source_location'] !== 'page:1:line:2') {
            throw new RuntimeException('Wrong revision result.');
        }
        // Only reversible synthetic text may be reconstructed as the original.
        $early->putObject($key + ['Body' => $bytes]);
        if (hash('sha256', (string) $early->getObject($key)['Body']) !== $sha) {
            throw new RuntimeException('Failed to recover the object.');
        }
    }
}
echo json_encode(['skew' => $mode, 'revision' => $current === $old->id ? 1 : 2, 'verified' => true], JSON_THROW_ON_ERROR).PHP_EOL;
