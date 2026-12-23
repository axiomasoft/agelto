<?php

declare(strict_types=1);

use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use Aws\S3\S3Client;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();

// Disposable fixture only. No original files, operational queue or production credentials.
$fill = match ($argv[1]) {
    'fill' => true,
    'drain' => false,
};
$database = $fill ? 'intel_synthesis_bench_group' : 'intel_synthesis_restore';
if (getenv('SYNTHESIS_FIXTURE') !== 'isolated' || ! is_file('/.dockerenv')
    || config('database.connections.intel.host') !== 'trial-pg'
    || DB::connection('intel')->scalar('SELECT current_database()') !== $database) {
    throw new RuntimeException('Expected disposable synthesis test.');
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
if ($fill) {
    $client->createBucket($bucket);
    foreach ($keys as $sha) {
        $text = $restore($sha);
        $bytes += strlen($text);
        $client->putObject($bucket + ['Key' => $sha, 'Body' => $text]);
    }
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
    $text = $restore($sha);
    if ($text !== (string) $client->getObject($bucket + ['Key' => $sha])['Body']) {
        throw new RuntimeException('Object and IR disagree.');
    }
    $bytes += strlen($text);
    if ($redis->lPop($queue) !== $item) {
        throw new RuntimeException('Invalid acknowledgement.');
    }
}
echo json_encode(['bytes' => $bytes, 'elapsed_ms' => (hrtime(true) - $start) / 1e6,
    'depth' => $redis->lLen($queue), 'peak' => memory_get_peak_usage(true),
    'aof' => $redis->info('persistence')['aof_current_size']], JSON_THROW_ON_ERROR).PHP_EOL;
