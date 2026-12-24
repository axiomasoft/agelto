<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Fixture\CorpusSource;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

// Offline comparison only, with the parser's built-in dictionaries. Run in an isolated container.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
(new LoadConfiguration)->bootstrap($app);
$root = resource_path('corpus/estimates');
$fixtures = json_decode(file_get_contents($root.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$parser = new DeterministicSpreadsheetEstimateParser;
$builder = new DocumentIrBuilder;
$checked = $incomplete = 0;

foreach ($fixtures['fixtures'] as $fixture) {
    if ($fixture['source_format'] !== 'xlsx' || empty($fixture['gold_path'])) {
        continue;
    }
    $checked++;
    $code = $fixture['code'];
    $output = PipelineTemporaryFile::create('ir_grid_', 'json');
    try {
        $gold = json_decode(file_get_contents($root.'/gold/'.$code.'.gold.json'), true, flags: JSON_THROW_ON_ERROR);
        $expected = array_sum(array_column($gold['estimates'], 'rows_expected'));
        $source = CorpusSource::open($root.'/sources', $fixture['source_path'], $fixture['size_bytes'], $fixture['sha256']);
        if (! $source || hash_file('sha256', $source->path) !== $fixture['sha256']
            || ! (new XlsxResourceGuard)->accepts($source->path, 'xlsx')) {
            throw new RuntimeException('Invalid corpus input.');
        }
        $direct = $parser->parse($source->path, 'xlsx');
        if (TextGridRenderer::runSubprocess($source->path, 'xlsx', 20000, 2000000, $output, null, 12582912, 134217728, 8388608) !== 0) {
            throw new RuntimeException('Rendering failed.');
        }
        unset($source);
        $rendered = json_decode(file_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
        $grid = $rendered['text'];
        $merges = $rendered['workbook_manifest']['grid_merges'];
        unset($rendered);
        unlink($output);
        $before = $parser->parseTextGrid($grid, gridMerges: $merges);
        $hash = hash('sha256', $grid);
        $ir = $builder->build(RepresentationKind::TextGrid, $grid, 'xlsx', meta: ['workbook_manifest' => ['grid_merges' => $merges]]);
        unset($grid, $merges);
        $compressed = zstd_compress($ir->toCanonicalJson(), 9);
        $decoded = DocumentIrEnvelope::fromDecoded(
            json_decode(zstd_uncompress($compressed), true, flags: JSON_THROW_ON_ERROR),
            $ir->structuralFingerprint, $ir->piiState, $ir->redactorVersion, $ir->kindFlags, $ir->ocrQuality, $ir->builderVersion, $ir->sourceExt,
        );
        $bytes = PreparedIrBytes::restore($decoded, $hash);
        $after = $bytes === null ? null : $parser->parseTextGrid($bytes, gridMerges: $decoded->meta['grid_merges']);
        $matched = $before === $after;
        $equalItems = $direct['items'] === ($after['items'] ?? null);
        $items = $after['items'] ?? [];
        $topLevel = count($items);
        $resources = array_sum(array_map(static fn (array $item): int => count($item['resources'] ?? []), $items));
        $goldRows = array_merge(...array_column($gold['estimates'], 'rows'));
        $sameFlatNames = array_column($goldRows, 'name') === array_column($items, 'name') && count($goldRows) === $expected;
        $differentFields = [];
        foreach ($direct['items'] as $index => $item) {
            foreach ($item as $field => $value) {
                if ($value !== ($items[$index][$field] ?? null)) {
                    $differentFields[$field] = ($differentFields[$field] ?? 0) + 1;
                }
            }
        }
        $fallback = $before['requires_header_fallback'];
        if (! $matched || ! $equalItems || ! $sameFlatNames || $topLevel !== $expected || $expected <= 0 || $fallback) {
            $incomplete++;
        }
        echo json_encode(compact('code', 'expected', 'topLevel', 'resources', 'fallback', 'matched', 'equalItems', 'sameFlatNames', 'differentFields'), JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $failure) {
        $incomplete++;
        echo "failed {$code} ".$failure::class.' '.$failure->getLine().PHP_EOL;
    } finally {
        unset($source);
        if (is_file($output)) {
            unlink($output);
        }
    }
}
exit($checked > 0 && $incomplete === 0 ? 0 : 1);
