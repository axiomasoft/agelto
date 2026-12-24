<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Each worker owns a disjoint set of synthetic sources. Replay the same partitions after a restart.
$db = DB::connection('intel');
$name = $db->scalar('SELECT current_database()');
$worker = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT);
if (! is_string($name) || ! preg_match('/^intel_synthesis_bench_[a-z0-9]{1,16}$/D', $name)
    || $db->scalar("SELECT count(*) FROM pg_tables WHERE schemaname='public'") !== 1
    || ! is_int($worker) || $worker < 0 || $worker >= 16) {
    throw new RuntimeException('Expected an isolated benchmark database and worker 0..15.');
}
$store = new DocumentIrStore(app(DocumentIrRepository::class),
    storageMode: DocumentIrStore::MODE_INLINE_ZSTD);
$builder = app(DocumentIrBuilder::class);
$inserted = 0;
$redacted = 0;
$size = 0;
$durations = [];
$start = hrtime(true);
for ($i = 0; $i < 128; $i++) {
    $tick = hrtime(true);
    $lines = [];
    for ($page = 1; $page <= 8; $page++) {
        $lines[] = "[page:{$page}]";
        $lines[] = 'Номер | Наименование | Единица | Количество | Цена | Сумма';
        for ($row = 1; $row <= 30; $row++) {
            $item = ($page - 1) * 30 + $row;
            $code = substr(hash('sha256', "{$worker}:{$i}:{$item}"), 0, 16);
            $quantity = 1 + hexdec(substr($code, 0, 2));
            $price = 1 + hexdec(substr($code, 2, 3));
            $lines[] = "{$item} | Элемент {$code} | шт | {$quantity} | {$price} | ".($quantity * $price);
        }
    }
    $bytes = implode("\n", $lines);
    $size += strlen($bytes);
    $sha = hash('sha256', $bytes);
    $ir = $builder->build(RepresentationKind::Text, $bytes, 'txt');
    $inserted += (int) $store->put($sha, $ir);
    $read = $store->get($sha);
    $masked = $ir->piiState === PiiState::Redacted;
    $redacted += (int) $masked;
    if ($read === null || PreparedIrBytes::restore($read, $sha) !== ($masked ? null : $bytes)
        || $store->part($sha, 6) !== $ir->parts[6] || $read->toCanonicalJson() !== $ir->toCanonicalJson()) {
        throw new RuntimeException("Failed replay at worker {$worker}, input {$i}.");
    }
    $durations[] = (hrtime(true) - $tick) / 1000000;
}
sort($durations);
echo json_encode(['worker' => $worker, 'inserted' => $inserted, 'checked' => count($durations), 'redacted' => $redacted,
    'bytes' => $size, 'elapsed_ms' => (hrtime(true) - $start) / 1000000, 'p95_ms' => $durations[121],
    'peak_bytes' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR).PHP_EOL;
