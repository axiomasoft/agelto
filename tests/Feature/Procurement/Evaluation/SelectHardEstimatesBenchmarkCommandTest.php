<?php

declare(strict_types=1);

use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiUiFixtures;

use function Pest\Laravel\artisan;

/**
 * @param  array<string, mixed>  $version
 */
function benchmarkDocument(string $extension, string $title, array $version = [], ?string $disk = null): DocumentVersion
{
    $procurement = Procurement::factory()->create();
    $document = Document::factory()->create([
        'procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id,
        'extension' => $extension, 'title' => $title,
    ]);
    $factory = DocumentVersion::factory()->for($document);
    if ($disk !== null) {
        $factory = $factory->onDisk($disk);
    }

    return $factory->create($version + ['filename' => $title.'.'.$extension, 'extension' => $extension]);
}

function benchmarkManifest(string $runId): array
{
    return json_decode(File::get(storage_path('app/benchmark/'.$runId.'/selection.json')), true, flags: JSON_THROW_ON_ERROR);
}

afterEach(function (): void {
    File::deleteDirectory(storage_path('app/benchmark/bench-select-test'));
    File::deleteDirectory(storage_path('app/benchmark/bench-select-all'));
    File::deleteDirectory(storage_path('app/benchmark/bench-select-local'));
});

test('отбор сложных смет ранжирует сканы, большие PDF и проблемные сметы и пропускает остальное', function (): void {
    Storage::fake('documents-test');

    $scan = benchmarkDocument('JPG', 'Скан сметы', ['size_bytes' => 100]);
    Estimate::factory()->create(['document_version_id' => $scan->id, 'procurement_id' => $scan->document->procurement_id,
        'platform_id' => $scan->document->platform_id, 'rows_extracted' => 10, 'validation_status' => 'valid']);

    $pdf = benchmarkDocument('pdf', 'Локальная смета', ['size_bytes' => 3_000_000]);
    DocumentRepresentation::factory()->create(['document_version_id' => $pdf->id, 'page_count' => 40, 'meta' => ['ocr_page_ratio' => 0.6]]);
    Estimate::factory()->create(['document_version_id' => $pdf->id, 'procurement_id' => $pdf->document->procurement_id,
        'platform_id' => $pdf->document->platform_id, 'rows_extracted' => 250, 'validation_status' => 'invalid']);

    $medium = benchmarkDocument('pdf', 'Средний акт', ['size_bytes' => 600_000]);
    DocumentRepresentation::factory()->create(['document_version_id' => $medium->id, 'page_count' => 12, 'meta' => []]);
    Estimate::factory()->create(['document_version_id' => $medium->id, 'procurement_id' => $medium->document->procurement_id,
        'platform_id' => $medium->document->platform_id, 'rows_extracted' => 80, 'validation_status' => 'valid']);

    $sheet = benchmarkDocument('xlsx', 'Таблица', ['size_bytes' => 100]);
    Estimate::factory()->create(['document_version_id' => $sheet->id, 'procurement_id' => $sheet->document->procurement_id,
        'platform_id' => $sheet->document->platform_id, 'rows_extracted' => 5, 'validation_status' => 'valid']);

    $archive = benchmarkDocument('zip', 'Архив');
    Estimate::factory()->create(['document_version_id' => $archive->id, 'procurement_id' => $archive->document->procurement_id,
        'platform_id' => $archive->document->platform_id]);
    benchmarkDocument('docx', 'Письмо без сметы');

    artisan('ai:benchmark:select-hard', ['--run-id' => ' bench select/test ', '--limit' => 3])->assertSuccessful();
    // Пробелы и слэш в идентификаторе заменяются, ограничение --limit применяется после сортировки по баллу.
    $manifest = benchmarkManifest('bench-select-test');

    expect($manifest['run_id'])->toBe('bench-select-test')->and($manifest['total_candidates_scanned'])->toBe(4)
        ->and($manifest['selected_count'])->toBe(3)
        ->and(array_column($manifest['items'], 'document_version_id'))->toBe([$pdf->id, $medium->id, $scan->id]);

    [$first, $second, $third] = $manifest['items'];
    expect($first['complexity_reasons'])->toBe(['pdf_source', 'scanned_pdf(ocr=0.60)', 'large_pdf(40p)', 'validation:invalid', 'rows:250', 'size:2.9MB'])
        ->and($first['complexity_score'])->toBe(30 + 40 + 35 + 35 + 25 + 15)
        ->and($first['existing_validation_status'])->toBe('invalid')->and($first['has_local_blob'])->toBeFalse()
        ->and($second['complexity_reasons'])->toBe(['pdf_source', 'medium_pdf(12p)', 'rows:80'])
        ->and($second['complexity_score'])->toBe(30 + 20 + 12 + 8)
        ->and($third['complexity_reasons'])->toBe(['image_scan'])->and($third['extension'])->toBe('jpg')
        ->and($third['complexity_score'])->toBe(40);
});

test('отбор учитывает локальные блобы, флаг только скачанных и все типы файлов', function (): void {
    $disk = Storage::fake('documents-test');
    $local = benchmarkDocument('pdf', 'Смета локальная', ['size_bytes' => 100], disk: 'documents-test');
    $disk->put($local->storage_path, 'bytes');
    Estimate::factory()->create(['document_version_id' => $local->id, 'procurement_id' => $local->document->procurement_id,
        'platform_id' => $local->document->platform_id, 'validation_status' => 'valid', 'rows_extracted' => 5]);

    $remote = benchmarkDocument('pdf', 'Смета удалённая', ['size_bytes' => 3_000_000], disk: 'documents-test');
    Estimate::factory()->create(['document_version_id' => $remote->id, 'procurement_id' => $remote->document->procurement_id,
        'platform_id' => $remote->document->platform_id, 'validation_status' => 'invalid', 'rows_extracted' => 250]);
    $byName = benchmarkDocument('xls', 'ЛСР №5', ['filename' => 'ЛСР.xls']);

    artisan('ai:benchmark:select-hard', ['--run-id' => 'bench-select-local', '--only-downloaded' => true])->assertSuccessful();
    $items = benchmarkManifest('bench-select-local')['items'];
    expect(array_column($items, 'document_version_id'))->toBe([$local->id])
        ->and($items[0]['has_local_blob'])->toBeTrue()
        ->and($items[0]['complexity_reasons'])->toBe(['local_blob', 'pdf_source'])
        ->and($items[0]['complexity_score'])->toBe(25 + 30);

    // Удалённая смета сложнее, но отсутствующий файл не должен вытеснить локальную смету.
    artisan('ai:benchmark:select-hard', ['--run-id' => 'bench-select-test', '--limit' => 1])->assertSuccessful();
    expect(array_column(benchmarkManifest('bench-select-test')['items'], 'document_version_id'))->toBe([$local->id]);

    artisan('ai:benchmark:select-hard', ['--run-id' => 'bench-select-all', '--include-all-types' => true])->assertSuccessful();
    $all = array_column(benchmarkManifest('bench-select-all')['items'], null, 'document_version_id');
    expect(array_keys($all))->toContain($local->id, $remote->id, $byName->id)
        ->and($all[$remote->id]['has_local_blob'])->toBeFalse()
        ->and($all[$remote->id]['complexity_reasons'])->not->toContain('local_blob')
        ->and($all[$remote->id]['complexity_score'])->toBe(30 + 35 + 25 + 15);
});

test('отбор использует результат скрининга опубликованного запуска', function (): void {
    [, $run] = AiUiFixtures::accepted(documentType: 'estimate', cardinality: 'single');
    DocumentVersion::query()->whereKey($run->document_version_id)->update(['published_analysis_run_id' => $run->id]);

    artisan('ai:benchmark:select-hard', ['--run-id' => 'bench-select-test'])->assertSuccessful();
    $items = benchmarkManifest('bench-select-test')['items'];

    expect($items)->toHaveCount(1)->and($items[0]['document_version_id'])->toBe((int) $run->document_version_id)
        ->and($items[0]['published_analysis_run_id'])->toBe($run->id);
});
