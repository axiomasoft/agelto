<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\GoldSource;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Llm\LlmCall;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Services\Procurement\Bench\FormatBenchRunner;
use App\Services\Procurement\Prepare\RepresentationResolver;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

beforeEach(fn () => StoredDocumentFixtures::reset());

// Harness бенчмарка форматов: сухой обход БЕЗ LLM-вызова + принуждение представления.

function benchFixture(string $code = 'EST-XLSX-KS2-001'): Fixture
{
    return Fixture::factory()->create(['code' => $code]);
}

/**
 * @return array{0: Document, 1: DocumentVersion}
 */
function benchDocumentAndVersion(?int $procurementId = null, string $extension = 'xlsx'): array
{
    $document = Document::factory()->create(['procurement_id' => $procurementId]);

    $content = "исходник {$extension}";
    Storage::disk('s3')->put("documents/{$extension}/original.{$extension}", $content);

    $version = DocumentVersion::factory()->create([
        'document_id' => $document->id,
        'extension' => $extension,
        'storage_path' => "documents/{$extension}/original.{$extension}",
        'size_bytes' => strlen($content),
    ]);

    return [$document, $version];
}

function benchDatasetExample(Fixture $fixture, DocumentVersion $version): DatasetExample
{
    // Проверяет связь эталона с рабочей копией.
    // GoldImportCommand::resolveWorkingCopy(), здесь эквивалент для синтетики теста: гвард
    // FormatBenchRunner (Implementation Rule 1 ) требует $fixture->document_id === $document->id.
    $fixture->update(['document_id' => $version->document_id]);

    return DatasetExample::factory()->create([
        'fixture_id' => $fixture->id,
        'document_version_id' => $version->id,
        'task' => 'extraction',
        'source' => 'deterministic',
        'gold' => ['estimates' => []],
    ]);
}

beforeEach(function (): void {
    Storage::fake('s3');
    Storage::fake('estimates');
});

test('сухой прогон не делает ни одного LLM-вызова и заполняет predicted', function (): void {
    $fixture = benchFixture();
    [, $version] = benchDocumentAndVersion();
    benchDatasetExample($fixture, $version);

    DocumentRepresentation::factory()->create([
        'document_version_id' => $version->id,
        'kind' => RepresentationKind::TextGrid,
        'storage_path' => 'documents/xlsx/grid.txt',
        'mime' => 'text/plain',
        'size_bytes' => 2000,
        'page_count' => null,
        'token_estimate' => 500,
    ]);
    Storage::disk('s3')->put('documents/xlsx/grid.txt', str_repeat('a', 2000));

    $before = LlmCall::query()->count();

    $artifact = app(FormatBenchRunner::class)->run([$fixture->code], ['text_grid'], dryRun: true, limit: null);

    expect(LlmCall::query()->count())->toBe($before)
        ->and($artifact['mode'])->toBe('dry')
        ->and($artifact['cells'])->toHaveCount(1);

    $cell = $artifact['cells'][0];
    expect($cell['applicable'])->toBeTrue()
        ->and($cell['variant'])->toBe('text_grid')
        ->and($cell['predicted']['input_tokens'])->toBe(500)
        ->and($cell['predicted']['input_cost_micros'])->toBeNull()
        ->and($cell['actual'])->toBeNull()
        ->and($cell['quality'])->toBeNull();
});

test('ячейка с несуществующим вариантом — not_applicable, прогон не падает', function (): void {
    $fixture = benchFixture();
    [, $version] = benchDocumentAndVersion();
    benchDatasetExample($fixture, $version);

    $artifact = app(FormatBenchRunner::class)->run([$fixture->code], ['pdf_ocr'], dryRun: true, limit: null);

    expect($artifact['cells'])->toHaveCount(1)
        ->and($artifact['cells'][0]['variant'])->toBe('pdf_ocr')
        ->and($artifact['cells'][0]['applicable'])->toBeFalse()
        ->and($artifact['cells'][0]['representation'])->toBeNull();
});

test('принуждение kind отдаёт именно его — отсутствующий вариант даёт null (not_applicable)', function (): void {
    $version = DocumentVersion::factory()->create(['extension' => 'xlsx']);

    DocumentRepresentation::factory()->create([
        'document_version_id' => $version->id,
        'kind' => RepresentationKind::TextGrid,
        'storage_path' => 'documents/forced/grid.txt',
        'mime' => 'text/plain',
    ]);

    $forced = app(RepresentationResolver::class)->forLlm($version, RepresentationKind::TextGrid);
    $missing = app(RepresentationResolver::class)->forLlm($version, RepresentationKind::PdfOcr);

    expect($forced)->not->toBeNull()
        ->and($forced['storagePath'])->toBe('documents/forced/grid.txt')
        ->and($forced['extension'])->toBe('txt')
        ->and($missing)->toBeNull();
});

test('forceKind = null даёт сегодняшнее поведение резолвера байт-в-байт', function (): void {
    $version = DocumentVersion::factory()->create([
        'extension' => 'xlsx',
        'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'storage_path' => 'documents/bb/original.xlsx',
    ]);

    $withoutForce = app(RepresentationResolver::class)->forLlm($version);
    $withNullForce = app(RepresentationResolver::class)->forLlm($version, null);

    expect($withNullForce)->toBe($withoutForce)
        ->and($withoutForce)->toBe([
            'storagePath' => 'documents/bb/original.xlsx',
            'disk' => (string) config('documents.disk'),
            'extension' => 'xlsx',
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
});

test('документ — НЕ рабочая копия этого эталона (fixture->document_id не совпадает) — отказ, прогон не падает', function (): void {
    // Проверяет связь эталона с рабочей копией.
    // procurement_id на прямую связь с эталоном — отказ теперь по несовпадению
    // $fixture->document_id/$version->document_id, а не по наличию закупки у документа.
    $fixture = benchFixture();
    [, $version] = benchDocumentAndVersion();
    benchDatasetExample($fixture, $version);
    $fixture->update(['document_id' => Document::factory()->create()->id]);

    $artifact = app(FormatBenchRunner::class)->run([$fixture->code], [], dryRun: true, limit: null);

    expect($artifact['cells'])->toBeEmpty()
        ->and($artifact['rejected'])->toHaveCount(1)
        ->and($artifact['rejected'][0])->toContain($fixture->code);
});

test('эталон без детерминированного gold пропущен — не входит в матрицу', function (): void {
    $fixture = Fixture::factory()->create([
        'code' => 'NEG-XLSX-OTHER-001',
        'type_profile' => [
            'class' => 'est',
            'form' => 'KS2',
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => GoldSource::None->value,
        ],
    ]);
    [, $version] = benchDocumentAndVersion();
    benchDatasetExample($fixture, $version);

    $artifact = app(FormatBenchRunner::class)->run([$fixture->code], [], dryRun: true, limit: null);

    expect($artifact['cells'])->toBeEmpty()
        ->and($artifact['rejected'])->toBeEmpty();
});

test('повторный сухой прогон даёт тот же артефакт (кроме generated_at)', function (): void {
    $fixture = benchFixture();
    [, $version] = benchDocumentAndVersion();
    benchDatasetExample($fixture, $version);

    DocumentRepresentation::factory()->create([
        'document_version_id' => $version->id,
        'kind' => RepresentationKind::TextGrid,
        'storage_path' => 'documents/xlsx/grid.txt',
        'mime' => 'text/plain',
        'size_bytes' => 2000,
        'page_count' => null,
        'token_estimate' => 500,
    ]);
    Storage::disk('s3')->put('documents/xlsx/grid.txt', str_repeat('a', 2000));

    $runner = app(FormatBenchRunner::class);
    $first = $runner->run([$fixture->code], ['text_grid'], dryRun: true, limit: null);
    $second = $runner->run([$fixture->code], ['text_grid'], dryRun: true, limit: null);

    unset($first['generated_at'], $second['generated_at']);

    expect($second)->toBe($first);
});

test('artisan(estimate:bench:formats) без --out пишет артефакт под config(ai.fixtures.reports_dir)', function (): void {
    $reportsDir = sys_get_temp_dir().'/bench-formats-reports-'.Str::uuid();
    config(['ai.fixtures.reports_dir' => $reportsDir]);

    $fixture = benchFixture();
    [, $version] = benchDocumentAndVersion();
    benchDatasetExample($fixture, $version);

    $this->artisan('estimate:bench:formats', ['--code' => [$fixture->code], '--dry-run' => true])
        ->assertExitCode(0);

    $expectedPath = "{$reportsDir}/bench-formats-dry-".now()->format('Y-m-d').'.json';
    expect(is_file($expectedPath))->toBeTrue();

    $decoded = json_decode((string) file_get_contents($expectedPath), associative: true, flags: JSON_THROW_ON_ERROR);
    expect($decoded['mode'])->toBe('dry');

    File::deleteDirectory($reportsDir);
});
