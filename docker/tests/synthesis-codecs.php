<?php

declare(strict_types=1);

use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\IrFrames;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, $failure::class.' '.$failure->getMessage().PHP_EOL);
    exit(1);
});
$db = DB::connection('intel');
if ($db->scalar('SELECT current_database()') !== 'intel_synthesis_restored'
    || $db->scalar('SHOW transaction_read_only') !== 'on') {
    throw new RuntimeException('Expected a read-only corpus restore.');
}

$store = app(DocumentIrStore::class);
$documents = [];
foreach ($db->table('intel_document_ir')->orderBy('content_sha256')->pluck('content_sha256') as $sha) {
    $documents[] = $store->get($sha) ?? throw new RuntimeException('Missing snapshot.');
}
if ($documents === []) {
    throw new RuntimeException('Empty corpus.');
}

foreach (['zstd3', 'zstd9', 'gzip9', 'irf1', 'irf2'] as $mode) {
    $write = $read = $bytes = 0;
    memory_reset_peak_usage();
    for ($i = 0; $i < 4; $i++) {
        foreach ($documents as $ir) {
            $raw = $ir->toCanonicalJson();
            $group = $mode === 'irf2' && strlen($raw) <= 262144;
            $frames = str_starts_with($mode, 'irf') && count($ir->parts) >= 5 && count($ir->parts) < 100000;
            $start = hrtime(true);
            $packed = $frames ? IrFrames::pack($ir, fn (string $value) => zstd_compress($value, 9), $group)
                : ($mode === 'gzip9' ? gzencode($raw, 9) : zstd_compress($raw, $mode === 'zstd3' ? 3 : 9));
            $write += hrtime(true) - $start;
            $bytes += strlen($packed);
            $start = hrtime(true);
            $decoded = $frames ? IrFrames::read(fn (int $at, int $len) => substr($packed, $at, $len), zstd_uncompress(...), strlen($packed))
                : ($mode === 'gzip9' ? gzdecode($packed) : zstd_uncompress($packed));
            $read += hrtime(true) - $start;
            if ($decoded !== $raw) {
                throw new RuntimeException('Codec round trip failed.');
            }
        }
    }
    echo json_encode(['mode' => $mode, 'files' => count($documents), 'bytes' => $bytes / 4, 'write_ms' => $write / 4e6,
        'read_ms' => $read / 4e6, 'peak_bytes' => memory_get_peak_usage()], JSON_THROW_ON_ERROR).PHP_EOL;
}
