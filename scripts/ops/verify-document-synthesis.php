<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Extraction\Tracks\Native\GsfxEstimateMapper;
use App\Services\Procurement\Fixture\CorpusSource;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;
use App\Services\Procurement\Intelligence\Ir\IrFrames;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use App\Services\Procurement\Prepare\NativeEstimateParser;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\OcrConverter;
use App\Services\Procurement\Prepare\Tools\OfficeObjects;
use App\Services\Procurement\Prepare\Tools\PageBatchOcr;
use App\Services\Procurement\Prepare\Tools\PdfBatchArtifact;
use App\Services\Procurement\Prepare\Tools\PdfPageGeometry;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Services\Procurement\Prepare\Tools\SpreadsheetSheetHeaderReader;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Screening\EstimateCandidateScanner;
use App\Support\Files\MimeDetector;
use App\Support\Numbers\DecimalNormalizer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ToolContext;

// Run in an isolated dev container with temporary storage and test dependencies.
// stdout contains counts only. Neither corpus profiles nor gold participate in extraction.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function readCorpusJson(string $path): array
{
    return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

function extractCorpusDocument(string $path, string $format, string $dir, array &$result): array
{
    $ctx = ToolContext::make();
    $deadline = hrtime(true) / 1e9 + 230;
    if (in_array($format, ['xls', 'xlsx'], true)) {
        $renderer = app(TextGridRenderer::class);
        $headers = $format === 'xlsx'
            ? app(SpreadsheetSheetHeaderReader::class)->listXlsxSheetHeaders($path)
            : $renderer->listXlsSheetHeaders($path, execution: $ctx);
        $result['sheets_expected'] = $headers === null ? null : count($headers);
        $result['hidden'] = $headers === null ? null : count(array_filter($headers, static fn ($sheet) => $sheet['state'] !== 'visible'));
        $rendered = $renderer->render($path, $format, execution: $ctx, allowRust: false);
        if (! $rendered) {
            throw new UnexpectedValueException('grid_unavailable');
        }
        $manifest = $rendered['workbook_manifest'];
        $sourceSheets = $manifest['source_sheets'] ?? [];
        $result['inventory'] = count($sourceSheets);
        $result['additional_sheets_with_values'] = count(array_filter($sourceSheets, static fn ($sheet) => $sheet['extra'] !== []));
        $result['extra'] = array_sum(array_map('count', array_column($sourceSheets, 'extra')));
        $result['formulas'] = array_sum(array_map('count', array_column($sourceSheets, 'formulas')));
        if (array_any($sourceSheets, static fn ($sheet) => $sheet['truncated'])) {
            $result['gaps'][] = 'sheet_limit';
        }
        $result['sheets'] = $rendered['sheets'];
        $result['grid_rows'] = $rendered['rows'];
        $result['merges'] = array_sum(array_map('count', $manifest['grid_merges']));
        if ($headers === null || array_column($headers, 'name') !== array_column($sourceSheets, 'name') || array_column($headers, 'state') !== array_column($sourceSheets, 'state')) {
            $result['gaps'][] = 'sheet_inventory';
        }

        return [RepresentationKind::TextGrid, $rendered['text'], ['workbook_manifest' => $manifest]];
    }

    if ($format === 'gsfx') {
        $parsed = app(NativeEstimateParser::class)->parseLocal($path, $format, execution: $ctx);
        $result['entries'] = count($parsed['entries']);
        $result['native_positions'] = $parsed['positions'];

        $meta = $parsed['meta'];
        $meta['has_attachments'] = array_any($parsed['entries'], static fn ($entry): bool => str_starts_with($entry->path, 'Attachments/'));
        if ($meta['has_attachments']) {
            $result['gaps'][] = 'attachments';
        }

        return [$parsed['kind'], $parsed['json'], $meta];
    }

    $geometry = [];
    if ($format === 'pdf') {
        $tools = app(PageBatchOcr::class);
        $count = $tools->pageCount($path, $dir, $ctx, $deadline);
        $result['pages_expected'] = $count;
        $pages = [];
        $stream = fopen('php://memory', 'w+b');
        $remaining = PdfPageGeometry::MAX_WORDS;
        try {
            for ($start = 0; $start < $count; $start += 4) {
                $batch = $tools->batch($path, $dir, new PrepareRange($start, min($start + 4, $count)), $ctx, $deadline);
                $blob = PdfBatchArtifact::encode($batch);
                fwrite($stream, $blob);
                PdfBatchArtifact::extract($stream, strlen($blob), $geometry, $remaining);
                array_push($pages, ...$batch->pages);
            }
            rewind($stream);
            $text = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    } else {
        $image = $format === 'jpg';
        if ($image) {
            $pdf = $dir.'/image.pdf';
            app(OcrConverter::class)->run($path, $pdf, $dir.'/sidecar.txt', requirePdfChainTail: false, execution: $ctx);
        } elseif (in_array($format, ['rtf', 'doc', 'docx'], true)) {
            $pdf = app(LibreOfficeConverter::class)->toPdf($path, $dir, execution: $ctx);
        } else {
            throw new UnexpectedValueException('unknown_format');
        }
        $read = app(PdfTextExtractor::class)->extractAnchoredPages($pdf, $dir, $ctx, $deadline, ! $image, $image ? PageTextStatus::OcrText : PageTextStatus::NativeText);
        $text = $read['text'];
        $pages = $read['pages'];
        $geometry = $read['page_geometry'] ?? [];
        $result['pages_expected'] = $read['page_count'];
    }
    if (in_array('qpdf_warning', array_column($pages, 'evidence'), true)) {
        $result['gaps'][] = 'qpdf_warning';
    }
    $result['pages'] = count($pages);
    $result['page_status'] = array_count_values(array_map(static fn ($p) => $p->status->value, $pages));
    $quality = isset($result['page_status']['ocr_text']) ? 'ocr_high' : 'native';
    if (array_column($pages, 'page') !== range(1, $result['pages_expected']) || array_any($pages, static fn ($p) => ! $p->status->covered())) {
        $result['gaps'][] = 'page_coverage';
        $quality = 'ocr_low';
    }

    $result['geometry_pages'] = count($geometry);
    if (count($geometry) !== count($pages)) {
        $result['gaps'][] = 'geometry_missing';
        $geometry = null;
    }

    return [RepresentationKind::Text, $text, ['page_geometry' => $geometry, 'page_count' => count($pages), 'ocr_quality' => $quality]];
}

function analyseCorpusInput(RepresentationKind $kind, string $text, array $merges, DocumentIrEnvelope $ir): array
{
    if ($kind === RepresentationKind::StructuredXml) {
        $estimate = (new GsfxEstimateMapper)->map(json_decode($text, true, flags: JSON_THROW_ON_ERROR), null);

        return ['rows' => array_values(array_filter($estimate['rows'], static fn ($row) => $row['row_type'] === 'item')), 'estimates' => 1, 'digest' => hash('sha256', serialize($estimate))];
    }
    if ($kind === RepresentationKind::TextGrid) {
        $parsed = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($text, gridMerges: $merges);

        return ['rows' => $parsed['items'], 'estimates' => null, 'fallback' => $parsed['requires_header_fallback'], 'digest' => hash('sha256', serialize($parsed))];
    }

    $analysis = (new FlowEstimateParser)->parse($ir);

    return ['rows' => $analysis['items'], 'estimates' => null, 'digest' => hash('sha256', json_encode($analysis, JSON_THROW_ON_ERROR)), 'flow_issues' => $analysis['issues']];
}

function signalBatches(string $text): array
{
    $hash = hash_init('sha256');
    $last = $count = 0;
    foreach ((new EstimateCandidateScanner)->batches($text) as $batch) {
        if ($batch['first'] !== $last + 1 || $batch['last'] < $batch['first'] || mb_strlen($batch['text']) > 6144) {
            throw new UnexpectedValueException('signal_batch');
        }
        hash_update($hash, serialize($batch));
        $last = $batch['last'];
        $count++;
    }

    return ['regions' => $last, 'batches' => $count, 'digest' => hash_final($hash)];
}

function verifyCorpusSource(array $fixture, array &$result, ?DocumentIrStore $store): array
{
    $source = CorpusSource::open(resource_path('corpus/estimates/sources'), $fixture['source_path'], $fixture['size_bytes'], $fixture['sha256']);
    if (! $source || filesize($source->path) !== $fixture['size_bytes'] || hash_file('sha256', $source->path) !== $fixture['sha256']) {
        throw new UnexpectedValueException('invalid_input');
    }
    $result['verified'] = true;
    $head = file_get_contents($source->path, length: 65_536);
    $format = DocumentExtensionDetector::fromContent(MimeDetector::of($head), $head, localPath: $source->path);
    $result['detected'] = $format;
    if ($format !== $fixture['source_format']) {
        $result['declared'] = $fixture['source_format'];
    }
    [$kind, $text, $meta] = app(BoundedToolProcess::class)->inWorkspace('synthesis_', static function ($dir) use ($source, $format, &$result) {
        return extractCorpusDocument($source->path, $format ?? '', $dir, $result);
    });

    $objects = OfficeObjects::inspect($source->path, $format);
    if ($objects !== []) {
        $meta['office_objects'] = $objects;
        $result['gaps'][] = 'embedded_objects';
        $result['office_objects'] = count($objects);
        // Verify bounded local member bytes, never resolve external links.
        $zip = new ZipArchive;
        if ($zip->open($source->path, ZipArchive::CHECKCONS) === true) {
            $budget = 8 * 1024 * 1024;
            try {
                foreach ($objects as [$index, $type, $size, $crc]) {
                    if ($index < 0 || $size < 1 || $size > $budget) {
                        continue;
                    }
                    $budget -= $size;
                    $data = $zip->getFromIndex($index, $size + 1);
                    if (is_string($data) && strlen($data) === $size && crc32($data) === $crc) {
                        $result['office_verified'] = ($result['office_verified'] ?? 0) + 1;
                        if ($type === 'media' && str_starts_with(MimeDetector::of($data), 'image/')) {
                            $result['office_images'] = ($result['office_images'] ?? 0) + 1;
                        }
                    }
                    unset($data);
                }
            } finally {
                $zip->close();
            }
        }
    }
    $result['prepared_bytes'] = strlen($text);
    $sha = hash('sha256', $text);
    $candidateCount = 0;
    if ($kind === RepresentationKind::StructuredXml) {
        $candidateCount = (int) ($result['native_positions'] > 0);
    } else {
        foreach ((new EstimateCandidateScanner)->scan($text) as $candidate) {
            $candidateCount++;
            $result['first_signal'] ??= $candidate['address'];
        }
    }
    if ($kind !== RepresentationKind::StructuredXml) {
        $batches = signalBatches($text);
        $result['signal_batches'] = $batches['batches'];
        if ($batches['regions'] !== $candidateCount) {
            $result['gaps'][] = 'signal_count';
        }
    }
    $result['signals'] = $candidateCount;
    $result['signal'] = $candidateCount > 0 || ($result['gaps'] === [] && ($result['sheets'] ?? 0) === ($result['inventory'] ?? 0)) ? $candidateCount > 0 : null;
    $ir = (new DocumentIrBuilder)->build($kind, $text, $format, meta: $meta);
    $before = analyseCorpusInput($kind, $text, $meta['workbook_manifest']['grid_merges'] ?? [], $ir);
    $result['flow_issues'] = $before['flow_issues'] ?? null;
    if ($kind === RepresentationKind::TextGrid && $fixture['gold_path'] !== null) {
        $direct = (new DeterministicSpreadsheetEstimateParser(libreOffice: app(LibreOfficeConverter::class)))->parse($source->path, $format);
        $result['direct_items_same'] = $before['rows'] === $direct['items'];
        if (! $result['direct_items_same']) {
            $result['gaps'][] = 'workbook_vs_grid';
        }
        unset($direct);
    }
    unset($source, $meta, $text);
    $json = $ir->toCanonicalJson();
    $result['json_bytes'] = strlen($json);
    $hash = hash('sha256', $json);
    $compressed = zstd_compress($json, 9);
    if (count($ir->parts) >= 5) {
        $frames = IrFrames::pack($ir, static fn (string $data): string => zstd_compress($data, 9),
            strlen($json) <= 262144 && config()->boolean('intel.ir.group_frames'));
        $read = static fn (int $offset, int $len): string => substr($frames, $offset, $len);
        foreach ($ir->parts as $index => $part) {
            $one = IrFrames::read($read, zstd_uncompress(...), strlen($frames), $index);
            if (json_decode($one, true, flags: JSON_THROW_ON_ERROR) !== $part) {
                throw new UnexpectedValueException('part_mismatch');
            }
        }
        $result['individual_parts'] = count($ir->parts);
        $result['inline_bytes'] = strlen($frames);
        $recovered = IrFrames::read($read, zstd_uncompress(...), strlen($frames));
    } else {
        $recovered = zstd_uncompress($compressed);
        $result['inline_bytes'] = strlen($compressed);
    }
    unset($json);
    $result['zstd_bytes'] = strlen($compressed);
    $decoded = DocumentIrEnvelope::fromDecoded(
        json_decode($recovered, true, flags: JSON_THROW_ON_ERROR),
        $ir->structuralFingerprint, $ir->piiState, $ir->redactorVersion, $ir->kindFlags, $ir->ocrQuality, $ir->builderVersion, $ir->sourceExt,
    );
    if ($store !== null) {
        $id = $fixture['sha256'];
        if (! $store->put($id, $ir) || $store->put($id, $ir)) {
            throw new UnexpectedValueException('dedup');
        }
        $decoded = $store->get($id);
        if ($decoded === null) {
            throw new UnexpectedValueException('db_missing');
        }
        if (isset($result['individual_parts'])) {
            foreach ($ir->parts as $index => $part) {
                if ($store->part($id, $index) !== $part) {
                    throw new UnexpectedValueException('db_part');
                }
            }
        }
    }
    unset($ir);
    if (! hash_equals($hash, hash('sha256', $decoded->toCanonicalJson()))) {
        throw new UnexpectedValueException('ir_digest');
    }
    $result['db_read'] = $store !== null;
    $result['parts'] = count($decoded->parts);
    $result['pii'] = $decoded->piiState->value;
    if (($decoded->meta['flow']['gaps'] ?? []) !== []) {
        $result['gaps'][] = 'flow';
        $result['flow_gaps'] = count($decoded->meta['flow']['gaps']);
    }
    if (isset($result['inventory'])) {
        $savedSheets = $decoded->meta['source_sheets'] ?? [];
        $result['ir_sheets'] = count($savedSheets);
        if ($result['inventory'] !== $result['ir_sheets']
             || $result['formulas'] !== array_sum(array_map('count', array_column($savedSheets, 'formulas')))
             || $result['extra'] !== array_sum(array_map('count', array_column($savedSheets, 'extra')))) {
            $result['gaps'][] = 'inventory_mismatch';
        }
        if ($result['inventory'] !== $result['sheets']) {
            $result['gaps'][] = 'outside_grid';
        }
    }
    $result['mapped'] = $result['unmapped'] = 0;
    $result['blocks'] = $result['tables'] = $result['cells'] = 0;
    foreach ($decoded->parts as $part) {
        $result['mapped'] += count($part['geometry']['words'] ?? []);
        $result['unmapped'] += $part['geometry']['unmapped'] ?? 0;
        foreach ($part['blocks'] ?? [] as $block) {
            $result['blocks']++;
            $result['tables'] += (int) ($block['type'] === 'table' || ($block['role'] ?? null) === 'header');
            $result['cells'] += count($block['cells'] ?? []);
        }
        if ($part['kind'] === 'grid' && $part['explicit_sheet']) {
            foreach ($part['rows'] as $row) {
                // Exclude the technical [sheet:N:row:R] markers and the leading row index.
                $result['cells'] += count(array_filter($row, static fn ($cell) => $cell[0] > 0));
            }
        }
    }
    $bytes = PreparedIrBytes::restore($decoded, $sha);
    $result['restored'] = $bytes !== null;
    if ($bytes === null) {
        $result['gaps'][] = $result['pii'] === 'redacted' ? 'redacted' : 'restore';
    } elseif (isset($before['digest'])) {
        $after = analyseCorpusInput($kind, $bytes, $decoded->meta['grid_merges'] ?? [], $decoded);
        if (isset($batches)) {
            $result['batches_same'] = $batches === signalBatches($bytes);
            if (! $result['batches_same']) {
                $result['gaps'][] = 'signal_replay';
            }
        }
        $result['analysis_digest'] = $after['digest'];
        $result['analysis_same'] = $before === $after;
        if (! $result['analysis_same']) {
            $result['gaps'][] = 'analysis_replay';
        }
    }
    if ($before['fallback'] ?? false) {
        $result['gaps'][] = 'needs_header';
    }
    $result['estimates'] = $before['estimates'];
    if ($fixture['expected_estimates'] > 0 && $before['estimates'] === null) {
        $result['gaps'][] = 'estimate_count_unknown';
    }

    return $before['rows'];
}

function countResources(array $items): int
{
    return array_sum(array_map(static fn ($item) => count($item['resources'] ?? []), $items));
}

// Require the same owner and position order before scoring a field. Do not give
// credit for a number merely occurring somewhere on the page.
function compareCorpusGold(array $fixture, array $items, array &$result): void
{
    $result['positions'] = count($items);
    $result['resources'] = countResources($items);
    $result['addresses'] = count(array_unique(array_filter(array_column($items, 'source_location'))));
    if ($fixture['gold_path'] === null) {
        if ($fixture['expected_estimates'] > 0) {
            $result['gaps'][] = 'no_gold';
        }

        return;
    }
    $gold = readCorpusJson(resource_path('corpus/estimates/gold/'.$fixture['code'].'.gold.json'));
    $rows = array_merge(...array_column($gold['estimates'], 'rows'));
    $expected = array_values(array_filter($rows, static fn ($row) => $row['row_type'] === 'item'));
    $result['gold_rows'] = count($rows);
    $result['gold_positions'] = count($expected);
    $result['gold_resources'] = countResources($expected);
    $result['matched_names'] = $result['matched_resources'] = 0;
    $result['units'] = $result['gold_units'] = $result['numbers'] = $result['gold_numbers'] = 0;
    foreach ($expected as $index => $row) {
        $found = $items[$index] ?? [];
        $owned = ($found['name'] ?? null) === $row['name']
            && ($row['source_position_number'] === null || ($found['source_position_number'] ?? $found['num'] ?? null) === $row['source_position_number']);
        $result['matched_names'] += (int) $owned;
        foreach ($row['resources'] as $i => $resource) {
            $result['matched_resources'] += (int) ($owned && ($found['resources'][$i]['name'] ?? null) === $resource['name']);
        }
        if ($row['unit'] !== null) {
            $result['gold_units']++;
            $result['units'] += (int) ($owned && ($found['unit'] ?? null) === $row['unit']);
        }
        foreach (['quantity', 'unit_price_base', 'unit_price_curr', 'total_price_base', 'total_price_curr'] as $field) {
            if ($row[$field] === null) {
                continue;
            }
            $result['gold_numbers']++;
            $actual = DecimalNormalizer::normalize($found[$field] ?? null);
            $reference = DecimalNormalizer::normalize($row[$field]);
            if ($owned && $reference !== null && $actual !== null && bccomp($actual, $reference, max(strlen($reference), strlen($actual))) === 0) {
                $result['numbers']++;
            }
        }
    }
    if ($result['positions'] !== count($expected) || $result['matched_names'] !== count($expected)
        || $result['addresses'] !== count($expected) || $result['resources'] !== $result['gold_resources']
        || $result['matched_resources'] !== $result['gold_resources'] || $result['units'] !== $result['gold_units']
        || $result['numbers'] !== $result['gold_numbers']) {
        $result['gaps'][] = 'gold_mismatch';
    }
}

function corpusSummary(array $cases): array
{
    $summary = ['files' => count($cases), 'tp' => 0, 'fp' => 0, 'tn' => 0, 'fn' => 0, 'unknown' => 0];
    foreach ($cases as $case) {
        $positive = $case['expected_estimates'] > 0;
        $key = ! isset($case['signal']) ? 'unknown' : ($case['signal'] ? ($positive ? 'tp' : 'fp') : ($positive ? 'fn' : 'tn'));
        $summary[$key]++;
    }
    foreach (['verified', 'db_read', 'source_bytes', 'prepared_bytes', 'json_bytes', 'zstd_bytes', 'inline_bytes', 'individual_parts', 'mapped', 'unmapped', 'restored', 'analysis_same', 'pages_expected', 'pages', 'geometry_pages', 'sheets_expected', 'inventory', 'ir_sheets', 'sheets', 'extra', 'formulas', 'cells', 'tables', 'elapsed_ms'] as $field) {
        $summary[$field] = array_sum(array_column($cases, $field));
    }
    $summary['php_peak'] = max(array_column($cases, 'php_peak') ?: [0]);
    $summary['gaps'] = array_count_values(array_merge(...array_column($cases, 'gaps')));
    $summary['page_status'] = [];
    foreach (array_column($cases, 'page_status') as $pages) {
        foreach ($pages as $method => $count) {
            $summary['page_status'][$method] = ($summary['page_status'][$method] ?? 0) + $count;
        }
    }
    $gold = array_filter($cases, static fn ($case) => isset($case['gold_rows']));
    $summary['gold_files'] = count($gold);
    foreach (['positions', 'gold_positions', 'matched_names', 'addresses', 'resources', 'gold_resources', 'matched_resources', 'gold_units', 'units', 'gold_numbers', 'numbers'] as $field) {
        $summary[$field] = array_sum(array_column($gold, $field));
    }

    return $summary;
}

function replayCorpusSnapshot(array $fixture, array &$result, DocumentIrStore $store): array
{
    $ir = $store->get($fixture['sha256']);
    if ($ir === null) {
        throw new UnexpectedValueException('db_missing');
    }
    $result['db_read'] = true;
    $result['pii'] = $ir->piiState->value;
    $result['parts'] = count($ir->parts);
    $result['structure_gaps'] = count($ir->meta['gaps']);
    $text = PreparedIrBytes::restore($ir, $ir->meta['prepared_sha256']);
    $result['restored'] = $text !== null;
    if ($text === null) {
        $result['gaps'][] = $result['pii'] === 'redacted' ? 'redacted' : 'restore';

        return [];
    }
    $kind = RepresentationKind::from($ir->meta['representation']);
    $after = analyseCorpusInput($kind, $text, $ir->meta['grid_merges'] ?? [], $ir);
    $result['analysis_digest'] = $after['digest'] ?? null;
    $result['flow_issues'] = $after['flow_issues'] ?? null;
    $result['signal'] = $kind === RepresentationKind::StructuredXml
        ? $after['rows'] !== [] : (new EstimateCandidateScanner)->summary($text)['regions'] > 0;
    if (! $result['signal'] && $result['structure_gaps'] > 0) {
        $result['signal'] = null;
    }

    return $after['rows'];
}

$store = null;
$replay = in_array('--read-only-intel', $argv, true);
if ($replay || in_array('--isolated-intel', $argv, true)) {
    $db = DB::connection('intel');
    $database = $db->scalar('SELECT current_database()', [], false);
    if (! is_string($database) || ! preg_match('/^intel_synthesis_[a-z0-9_]+$/D', $database)
        || (! $replay && $db->table('intel_document_ir')->useWritePdo()->exists())) {
        throw new RuntimeException('Expected an isolated intel_synthesis_* database, empty before writes.');
    }
    $store = app()->makeWith(DocumentIrStore::class, ['storageMode' => DocumentIrStore::MODE_INLINE_ZSTD]);
}

$fixtures = readCorpusJson(resource_path('corpus/estimates/manifest.json'))['fixtures'];
$splits = readCorpusJson(resource_path('corpus/estimates/eval-splits.json'));
$cases = [];
foreach ($fixtures as $fixture) {
    $code = $fixture['code'];
    $start = hrtime(true);
    $cpu = static function (): int {
        $total = 0;
        foreach ([getrusage(), getrusage(1)] as $usage) {
            foreach (['ru_utime', 'ru_stime'] as $key) {
                $total += $usage[$key.'.tv_sec'] * 1000000 + $usage[$key.'.tv_usec'];
            }
        }

        return $total;
    };
    $cpuStart = $cpu();
    memory_reset_peak_usage();
    $result = ['code' => $code, 'expected_estimates' => $fixture['expected_estimates'], 'source_bytes' => $fixture['size_bytes'], 'gaps' => []];
    $items = [];
    try {
        $items = $replay
            ? replayCorpusSnapshot($fixture, $result, $store)
            : verifyCorpusSource($fixture, $result, $store);
    } catch (Throwable $failure) {
        $result['gaps'][] = $failure::class;
        if ($failure instanceof ToolFailed) {
            $result['exit'] = $failure->exitCode;
            $result['reason'] = $failure->reason;
        }
        $result['failure_at'] = basename($failure->getFile()).'#'.$failure->getLine();
    }
    compareCorpusGold($fixture, $items, $result);
    unset($items);
    $result['elapsed_ms'] = (int) round((hrtime(true) - $start) / 1e6);
    $result['php_peak'] = memory_get_peak_usage();
    $result['cpu_ms'] = (int) round(($cpu() - $cpuStart) / 1000);
    $cases[$code] = $result;
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
}
$totals = ['all' => corpusSummary($cases)];
foreach (['tune', 'holdout', 'hard'] as $split) {
    $totals[$split] = corpusSummary(array_intersect_key($cases, array_flip($splits[$split])));
}
echo json_encode(['replay' => $replay, 'builder' => DocumentIrEnvelope::BUILDER_VERSION, 'scanner' => EstimateCandidateScanner::VERSION, 'summary' => $totals], JSON_THROW_ON_ERROR).PHP_EOL;
exit($cases === [] || $totals['all']['gaps'] !== [] || $totals['all']['fp'] || $totals['all']['fn'] || $totals['all']['unknown'] ? 1 : 0);
