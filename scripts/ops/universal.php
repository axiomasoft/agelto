<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Repositories\Procurement\Intelligence\Ir\WorkbookBlocks;
use App\Services\Procurement\Analyzers\ContractDraft\Pipeline\ContractDraftDeterministicExtractor;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Fixture\CorpusSource;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use App\Services\Procurement\Intelligence\Ir\ZipDocumentIr;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use App\Services\Procurement\Intelligence\Regions\RegionRequirements;
use App\Services\Procurement\Intelligence\Regions\ScheduleIntervals;
use App\Services\Procurement\Intelligence\Regions\Specification;
use App\Services\Procurement\Intelligence\Regions\VorDimensions;
use App\Services\Procurement\Prepare\Archive\ZipInventory;
use App\Services\Procurement\Prepare\Dispatcher\UnsupportedFormatStrategy;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\OfficeObjects;
use App\Support\Files\MimeDetector;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Synthetic inputs only. The worker never mounts the subject gold or the common corpus.
require __DIR__.'/universal-prepare.php';
require dirname(__DIR__, 2).'/vendor/autoload.php';
(require dirname(__DIR__, 2).'/bootstrap/app.php')->make(Kernel::class)->bootstrap();

function universalPrepare(array $item, array $known, array &$result): ?DocumentIrEnvelope
{
    $name = $item['code'].'.'.$item['source_format'];
    $source = CorpusSource::open('/inputs', $name, $item['size_bytes'], $item['sha256']);
    if (! $source || filesize($source->path) !== $item['size_bytes'] || hash_file('sha256', $source->path) !== $item['sha256']) {
        throw new RuntimeException('Invalid synthetic fixture.');
    }
    $head = file_get_contents($source->path, length: 65536);
    $mime = MimeDetector::of($head);
    $format = DocumentExtensionDetector::fromContent($mime, $head, $name, $source->path);
    $result['detected'] = $format;
    if ($format === 'zip' && ! getenv('UNIVERSAL_BASELINE')) {
        if (! getenv('UNIVERSAL_PREVIOUS')) {
            $inventory = ZipInventory::inspect($source->path);
            $result['inventory'] = ZipInventory::inspect($source->path, $known);

            return ZipDocumentIr::build($inventory);
        }
        $result['inventory'] = ZipInventory::inspect($source->path, $known);

        return null;
    }
    if (! in_array($format, ['xlsx', 'docx', 'txt', 'pdf', 'rtf', 'gge'], true)) {
        $unsupported = UnsupportedFormatStrategy::outcomeForEvidence(new DocumentHead(1, 1, 1),
            new DocumentFormatEvidence(null, $format ?? '', $mime, null, null, null));
        $result['stop'] = $unsupported->result->reason->value;

        return null;
    }
    if ($format === 'txt') {
        return app(DocumentIrBuilder::class)->build(RepresentationKind::Text, file_get_contents($source->path), $format);
    }
    [$kind, $bytes, $meta] = app(BoundedToolProcess::class)->inWorkspace('universal_', static function ($dir) use ($source, $format, &$result) {
        return extractCorpusDocument($source->path, $format, $dir, $result);
    });

    $meta['office_objects'] = OfficeObjects::inspect($source->path, $format);

    return app(DocumentIrBuilder::class)->build($kind, $bytes, $format, meta: $meta);
}

function universalRead(DocumentIrEnvelope $ir, array $known): array
{
    $parts = [];
    foreach ($ir->parts as $i => $part) {
        $sheet = $part['source_sheet'] ?? null;
        $page = $part['page'] ?? null;
        if ($sheet !== null || $part['kind'] === 'flow') {
            $parts[] = [
                'address' => $sheet === null ? "page:$page" : "sheet:$sheet",
                'rows' => iterator_to_array($ir->sourceRows($i)),
                'geometry' => $part['geometry'] ?? null,
                'word_rows' => $part['word_rows_v2'] ?? $part['word_rows'] ?? [],
            ];
        }
    }

    $plan = app(RegionPlanner::class)->plan($ir);
    $contracts = [];
    foreach ($plan as $region) {
        if ($region['analyzer'] !== 'contract_draft') {
            continue;
        }
        $manifest = FragmentManifest::fromRegion(SubjectRef::procurement(1), 1, 1, $region['text'], hash('sha256', $region['text']));
        $proposal = app(ContractDraftDeterministicExtractor::class)->extract($manifest);
        $terms = [];
        foreach ($proposal['terms'] as $term) {
            $evidence = $term['evidence'][0];
            $term['address'] = $manifest->part($evidence['fragment_id'])?->sourceAddress;
            if (isset($term['evidence'][1]['fragment_id'])) {
                $term['unit_address'] = $manifest->part($term['evidence'][1]['fragment_id'])?->sourceAddress;
            }
            $terms[] = $term;
        }
        $contracts[] = ['addresses' => $region['addresses'], 'rows' => $terms];
    }

    $estimates = getenv('UNIVERSAL_BASELINE') ? [] : app(RegionEstimates::class)->parse($ir);
    $links = $ir->meta['formula_links'] ?? [];
    foreach ($estimates as $table) {
        array_push($links, ...($table['continuations'] ?? []));
    }

    return [
        'builder' => $ir->builderVersion,
        'sha' => hash('sha256', $ir->toCanonicalJson()),
        'sheets' => $ir->meta['source_sheets'] ?? [],
        'gaps' => $ir->meta['gaps'] ?? [],
        'archive' => $ir->sourceExt === 'zip' ? ZipDocumentIr::inventory($ir, $known) : null,
        'bytes' => $ir->sourceExt !== 'zip' && PreparedIrBytes::restore($ir, $ir->meta['prepared_sha256']) !== null,
        'parts' => $parts,
        'plan' => $plan,
        'flow' => in_array($ir->sourceExt, ['pdf', 'doc', 'docx', 'rtf', 'odt'], true) ? app(FlowEstimateParser::class)->parse($ir) : null,
        'contracts' => $contracts,
        'specifications' => class_exists(Specification::class)
            ? Specification::inspect($ir) : [],
        'requirements' => getenv('UNIVERSAL_PREVIOUS') ? [] : RegionRequirements::inspect($ir),
        'supplement' => method_exists($ir, 'supplementalRows') ? $ir->supplementalRows() : [],
        'preview' => method_exists(RegionEstimates::class, 'inspect') ? app(RegionEstimates::class)->inspect($ir) : [],
        'quantities' => getenv('UNIVERSAL_PREVIOUS') ? [] : VorDimensions::inspect($ir),
        'schedules' => class_exists(ScheduleIntervals::class) ? ScheduleIntervals::parse($ir) : [],
        'xml' => method_exists($ir, 'sourceXml') ? iterator_to_array($ir->sourceXml()) : [],
        'links' => $links,
        'estimates' => $estimates,
        'native' => $ir->sourceExt === 'gge'
            ? json_decode($ir->parts[0]['tree']['raw'], true, flags: JSON_THROW_ON_ERROR)['items'] : [],
    ];
}

function universalCpu(): int
{
    $total = 0;
    foreach ([getrusage(), getrusage(1)] as $usage) {
        foreach (['ru_utime', 'ru_stime'] as $key) {
            $total += $usage[$key.'.tv_sec'] * 1000000 + $usage[$key.'.tv_usec'];
        }
    }

    return $total;
}

$restore = ($argv[1] ?? '') === 'restore';
$db = DB::connection('intel');
if ($db->scalar('select current_database()') !== ($restore ? 'intel_universal_restored' : 'intel_universal_source')
    || ($restore ? $db->scalar('show transaction_read_only') !== 'on' : $db->table('intel_document_ir')->exists())) {
    throw new RuntimeException('Expected a private PostgreSQL fixture.');
}
$store = app()->makeWith(DocumentIrStore::class, ['storageMode' => DocumentIrStore::MODE_INLINE_ZSTD]);
$index = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$known = array_column($index, 'code', 'sha256');
foreach ($index as $item) {
    $start = hrtime(true);
    $cpu = universalCpu();
    memory_reset_peak_usage();
    $sha = $item['sha256'];
    $result = ['code' => $item['code'], 'source' => $sha, 'gaps' => []];
    try {
        $ir = $restore ? $store->get($sha) : universalPrepare($item, $known, $result);
    } catch (ToolFailed $e) {
        $ir = null;
        $result['stop'] = $e->reason ?? ($e->getMessage() === 'page_ocr_error' ? 'page_ocr_error' : 'tool_failed');
    }
    if ($ir !== null) {
        if (! $restore && (! $store->put($sha, $ir) || $store->put($sha, $ir)
            || $store->get($sha)?->toCanonicalJson() !== $ir->toCanonicalJson())) {
            throw new RuntimeException('IR deduplication or round trip failed.');
        }
        if ($ir->sourceExt === 'xlsx' && ! getenv('UNIVERSAL_PREVIOUS')) {
            $storage = WorkbookBlocks::forEnvelope($sha, $ir);
            if (! $restore) {
                $file = CorpusSource::open('/inputs', $item['code'].'.xlsx', $item['size_bytes'], $sha);
                $storage->persist($file->path, $ir->meta['cell_index'] ?? null);
            }
            $directory = $storage->directory();
            $index = $directory['index'];
            $hash = hash_init('sha256');
            foreach ($index['blocks'] as $number => $block) {
                hash_update($hash, $storage->cells($number, $block));
            }
            if (hash_final($hash) !== $index['digest']) {
                throw new RuntimeException('Incomplete workbook.');
            }
            foreach ($directory['parts'] as $part) {
                foreach ($storage->xml($part) as $chunk) {
                    // Exhaust every authenticated part including the last CRC and digest check.
                }
            }
            $result['workbook'] = ['cells' => $index['cells'], 'formulas' => $index['formulas'],
                'parts' => count($directory['parts']), 'digest' => hash('sha256', json_encode($directory, JSON_THROW_ON_ERROR))];
        }
        foreach ($ir->parts as $i => $part) {
            if ($store->part($sha, $i) !== $part) {
                throw new RuntimeException('IR address mismatch.');
            }
        }
        $result['ir'] = universalRead($ir, $known);
        if (! $restore && $ir->sourceExt === 'zip' && $result['ir']['archive'] !== $result['inventory']) {
            throw new RuntimeException('Archive inventory differs from direct inspection.');
        }
        $result['compressed'] = $db->table('intel_document_ir')->where('content_sha256', $sha)->value('ir_bytes_compressed');
    }
    unset($ir);
    $result['wall_us'] = intdiv(hrtime(true) - $start, 1000);
    $result['cpu_us'] = universalCpu() - $cpu;
    $result['peak'] = memory_get_peak_usage();
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
    unset($result);
}
