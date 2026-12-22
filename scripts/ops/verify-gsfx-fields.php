<?php

declare(strict_types=1);

use App\Services\Procurement\Extraction\Tracks\Native\GsfxEstimateMapper;
use App\Services\Procurement\Fixture\CorpusSource;
use App\Services\Procurement\Prepare\NativeEstimateParser;
use App\Support\Numbers\DecimalNormalizer;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\ProcessCore\ToolContext;

// Isolated corpus only. No report text, captions, original filenames or personal data.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function corpusFile(string $file): array
{
    return json_decode(file_get_contents(resource_path('corpus/estimates/'.$file)), true, flags: JSON_THROW_ON_ERROR);
}

function emitGsfx(array $event): void
{
    echo json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
}

function decimal(?string $value): ?string
{
    return DecimalNormalizer::normalize($value, allowLeadingDot: true);
}

function equalNumber(?string $left, ?string $right): bool
{
    $a = decimal($left);
    $b = decimal($right);

    return $a !== null && $b !== null && bccomp($a, $b, max(strlen($a), strlen($b))) === 0;
}

// Read independently after the archive and XML have passed the native reader's guards.
function corpusXml(string $path): SimpleXMLElement
{
    $zip = new ZipArchive;
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Expected GSFX zip');
    }
    $bytes = $zip->getFromName('Data.xml', 16 * 1024 * 1024 + 1);
    $zip->close();
    if ($bytes === false || strlen($bytes) > 16 * 1024 * 1024 || preg_match('/<!DOCTYPE|<!ENTITY|\x00/i', $bytes)) {
        throw new RuntimeException('Unexpected Data.xml');
    }
    $xml = simplexml_load_string($bytes, options: LIBXML_NONET);
    if ($xml === false) {
        throw new RuntimeException('Invalid Data.xml');
    }

    return $xml;
}

function xmlPrice(?SimpleXMLElement $node): ?string
{
    foreach (['Value', 'PZ'] as $key) {
        if (isset($node[$key])) {
            return (string) $node[$key];
        }
    }

    $components = [];
    foreach (['OZ', 'EM', 'MT'] as $key) {
        if (isset($node[$key])) {
            $components[] = (string) $node[$key];
        }
    }
    if (count($components) > 1) {
        throw new RuntimeException('Review composite price separately');
    }

    return $components[0] ?? null;
}

function indexPrices(SimpleXMLElement $xml, string $catalog): array
{
    $entries = [];
    foreach ($xml->Indexes->{$catalog}->Index ?? [] as $entry) {
        $entries[(string) $entry['Code']] ??= $entry;
    }

    return $entries;
}

function resourceFields(SimpleXMLElement $position, array $indexes): Generator
{
    foreach ($position->xpath('./Resources/*') as $resource) {
        $index = $indexes[(string) $resource['IndexCode']] ?? null;
        $component = $resource->getName() === 'Mat' ? 'MT' : 'EM';
        yield [$resource, false, [
            'quantity' => (string) $resource['Quantity'],
            'price_base' => xmlPrice($resource->PriceBase),
            'price_curr' => xmlPrice($resource->PriceCurr),
            'index_value' => isset($index[$component]) ? (string) $index[$component] : null,
        ]];
        foreach ($resource->Tzm2022 as $labor) {
            yield [$resource, true, [
                'quantity' => (string) $labor['Quantity'],
                'price_base' => null,
                'price_curr' => (string) $labor['Price'],
                'index_value' => null,
            ]];
        }
    }
}

// Compare exact arithmetic with the legacy ten-place intermediate and two-place truncation.
function resourceSums(SimpleXMLElement $position): array
{
    $sum = $legacy = null;
    $terms = [];
    $scale = 0;
    foreach ($position->xpath('./Resources/*') as $resource) {
        $qty = decimal((string) $resource['Quantity']);
        $rate = decimal(xmlPrice($resource->PriceCurr));
        if ($resource->getName() === 'Work' || $qty === null || $rate === null) {
            continue;
        }
        $terms[] = [dom_import_simplexml($resource)->getNodePath(), $qty, $rate];
        $scale = max($scale, strlen($qty) + strlen($rate));
        $sum = bcadd($sum ?? '0', bcmul($qty, $rate, $scale), $scale);
        $legacy = bcadd($legacy ?? '0', bcmul($qty, $rate, 10), 10);
    }

    return [$terms, $sum, $legacy === null ? null : bcadd($legacy, '0', 2)];
}

function compareFields(array $source, array $actual, array $gold, ?string $legacy = null): array
{
    $fields = [];
    foreach ($source as $key => $raw) {
        $value = $actual[$key] ?? null;
        $expected = $gold[$key] ?? null;
        $number = decimal($raw);
        if ($value === null && $expected === null && $number === null) {
            continue;
        }
        $reason = match (true) {
            $number === null => 'no_xml_value',
            equalNumber($number, $value) && equalNumber($value, $expected) => 'exact',
            $key === 'total_price_curr' && $legacy !== null && equalNumber(bcround($number, 2), $value) && equalNumber($legacy, $expected) => equalNumber($expected, $value) ? 'same_cents' : 'round_vs_truncate',
            equalNumber($number, $expected) && equalNumber($value, bcround($number, 6)) => 'rounded_6',
            equalNumber($number, $expected) && equalNumber($value, bcround($number, 2)) => 'rounded_2',
            default => 'unexplained',
        };
        $fields[$key] = compact('raw', 'value', 'expected', 'reason');
        if ($key === 'quantity' && $number !== null && ! equalNumber($number, bcround($number, 6))) {
            $fields[$key]['rounded_6'] = bcround($number, 6);
        }
    }

    return $fields;
}

function locationMatches(SimpleXMLElement $xml, string $location, string $path): bool
{
    if (! preg_match('/^gsfx:chapter:(\d+(?:\.\d+)*):pos:(\d+)$/D', $location, $match)) {
        return false;
    }
    $query = '.';
    foreach (explode('.', $match[1]) as $chapter) {
        $query .= '/Chapters/Chapter['.((int) $chapter + 1).']';
    }
    $nodes = $xml->xpath($query.'/Position['.((int) $match[2] + 1).']');

    return count($nodes) === 1 && dom_import_simplexml($nodes[0])->getNodePath() === $path;
}

function auditGsfx(array $fixture): array
{
    $code = $fixture['code'];
    $source = CorpusSource::open(resource_path('corpus/estimates/sources'), $fixture['source_path'], $fixture['size_bytes'], $fixture['sha256']);
    if (! $source || filesize($source->path) !== $fixture['size_bytes'] || hash_file('sha256', $source->path) !== $fixture['sha256']) {
        throw new RuntimeException('Invalid corpus input');
    }
    $result = app(NativeEstimateParser::class)->parseLocal($source->path, 'gsfx', execution: ToolContext::make());
    $estimate = (new GsfxEstimateMapper)->map(json_decode($result['json'], true, flags: JSON_THROW_ON_ERROR), null);
    $xml = corpusXml($source->path);
    $gold = corpusFile('gold/'.$code.'.gold.json');
    $items = static fn (array $rows) => array_values(array_filter($rows, static fn ($r) => $r['row_type'] === 'item'));
    $predicted = $items($estimate['rows']);
    $expected = $items(array_merge(...array_column($gold['estimates'], 'rows')));
    $positions = $xml->xpath('//Position');
    if (count($positions) !== count($expected) || count($positions) !== count($predicted) || ! $positions) {
        throw new RuntimeException("{$code} position count mismatch");
    }
    $indexes = indexPrices($xml, 'IndexesRes');
    $stats = ['positions' => count($positions), 'owners' => 0, 'resources' => 0, 'linked' => 0, 'names' => 0, 'tzm' => 0, 'quantities_over_6' => 0];
    foreach ($positions as $i => $position) {
        $row = $predicted[$i];
        $ref = $expected[$i];
        $path = dom_import_simplexml($position)->getNodePath();
        $location = $row['source_location'];
        $owner = locationMatches($xml, $location, $path)
            && $row['name'] === $ref['name'] && $row['name'] === (string) $position['Caption']
            && $row['source_position_number'] === $ref['source_position_number']
            && (string) $row['source_position_number'] === (string) $position['Number']
            && $row['unit'] === $ref['unit'] && $row['code'] === $ref['code'];
        $stats['owners'] += (int) $owner;
        $price = xmlPrice($position->PriceCurr);
        $base = xmlPrice($position->PriceBase);
        [$terms, $sum, $legacy] = $price === null && $base === null ? resourceSums($position) : [[], null, null];
        $fields = compareFields([
            'quantity' => (string) ($position->Quantity['Result'] ?? $position['Quantity']),
            'unit_price_base' => null,
            'unit_price_curr' => null,
            'total_price_base' => $base,
            'total_price_curr' => $price ?? $sum,
        ], $row, $ref, $legacy);
        emitGsfx(compact('code', 'location', 'path', 'owner', 'fields', 'terms', 'legacy'));
        $stats['quantities_over_6'] += (int) isset($fields['quantity']['rounded_6']);
        foreach ($fields as $field) {
            $stats['position_fields'][] = $field['reason'];
        }
        $offset = 0;
        foreach (resourceFields($position, $indexes) as [$parent, $tzm, $raw]) {
            $found = $row['resources'][$offset] ?? [];
            $goldResource = $ref['resources'][$offset] ?? [];
            $name = (string) $parent['Caption'];
            $nameMatch = ($found['name'] ?? null) === ($goldResource['name'] ?? null);
            $linked = $owner && $name === ($goldResource['name'] ?? null)
                && ($tzm || ((string) $parent['Code'] === (string) $goldResource['code']
                    && (string) $parent['Units'] === (string) $goldResource['unit']
                    && (string) $parent['IndexCode'] === (string) $goldResource['index_code']))
                && ($found['name'] ?? null) === ($tzm ? $name.' (ТЗМ-2022)' : $name)
                && $found['code'] === $goldResource['code'] && $found['resource_type'] === $goldResource['resource_type']
                && $found['index_code'] === $goldResource['index_code']
                && ($tzm ? $found['unit'] === 'чел.-ч' && $goldResource['unit'] === null : $found['unit'] === $goldResource['unit']);
            $path = dom_import_simplexml($tzm ? $parent->Tzm2022 : $parent)->getNodePath();
            $fields = compareFields($raw, $found, $goldResource);
            emitGsfx(compact('code', 'location', 'offset', 'path', 'linked', 'nameMatch', 'tzm', 'fields'));
            $stats['resources']++;
            $stats['linked'] += (int) $linked;
            $stats['names'] += (int) ($owner && $nameMatch);
            $stats['tzm'] += (int) $tzm;
            foreach ($fields as $field) {
                $stats['resource_fields'][] = $field['reason'];
            }
            $offset++;
        }
        if ($offset !== count($row['resources']) || $offset !== count($ref['resources'])) {
            throw new RuntimeException("{$code} {$location} resource count mismatch");
        }
    }
    $stats['position_fields'] = array_count_values($stats['position_fields'] ?? []);
    $stats['resource_fields'] = array_count_values($stats['resource_fields'] ?? []);

    return $stats;
}

$summary = [];
$tune = corpusFile('eval-splits.json')['tune'];
foreach (corpusFile('manifest.json')['fixtures'] as $fixture) {
    if ($fixture['source_format'] !== 'gsfx' || $fixture['gold_path'] === null
        || (in_array('--tune', $argv, true) && ! in_array($fixture['code'], $tune, true))) {
        continue;
    }
    $summary[$fixture['code']] = auditGsfx($fixture);
}
emitGsfx(compact('summary'));
exit(! $summary || array_any($summary, static fn ($s) => $s['owners'] !== $s['positions'] || $s['linked'] !== $s['resources']
    || $s['names'] !== $s['resources'] || array_diff_key($s['position_fields'], array_flip(['exact', 'same_cents']))
    || array_diff_key($s['resource_fields'], ['exact' => true])) ? 1 : 0);
