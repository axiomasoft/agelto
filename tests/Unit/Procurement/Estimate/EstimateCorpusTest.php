<?php

declare(strict_types=1);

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
