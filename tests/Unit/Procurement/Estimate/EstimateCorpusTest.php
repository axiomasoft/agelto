<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Analyzers\Estimate\PassportResponse;
use App\Dto\Procurement\Fixture\FixtureManifestEntry;
use App\Services\Procurement\Fixture\CorpusSource;
use App\Services\Procurement\Fixture\FixtureManifestReader;
use App\Services\Procurement\Gold\FormProfileReader;
use App\Services\Procurement\Gold\GoldBuilder;
use Illuminate\Support\Arr;
use Tests\Support\EstimateSamples;

test('корпус содержит только уникальные исходники манифеста и разметку их кодов', function (): void {
    $entries = (new FixtureManifestReader)->read(config('ai.fixtures.manifest_path'))['fixtures'];
    $directory = config('ai.fixtures.source_dir');
    $gold = config('ai.fixtures.gold_dir');
    $codes = array_column($entries, 'code');
    expect($codes)->not->toBeEmpty()->toHaveCount(count(array_unique($codes)))
        ->and(array_unique(array_column($entries, 'sha256')))->toHaveCount(count($entries));

    $archives = [];
    foreach ($entries as $entry) {
        $fixture = FixtureManifestEntry::validateAndCreate($entry);
        $name = $fixture->code.'.'.$fixture->source_format;
        expect($fixture->source_path)->toBe($name);
        $source = CorpusSource::open($directory, $name, $fixture->size_bytes, $fixture->sha256);
        expect($source)->not->toBeNull();
        $path = $source->path;
        expect(filesize($path))->toBe($fixture->size_bytes)
            ->and(hash_file('sha256', $path))->toBe($fixture->sha256);
        unset($source);
        expect(is_file($path))->toBeFalse();
        $parts = glob("{$directory}/{$name}.*.gz");
        if ($parts === []) {
            $archives[] = "{$directory}/{$name}.gz";
        } else {
            foreach (array_keys($parts) as $index) {
                $archives[] = sprintf('%s/%s.%03d.gz', $directory, $name, $index + 1);
            }
        }
        if ($fixture->gold_path !== null) {
            expect(base_path($fixture->gold_path))->toBe("{$gold}/{$fixture->code}.gold.json")->toBeFile();
        }
    }

    sort($archives);
    expect(glob("{$directory}/*"))->toBe($archives);
    foreach (glob("{$gold}/*.json") as $path) {
        [$code, $kind] = explode('.', basename($path));
        expect($codes)->toContain($code);
        if ($kind === 'profile') {
            expect((new FormProfileReader)->read($path)->code)->toBe($code);
        }
    }
});

test('детерминированные сметы из архива воспроизводят паспорта и строки gold', function (): void {
    $entries = (new FixtureManifestReader)->read(config('ai.fixtures.manifest_path'))['fixtures'];
    $builder = app(GoldBuilder::class);
    $built = [];
    foreach ($entries as $entry) {
        if ($entry['gold_source'] !== 'deterministic') {
            continue;
        }
        $code = $entry['code'];
        $source = CorpusSource::open(config('ai.fixtures.source_dir'), $entry['source_path'], $entry['size_bytes'], $entry['sha256']);
        $result = $builder->build($entry['source_format'], $source->path, config('ai.fixtures.gold_dir')."/{$code}.profile.json");
        expect($result['action'])->toBe('built', $code.' '.$result['reason']);
        $expected = json_decode(file_get_contents(base_path($entry['gold_path'])), true, flags: JSON_THROW_ON_ERROR);
        // Старые эталоны не содержат полей, добавленных в DTO позднее.
        foreach ($expected['estimates'] as $index => $estimate) {
            $passport = PassportResponse::from(Arr::except($estimate, ['rows']))->toArray();
            $rows = [];
            foreach ($estimate['rows'] as $row) {
                // Старый Excel-ридер сохранял погрешность float после шестого знака.
                if (isset($row['total_price_curr']) && preg_match('/\.\d{7,}$/', $row['total_price_curr'])) {
                    $row['total_price_curr'] = rtrim(rtrim(bcround($row['total_price_curr'], 6), '0'), '.');
                }
                $rows[] = EstimateRow::from($row)->toArray();
            }
            $expected['estimates'][$index] = [...$passport, 'rows' => $rows];
        }
        expect($result['gold'])->toBe($expected, $code);
        $built[] = $code;
    }
    expect($built)->toContain('EST-GSFX-LSR-001', 'EST-XLS-KS2-001', 'EST-XLSX-LSR-001');
});

test('повреждённые или неполные части не возвращают исходник', function (): void {
    $dir = sys_get_temp_dir().'/corpus-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $part = $dir.'/test.pdf.001.gz';
    try {
        file_put_contents($part, gzencode('abc'));
        expect(fn () => CorpusSource::open($dir, 'test.pdf', 3, hash('sha256', 'xyz')))->toThrow(RuntimeException::class, 'SHA-256')
            ->and(fn () => CorpusSource::open($dir, 'test.pdf', 4, hash('sha256', 'abcd')))->toThrow(RuntimeException::class)
            ->and(fn () => CorpusSource::open($dir, 'test.pdf', 2, hash('sha256', 'ab')))->toThrow(RuntimeException::class);
    } finally {
        unlink($part);
        rmdir($dir);
    }
});

test('архив для тестов подготовки содержит исходную книгу без изменений', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'archive_');
    try {
        file_put_contents($path, EstimateSamples::workbookArchive());
        $book = resource_path('corpus/estimates/samples/EST-XLSX-GRID-001.xlsx');
        expect(file_get_contents('zip://'.$path.'#estimates/sample.xlsx'))->toBe(file_get_contents($book));
    } finally {
        unlink($path);
    }
});

// Отдельная сверка синтетики по XML. Адреса строк, владельцев и итогов заданы
// в тесте независимо от генератора документов, TextGrid и парсера смет.
function syntheticCorpusXml(CorpusSource $source, string $part): DOMXPath
{
    $xml = new DOMDocument;
    $xml->loadXML(file_get_contents("zip://{$source->path}#{$part}"), LIBXML_NONET);
    $xpath = new DOMXPath($xml);
    $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

    return $xpath;
}

test('адреса, числа, владельцы и итоги синтетических книг подтверждаются XML', function (string $code, int $sheet, array $addresses, ?string $total): void {
    $entries = (new FixtureManifestReader)->read(config('ai.fixtures.manifest_path'))['fixtures'];
    $entry = array_column($entries, null, 'code')[$code];
    $source = CorpusSource::open(config('ai.fixtures.source_dir'), $entry['source_path'], $entry['size_bytes'], $entry['sha256']);
    $dir = config('ai.fixtures.gold_dir');
    $estimate = json_decode(file_get_contents("{$dir}/{$code}.gold.json"), true, flags: JSON_THROW_ON_ERROR)['estimates'][$sheet - 1];
    $profile = json_decode(file_get_contents("{$dir}/{$code}.profile.json"), true, flags: JSON_THROW_ON_ERROR)['estimates'][$sheet - 1];
    $book = syntheticCorpusXml($source, 'xl/workbook.xml');
    $xml = syntheticCorpusXml($source, "xl/worksheets/sheet{$sheet}.xml");
    $value = static fn (string $at) => $xml->evaluate("string(//s:c[@r='{$at}']/s:v | //s:c[@r='{$at}']/s:is/s:t)");
    expect($entry['gold_source'])->toBe('synthetic')
        ->and($entry['is_verified'])->toBeFalse()
        ->and($book->evaluate("string(//s:sheet[{$sheet}]/@name)"))->toBe($profile['sheet'])
        ->and($estimate['rows'])->toHaveCount(count($addresses));
    foreach ($profile['header_cells'] as $quotes) {
        foreach ($quotes as $quote) {
            expect($value($quote['cell']))->toBe($quote['text']);
        }
    }
    if ($total !== null) {
        expect($value($total))->toBe($estimate['totals']['footer'][0]['value']);
    }

    foreach ($addresses as $index => [$line, $children]) {
        $row = $estimate['rows'][$index];
        foreach ($profile['columns'] as $field => $column) {
            $expected = $row[$field] ?? $row['attributes'][$field] ?? '';
            expect($value($column.$line))->toBe($expected, $field.' '.$column.$line);
        }
        expect($row['resources'] ?? [])->toHaveCount(count($children));
        foreach ($children as $child => $number) {
            $resource = $row['resources'][$child];
            foreach ($profile['columns'] as $field => $column) {
                $key = match ($field) {
                    'unit_price_base' => 'price_base',
                    'unit_price_curr' => 'price_curr',
                    default => $field,
                };
                if (isset($resource[$key])) {
                    expect($value($column.$number))->toBe($resource[$key], $key.' '.$column.$number);
                }
            }
            expect($resource['is_deductible'] ?? false)->toBe(str_starts_with($resource['quantity'], '-'));
        }
        if ($code === 'EST-XLSX-KS2-004' && $sheet === 1) {
            expect($value('E'.$line))->toBe($row['attributes']['modifiers'][0]['value']);
        }
    }
    if ($code === 'EST-XLSX-VOR-004') {
        expect($book->evaluate('string(//s:sheet[2]/@state)'))->toBe('veryHidden');
        $dimensions = syntheticCorpusXml($source, 'xl/worksheets/sheet2.xml');
        foreach ($estimate['rows'] as $i => $row) {
            $r = $i + 2;
            $width = $dimensions->evaluate("string(//s:c[@r='C{$r}']/s:v)");
            $length = $dimensions->evaluate("string(//s:c[@r='B{$r}']/s:v)");
            $cell = 'D'.($r + 1);
            expect($xml->evaluate("string(//s:c[@r='{$cell}']/s:f)"))->toBe("'Размеры'!B{$r}*'Размеры'!C{$r}")
                ->and($row['quantity'])->toBe(bcmul($width, $length, 0))
                ->and($value('E'.($r + 1)))->toBe($row['attributes']['vor_formula']);
        }
    }
})->with([
    ['EST-XLSX-LSR-005', 1, [[4, [5, 6]], [7, [8]]], 'L9'],
    ['EST-XLSX-VOR-004', 1, array_map(static fn (int $row) => [$row, []], range(3, 43)), null],
    ['EST-XLSX-LSR-006', 1, [[3, [5, 6]], [7, [9]]], 'F10'],
    ['EST-XLSX-KS2-004', 1, [[4, []], [5, []]], 'H6'],
    ['EST-XLSX-KS2-004', 2, [[3, []]], 'G4'],
    ['EST-XLSX-KS3-001', 1, [[4, []], [5, []], [6, []]], null],
]);

test('перенос между таблицами DOCX отделён от суммы двух работ', function (): void {
    $entries = (new FixtureManifestReader)->read(config('ai.fixtures.manifest_path'))['fixtures'];
    $entry = array_column($entries, null, 'code')['EST-DOCX-COM-001'];
    $source = CorpusSource::open(config('ai.fixtures.source_dir'), $entry['source_path'], $entry['size_bytes'], $entry['sha256']);
    $estimate = json_decode(file_get_contents(base_path($entry['gold_path'])), true, flags: JSON_THROW_ON_ERROR)['estimates'][0];
    $xml = syntheticCorpusXml($source, 'word/document.xml');
    expect($xml->evaluate('count(//w:tbl)'))->toBe(2.0)
        ->and($xml->evaluate('count(//w:br[@w:type="page"])'))->toBe(1.0)
        ->and($estimate['rows'])->toHaveCount(2);
    $sum = '0';
    foreach ($estimate['rows'] as $index => $row) {
        $table = $index + 1;
        $columns = ['source_position_number', 'name', 'unit', 'quantity', 'unit_price_curr', 'total_price_curr'];
        foreach ($columns as $i => $field) {
            $column = $i + 1;
            $printed = $xml->evaluate("string(//w:tbl[{$table}]/w:tr[2]/w:tc[{$column}]//w:t)");
            expect($i >= 3 ? str_replace([' ', ','], ['', '.'], $printed) : $printed)->toBe($row[$field]);
        }
        $sum = bcadd($sum, $row['total_price_curr'], 2);
    }
    expect($sum)->toBe($estimate['totals']['footer'][0]['value'])
        ->and($xml->evaluate('string(//w:body/w:p[last()]//w:t)'))->toBe('Итого по смете 3 001,00 руб.');
});

test('разметка скрининга синтетики различает несколько актов, штрафы и словарь полей ТЗ', function (): void {
    $entries = (new FixtureManifestReader)->read(config('ai.fixtures.manifest_path'))['fixtures'];
    $dir = config('ai.fixtures.gold_dir');
    $negative = [];
    foreach ($entries as $entry) {
        if (! in_array('SYNTHETIC', $entry['quirks'], true)) {
            continue;
        }
        $code = $entry['code'];
        $screening = ScreeningResult::validateAndCreate(json_decode(file_get_contents("{$dir}/{$code}.screening.json"), true, flags: JSON_THROW_ON_ERROR));
        expect($screening->structuralError())->toBeNull()
            ->and($screening->document_type->value)->toBe($entry['document_type'])
            ->and($screening->estimate_cardinality->value)->toBe(['none', 'single', 'multiple'][min(2, $entry['expected_estimates'])]);
        if ($screening->estimate_cardinality->value === 'none') {
            expect($entry['gold_path'])->toBeNull();
            $negative[$code] = $screening->document_type->value;
        }
    }
    expect($negative)->toMatchArray(['NEG-DOCX-CONTRACT-002' => 'contract_draft', 'NEG-XLSX-SPEC-001' => 'tech_spec']);
});

test('фрагмент РИМ сохраняет геометрию пилота и не умножает итог на число повторений', function (): void {
    $entries = (new FixtureManifestReader)->read(config('ai.fixtures.manifest_path'))['fixtures'];
    $entry = array_column($entries, null, 'code')['EST-XLSX-LSR-007'];
    $source = CorpusSource::open(config('ai.fixtures.source_dir'), $entry['source_path'], $entry['size_bytes'], $entry['sha256']);
    $xml = syntheticCorpusXml($source, 'xl/worksheets/sheet1.xml');
    $estimate = json_decode(file_get_contents(base_path($entry['gold_path'])), true, flags: JSON_THROW_ON_ERROR)['estimates'][0];
    expect($entry['quirks'])->toContain('SYNTHETIC', 'PILOT_DERIVED')
        ->and($entry['is_verified'])->toBeFalse();

    // Независимый отпечаток A30:V32 и A1621:V1662 пилота 29410.
    // В него входят только видимость, адреса, типы значений и объединения.
    $shape = [];
    foreach ($xml->query('//s:col[@hidden="1"]') as $column) {
        foreach (range((int) $column->getAttribute('min'), (int) $column->getAttribute('max')) as $index) {
            $shape[] = 'col'.$index;
        }
    }
    foreach ($xml->query('//s:row') as $row) {
        $shape[] = $row->getAttribute('r').($row->getAttribute('hidden') === '1' ? 'H' : 'V');
    }
    $values = [];
    foreach ($xml->query('//s:c') as $cell) {
        $address = $cell->getAttribute('r');
        $shape[] = $address.($cell->getAttribute('t') === 'inlineStr' ? 'T' : 'N');
        $values[$address] = $cell->textContent;
    }
    foreach ($xml->query('//s:mergeCell') as $merge) {
        $shape[] = $merge->getAttribute('ref');
    }
    sort($shape, SORT_STRING);
    expect(hash('sha256', implode('|', $shape)))->toBe('bbfddef4257fb0ee3e1197510af820f473b36364c38552c06471f84036b598f4');

    expect($estimate['rows'][0]['name'])->toBe($values['A1621'])
        ->and($estimate['rows_expected'])->toBe(5)
        ->and($estimate['rows'])->toHaveCount(11);
    $sum = '0';
    foreach ([1622, 1626, 1630, 1634, 1638] as $i => $line) {
        $item = $estimate['rows'][2 * $i + 1];
        $subtotal = $estimate['rows'][2 * $i + 2];
        $fields = ['A' => 'source_position_number', 'B' => 'code', 'C' => 'name', 'D' => 'unit', 'G' => 'quantity', 'J' => 'unit_price_curr', 'L' => 'total_price_curr'];
        foreach ($fields as $column => $field) {
            expect($item[$field])->toBe($values[$column.$line]);
        }
        expect($item['row_type'])->toBe('item')
            ->and($subtotal['row_type'])->toBe('subtotal')
            ->and($subtotal['name'])->toBe($values['C'.($line + 2)])
            ->and($subtotal['unit_price_curr'])->toBe($values['J'.($line + 2)])
            ->and($subtotal['total_price_curr'])->toBe($values['L'.($line + 2)])
            ->and($item['total_price_curr'])->toBe(bcmul($item['unit_price_curr'], $item['quantity'], 0));
        $sum = bcadd($sum, $item['total_price_curr'], 0);
    }
    foreach ([1643, 1644, 1646, 1647, 1650, 1653, 1659] as $line) {
        expect($values['L'.$line])->toBe($sum)
            ->and($values['V'.$line])->toBe($values['C'.$line]);
    }
    expect($estimate['totals']['footer'])->toBe([['label' => $values['C1647'], 'value' => $sum]]);
});
