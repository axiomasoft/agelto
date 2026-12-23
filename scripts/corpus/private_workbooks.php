<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Intelligence\Ir\WorkbookBlocks;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxCellIndex;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Runs only inside the disposable networkless PostgreSQL trial. Never emit XML or member identities.
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();
$db = DB::connection('intel');
$mode = $argv[1];
$database = $mode === 'restore' ? 'books_restored' : 'books_fixture';
if (! app()->environment('testing') || $db->scalar('select current_database()') !== $database
    || $db->scalar('select inet_client_addr()') !== null || ! file_exists('/.dockerenv')) {
    throw new RuntimeException('Private fixture required.');
}
if ($mode === 'init') {
    (require 'database/migrations/intel/2026_12_21_000007_create_intel_document_ir_table.php')->up();
    (require 'database/migrations/intel/2026_12_23_000001_create_intel_workbook_blocks.php')->up();
    $db->statement('CREATE TABLE source_proofs (sha char(64) PRIMARY KEY, cells text, xml text)');

    exit;
}
$store = app(DocumentIrStore::class);
if ($mode === 'write') {
    $path = '/tmp/checked.xlsx';
    $index = XlsxCellIndex::build($path);
    $sha = $index['source'];
    $proof = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    if ($proof['sha'] !== $sha || $proof['cells'] !== $index['digest']) {
        throw new RuntimeException('Independent cell proof failed.');
    }
    // A partial IR envelope holds only counters and addresses. No display grid or inference here.
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::TextGrid, '', 'xlsx', meta: [
        'workbook_manifest' => ['cell_index' => $index],
    ]);
    $store->put($sha, $ir);
    if ($store->get($sha)?->toCanonicalJson() !== $ir->toCanonicalJson()) {
        throw new RuntimeException('Incomplete IR write.');
    }
    WorkbookBlocks::forEnvelope($sha, $ir)->persist($path, $index);
    $db->table('source_proofs')->insert($proof);

    exit;
}
if ($mode !== 'restore' || file_exists('/input') || file_exists('/tmp/checked.xlsx')
    || $db->scalar('show transaction_read_only') !== 'on') {
    throw new RuntimeException('Restore requires an isolated read-only copy.');
}
$books = $cells = $bytes = $parts = $formulas = $blocks = 0;
foreach ($db->table('source_proofs')->get() as $proof) {
    $ir = $store->get($proof->sha);
    $storage = WorkbookBlocks::forEnvelope($proof->sha, $ir);
    $directory = $storage->directory();
    $index = $directory['index'];
    $hash = hash_init('sha256');
    foreach ($index['blocks'] as $n => $block) {
        hash_update($hash, $storage->cells($n, $block));
        $blocks++;
    }
    if ($index !== $ir->meta['cell_index'] || hash_final($hash) !== $proof->cells) {
        throw new RuntimeException('Cell proof failed.');
    }
    $hash = hash_init('sha256');
    foreach ($directory['parts'] as $part) {
        $digest = hash_init('sha256');
        foreach ($storage->xml($part) as $chunk) {
            $bytes += strlen($chunk);
            hash_update($digest, $chunk);
        }
        hash_update($hash, $part['name']."\0".hash_final($digest)."\n");
        $parts++;
    }
    if (hash_final($hash) !== $proof->xml) {
        throw new RuntimeException('XML proof failed.');
    }
    $cells += $index['cells'];
    $formulas += $index['formulas'];
    $books++;
}
if ($books !== 32) {
    throw new RuntimeException('Missing private fixtures.');
}
echo json_encode(compact('books', 'cells', 'formulas', 'parts', 'bytes', 'blocks') + [
    'storage' => $db->scalar("SELECT pg_total_relation_size('intel_workbook_blocks')"),
    'indexes' => $db->scalar("SELECT pg_indexes_size('intel_workbook_blocks')"),
    'peak' => memory_get_peak_usage(true),
], JSON_THROW_ON_ERROR)."\n";
