<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Intelligence\Ir\WorkbookBlocks;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Workbook\WorkbookInspection;
use App\Services\Procurement\Intelligence\Workbook\WorkbookStrings;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxCellIndex;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Runs only inside the disposable networkless PostgreSQL trial. Never emit XML or member identities.
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();
$db = DB::connection('intel');
$mode = $argv[1];
$measure = getenv('WORKBOOK_STORAGE_METRICS') === '1';
$database = in_array($mode, ['restore', 'restore-legacy'], true) ? 'books_restored' : 'books_fixture';
if (! app()->environment('testing') || $db->scalar('select current_database()') !== $database
    || $db->scalar('select inet_client_addr()') !== null || ! file_exists('/.dockerenv')) {
    throw new RuntimeException('Private fixture required.');
}
if ($mode === 'init') {
    (require 'database/migrations/intel/2026_12_21_000007_create_intel_document_ir_table.php')->up();
    (require 'database/migrations/intel/2026_12_23_000001_create_intel_workbook_blocks.php')->up();
    (require 'database/migrations/intel/2026_12_23_000002_create_intel_workbook_staging.php')->up();
    $db->statement('CREATE TABLE source_proofs (sha char(64) PRIMARY KEY, cells text, xml text, inspection jsonb NOT NULL)');
    if ($measure) {
        $db->statement('CREATE UNLOGGED TABLE write_metrics (staging bigint NOT NULL, reused bigint NOT NULL, write_wal bigint NOT NULL, replay_wal bigint NOT NULL)');
    }

    exit;
}
$store = app(DocumentIrStore::class);
if (in_array($mode, ['kill-cells', 'kill-xml', 'resume'], true)) {
    $path = '/tmp/checked.xlsx';
    file_put_contents($path, stream_get_contents(STDIN, 1048576));
    $sha = hash_file('sha256', $path);
    $active = $db->table('intel_workbook_blocks');
    $pending = $db->table('intel_workbook_staging')->whereIn('stream', ['cells', 'xml']);
    $prior = $pending->selectRaw("stream || ':' || ordinal AS part, ciphertext")->pluck('ciphertext', 'part')->all();
    if ($active->exists() || count($prior) !== match ($mode) {
        'kill-cells' => 0, 'kill-xml' => 6, 'resume' => 11,
    }) {
        throw new RuntimeException('Invalid staged workbook.');
    }
    if ($mode === 'kill-cells') {
        $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::TextGrid, '', 'xlsx');
        $store->put($sha, $ir);
    }
    $storage = WorkbookBlocks::forEnvelope($sha, $store->get($sha));
    $storage->persist($path, null, static function (string $stream, int $ordinal) use ($prior, $mode): void {
        if (isset($prior["$stream:$ordinal"])) {
            throw new RuntimeException('A confirmed block was rewritten.');
        }
        if (($mode === 'kill-cells' && "$stream:$ordinal" === 'cells:5') || ($mode === 'kill-xml' && "$stream:$ordinal" === 'xml:2')) {
            fwrite(STDERR, $mode.PHP_EOL);
            posix_kill(getmypid(), SIGKILL);
        }
    });
    unlink($path);
    $published = $active->selectRaw("stream || ':' || ordinal AS part, ciphertext")->pluck('ciphertext', 'part')->all();
    if (array_diff_assoc($prior, $published) !== [] || $pending->exists()) {
        throw new RuntimeException('Unstable workbook publication.');
    }
    $directory = $storage->directory();
    $hash = hash_init('sha256');
    foreach ($directory['index']['blocks'] as $n => $block) {
        hash_update($hash, $storage->cells($n, $block));
    }
    $cells = hash_final($hash);
    $hash = hash_init('sha256');
    foreach ($directory['parts'] as $part) {
        $digest = hash_init('sha256');
        foreach ($storage->xml($part) as $chunk) {
            hash_update($digest, $chunk);
        }
        hash_update($hash, $part['name']."\0".hash_final($digest)."\n");
    }
    $xml = hash_final($hash);
    echo json_encode(compact('sha', 'cells', 'xml'), JSON_THROW_ON_ERROR);
    exit;
}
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
    $start = $measure ? $db->scalar('SELECT pg_current_wal_insert_lsn()') : null;
    $store->put($sha, $ir);
    if ($store->get($sha)?->toCanonicalJson() !== $ir->toCanonicalJson()) {
        throw new RuntimeException('Incomplete IR write.');
    }
    $storage = WorkbookBlocks::forEnvelope($sha, $ir);
    $staging = null;
    $storage->persist($path, $index, $measure ? static function (string $stream, int $ordinal) use ($db, &$staging): void {
        if ($stream === 'directory' && $ordinal === 0) {
            $staging = $db->scalar("SELECT pg_total_relation_size('intel_workbook_staging')");
        }
    } : null);
    if ($measure) {
        $snapshot = static fn () => $db->table('intel_workbook_blocks')->where('content_sha256', $sha)
            ->selectRaw("stream || ':' || ordinal AS part, xmin::text AS version")
            ->orderBy('stream')->orderBy('ordinal')->pluck('version', 'part')->all();
        $versions = $snapshot();
        $written = $db->scalar('SELECT pg_current_wal_insert_lsn()');
        if ($store->put($sha, $ir)) {
            throw new RuntimeException('Unexpected duplicate envelope.');
        }
        $storage->persist($path, $index, static fn () => throw new RuntimeException('Unexpected duplicate write.'));
        $replayed = $db->scalar('SELECT pg_current_wal_insert_lsn()');
        if ($versions === [] || $versions !== $snapshot() || $db->table('intel_workbook_staging')->exists()) {
            throw new RuntimeException('Published blocks changed on replay.');
        }
        $db->insert('INSERT INTO write_metrics VALUES (?, ?, pg_wal_lsn_diff(?, ?), pg_wal_lsn_diff(?, ?))',
            [$staging, count($versions), $written, $start, $replayed, $written]);
    }
    $proof['inspection'] = json_encode($proof['inspection'], JSON_THROW_ON_ERROR);
    $db->table('source_proofs')->insert($proof);

    exit;
}
if (! in_array($mode, ['restore', 'restore-legacy'], true) || file_exists('/input') || file_exists('/tmp/checked.xlsx')
    || $db->scalar('show transaction_read_only') !== 'on') {
    throw new RuntimeException('Restore requires an isolated read-only copy.');
}
$books = $cells = $bytes = $parts = $formulas = $blocks = 0;
$empty = ['dictionary' => 0, 'references' => 0, 'cached' => 0, 'uncached' => 0, 'cached_errors' => 0, 'uncached_errors' => 0, 'literal_errors' => 0];
$totals = $empty;
foreach ($db->table('source_proofs')->get() as $proof) {
    $ir = $store->get($proof->sha);
    $storage = WorkbookBlocks::forEnvelope($proof->sha, $ir);
    $directory = $storage->directory();
    $index = $directory['index'];
    $hash = hash_init('sha256');
    $factsHash = hash_init('sha256');
    $counts = $empty;
    $dictionary = [];
    $resolved = hash_init('sha256');
    foreach ($directory['parts'] as $entry) {
        if ($entry['name'] !== 'xl/sharedStrings.xml') {
            continue;
        }
        foreach (WorkbookStrings::read($storage->xml($entry)) as $string) {
            $value = hash('sha256', $string, true);
            $dictionary[] = $value;
            hash_update($resolved, $value);
        }
    }
    $counts['dictionary'] = count($dictionary);
    foreach ($index['blocks'] as $n => $block) {
        $data = $storage->cells($n, $block);
        hash_update($hash, $data);
        foreach (explode("\n", rtrim($data, "\n")) as $record) {
            $cell = json_decode($record, true, 4, JSON_THROW_ON_ERROR);
            if ($cell[2] === 's') {
                $value = $dictionary[(int) $cell[5]] ?? throw new RuntimeException('Missing dictionary entry.');
                hash_update($resolved, "sheet:$cell[0]!$cell[1]\0".$value);
                $counts['references']++;
            }
        }
        $check = WorkbookInspection::inspect($data, 'formula', [], WorkbookInspection::initial(), true);
        foreach ($check['facts'] as $fact) {
            $formula = $fact['formula'];
            $cache = $fact['cache'];
            $error = (int) ($fact['status'] === 'cell_error');
            hash_update($factsHash, $fact['address']."\t".$formula.$cache.$error."\n");
            if ($formula === '1') {
                $bucket = $cache === '1' ? 'cached' : 'uncached';
                $counts[$bucket]++;
                $counts[$bucket.'_errors'] += $error;
            } else {
                $counts['literal_errors']++;
            }
        }
        $blocks++;
    }
    $expected = json_decode($proof->inspection, true, flags: JSON_THROW_ON_ERROR);
    if (hash_final($resolved) !== $expected['resolved_digest']) {
        throw new RuntimeException('Dictionary content or cell reference mismatch.');
    }
    if (hash_final($factsHash) !== $expected['digest'] || $index['formulas'] !== $counts['cached'] + $counts['uncached']) {
        throw new RuntimeException('Formula address or count mismatch.');
    }
    foreach ($counts as $key => $value) {
        if ($value !== $expected[$key]) {
            throw new RuntimeException('Formula cache or cell error mismatch.');
        }
        $totals[$key] += $value;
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
if ($books !== ($mode === 'restore-legacy' ? 18 : 32)) {
    throw new RuntimeException('Missing private fixtures.');
}
echo json_encode(compact('books', 'cells', 'formulas', 'parts', 'bytes', 'blocks') + $totals + [
    'storage' => $db->scalar("SELECT pg_total_relation_size('intel_workbook_blocks')"),
    'indexes' => $db->scalar("SELECT pg_indexes_size('intel_workbook_blocks')"),
    'peak' => memory_get_peak_usage(true),
], JSON_THROW_ON_ERROR)."\n";
