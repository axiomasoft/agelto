<?php

declare(strict_types=1);

use App\Services\Procurement\Analyzers\Estimate\Eval\LocalEstimateSourcePreparer;
use App\Services\Storage\FileLocationResolver;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

test('крупная смета XLSX разбивается на окна с сохранением последней исходной строки', function (): void {
    $path = sys_get_temp_dir().'/estimate-grid-'.bin2hex(random_bytes(6)).'.xlsx';
    $book = new Spreadsheet;
    try {
        $sheet = $book->getActiveSheet();
        for ($row = 1; $row <= 2100; $row++) {
            $sheet->setCellValue('A'.$row, 'Позиция '.$row);
        }
        (new Xlsx($book))->save($path);
        $source = app(LocalEstimateSourcePreparer::class)->prepareDocument($path, 'xlsx');
        expect($source['coverage']->sourceUnits)->toBe(2100)
            ->and($source['manifest']->pageCount)->toBeGreaterThan(1)
            ->and($source['anchored'])->toContain('Позиция 2100');
    } finally {
        $book->disconnectWorksheets();
        if (is_file($path)) {
            unlink($path);
        }
    }
});

test('источник эталона находится по коду в каталоге или в хранилище', function (): void {
    $dir = sys_get_temp_dir().'/estimate-source-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $manifestPath = $dir.'/manifest.json';
    $sourcePath = $dir.'/sample.PDF';
    file_put_contents($sourcePath, '%PDF fixture');
    $diskName = app(FileLocationResolver::class)->currentFixturesDisk();
    Storage::fake($diskName);
    Storage::disk($diskName)->put('fixture/source.pdf', '%PDF stored');
    file_put_contents($manifestPath, json_encode(['version' => 1, 'fixtures' => [
        ['code' => 'local', 'source_format' => 'PDF', 'source_path' => 'sample.PDF', 'gold_path' => 'resources/corpus/estimates/gold/EST-GSFX-LSR-001.gold.json'],
        ['code' => 'stored', 'source_format' => 'pdf', 'storage_path' => 'fixture/source.pdf'],
        ['code' => 'unsupported', 'source_format' => 'docx'],
        ['code' => 'missing', 'source_format' => 'pdf', 'storage_path' => 'absent.pdf'],
    ]], JSON_THROW_ON_ERROR));
    config(['ai.fixtures.manifest_path' => $manifestPath, 'ai.fixtures.source_dir' => $dir]);
    try {
        $preparer = app(LocalEstimateSourcePreparer::class);
        $local = $preparer->resolveSource('local');
        $stored = $preparer->resolveSource('stored');
        expect($local['path'])->toBe(realpath($sourcePath))
            ->and($local['format'])->toBe('pdf')
            ->and($local['gold_path'])->toBe(resource_path('corpus/estimates/gold/EST-GSFX-LSR-001.gold.json'))
            ->and($stored['path'])->toBe(realpath(Storage::disk($diskName)->path('fixture/source.pdf')))
            ->and($preparer->resolveSource('unsupported'))->toBeNull()
            ->and($preparer->resolveSource('missing'))->toBeNull()
            ->and($preparer->resolveSource('absent'))->toBeNull()
            ->and($preparer->resolveSource($manifestPath))->toBeNull();
    } finally {
        unlink($manifestPath);
        unlink($sourcePath);
        rmdir($dir);
    }
});

test('ошибочные документы отклоняются без обращения к модели', function (): void {
    $path = sys_get_temp_dir().'/estimate-corrupt-'.bin2hex(random_bytes(6)).'.gsfx';
    file_put_contents($path, 'not a zip');
    try {
        $preparer = app(LocalEstimateSourcePreparer::class);
        expect(fn () => $preparer->prepareDocument($path, 'gsfx'))->toThrow(RuntimeException::class, 'ZIP-контейнер')
            ->and(fn () => $preparer->prepareDocument($path, 'docx'))->toThrow(InvalidArgumentException::class, 'Unsupported format');
    } finally {
        unlink($path);
    }
});

test('код из корпуса даёт временный оригинал вместе с эталоном и освобождает его после оценки', function (): void {
    $result = app(LocalEstimateSourcePreparer::class)->resolveSource('EST-XLSX-LSR-001');
    $path = $result['path'];
    expect($result['format'])->toBe('xlsx')
        ->and($result['gold_path'])->toBe(resource_path('corpus/estimates/gold/EST-XLSX-LSR-001.gold.json'))
        ->and($path)->toBeFile();
    unset($result);
    expect(is_file($path))->toBeFalse();
});
