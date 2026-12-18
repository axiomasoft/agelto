<?php

declare(strict_types=1);

use App\Actions\Procurement\Document\FinalizeRepresentationAction;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\RepresentationStoreRepository;
use App\Services\Procurement\Document\StoredDocumentWriter;
use App\Services\Procurement\Prepare\DocumentFormatRegistry;
use App\Services\Procurement\Prepare\Strategies\ArchiveStrategy;
use App\Services\Procurement\Prepare\Strategies\ScanStrategy;
use App\Services\Storage\FileLocationResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

beforeEach(fn () => StoredDocumentFixtures::reset());

/**
 * Контракт представлений: носитель, идемпотентность записи, дефолтная политика
 * резолвера и цепочка стратегий подготовки.
 */
test('повторный storeOrUpdate идемпотентен по recipe kind range и отвергает изменение immutable bytes', function () {
    $version = DocumentVersion::factory()->create();
    $finalize = app(FinalizeRepresentationAction::class);
    $disk = app(FileLocationResolver::class)->currentDocumentsDisk();
    Storage::disk($disk)->put('documents/aa/first.pdf', str_repeat('a', 100));
    Storage::disk($disk)->put('documents/aa/second.pdf', str_repeat('b', 200));
    $attributes = ['storage_path' => 'documents/aa/first.pdf', 'disk' => $disk, 'mime' => 'application/pdf', 'size_bytes' => 100, 'generated_at' => now()];
    $first = $finalize->execute($version, RepresentationKind::Pdf, $attributes);
    $second = $finalize->execute($version, RepresentationKind::Pdf, $attributes);
    expect($second->id)->toBe($first->id)->and($second->size_bytes)->toBe(100);
    $changed = [...$attributes, 'storage_path' => 'documents/aa/second.pdf', 'size_bytes' => 200];
    expect(fn () => $finalize->execute($version, RepresentationKind::Pdf, $changed))->toThrow(LogicException::class, 'Immutable representation');
    expect($first->refresh()->storage_path)->toBe('documents/aa/first.pdf')
        ->and(DocumentRepresentation::query()->where('document_version_id', $version->id)->count())->toBe(1);
    $newRecipe = $finalize->execute($version, RepresentationKind::Pdf, [...$changed, 'meta' => ['tool_version' => '2']]);
    expect($newRecipe->id)->not->toBe($first->id)->and($newRecipe->size_bytes)->toBe(200)
        ->and(DocumentRepresentation::query()->where('document_version_id', $version->id)->count())->toBe(2);

    Storage::disk($disk)->put('documents/aa/next-source.pdf', '%PDF-next-source');
    $current = app(StoredDocumentWriter::class)->version([
        'document_id' => $version->document_id, 'filename' => 'next.pdf', 'mime' => 'application/pdf',
        'disk' => $disk, 'storage_path' => 'documents/aa/next-source.pdf',
    ]);
    $meta = ['z' => 'last', 'tool_version' => 'historical/1', 'a' => 'first'];
    $historical = $finalize->execute($version, RepresentationKind::Pdf,
        [...$changed, 'meta' => $meta, 'page_count' => 3, 'token_estimate' => 17]);
    expect($historical->document_version_id)->toBe($version->id)
        ->and($version->document->refresh()->current_version_id)->toBe($current->id)
        ->and($historical->preparation_recipe_hash)->toBe(hash('sha256', json_encode(['stored-format', 'historical/1', $meta], JSON_THROW_ON_ERROR)))
        ->and($historical->page_count)->toBe(3)->and($historical->token_estimate)->toBe(17)
        ->and(json_decode($historical->getAttribute('coverage_manifest'), true, flags: JSON_THROW_ON_ERROR))->toEqual([
            'unit' => 'page', 'source_units' => 3, 'covered' => [], 'missing' => [[0, 3]], 'complete' => false,
        ]);
});

test('tuple version recipe kind range уникален на уровне схемы — повтор отбивается БД', function () {
    $version = DocumentVersion::factory()->create();

    DocumentRepresentation::factory()->create([
        'document_version_id' => $version->id,
        'kind' => RepresentationKind::Pdf,
    ]);

    expect(fn () => DocumentRepresentation::factory()->create([
        'document_version_id' => $version->id,
        'kind' => RepresentationKind::Pdf,
    ]))->toThrow(QueryException::class);
});

test('разные kind одной версии живут рядом, allFor возвращает оба', function () {
    $version = DocumentVersion::factory()->create();

    DocumentRepresentation::factory()->create(['document_version_id' => $version->id, 'kind' => RepresentationKind::Pdf]);
    DocumentRepresentation::factory()->create(['document_version_id' => $version->id, 'kind' => RepresentationKind::TextGrid]);

    expect(app(RepresentationStoreRepository::class)->allFor($version))->toHaveCount(2);
});

test('registry закрывает known extensions и не даёт catch-all для неизвестного формата', function () {
    $registry = app(DocumentFormatRegistry::class);

    expect($registry->forExtension('pdf')['strategy'] ?? null)->toBe(ScanStrategy::class)
        ->and($registry->forExtension('zip')['strategy'] ?? null)->toBe(ArchiveStrategy::class)
        ->and($registry->forExtension('unknown'))->toBeNull();
});

test('surviving kind reader выбирает latest complete recipe и не принимает page batch как полное представление', function (): void {
    $version = DocumentVersion::factory()->create();
    DocumentRepresentation::factory()->create(['document_version_id' => $version->id, 'kind' => RepresentationKind::Pdf, 'storage_path' => 'complete-old.pdf']);
    $current = DocumentRepresentation::factory()->create(['document_version_id' => $version->id, 'kind' => RepresentationKind::Pdf, 'storage_path' => 'complete-new.pdf', 'preparation_recipe_hash' => hash('sha256', 'new recipe')]);
    DocumentRepresentation::factory()->create(['document_version_id' => $version->id, 'kind' => RepresentationKind::Pdf, 'storage_path' => 'latest-batch.pdf', 'range_key' => 'pages:0:1']);
    expect(app(RepresentationStoreRepository::class)->find($version, RepresentationKind::Pdf)->id)->toBe($current->id);
});

test('выбор входа сохраняет адрес оригинала и требует полное представление текущей версии', function (): void {
    $version = DocumentVersion::factory()->create(['extension' => 'xlsx']);
    $store = app(RepresentationStoreRepository::class);
    $analysis = app(AnalysisRepository::class);
    $locations = app(FileLocationResolver::class);
    expect($locations->forDocumentVersion($version)->path)->toBe($version->storage_path)
        ->and($store->find($version, RepresentationKind::Pdf))->toBeNull()
        ->and($analysis->preparedCandidate($version->id))->toBeNull();

    $pdf = DocumentRepresentation::factory()->create(['document_version_id' => $version->id, 'kind' => RepresentationKind::Pdf]);
    expect($locations->forRepresentation($store->find($version, RepresentationKind::Pdf))->path)->toBe($pdf->storage_path)
        ->and($store->find($version, RepresentationKind::PdfAlt))->toBeNull()
        ->and($analysis->preparedCandidate($version->id))->toBeNull();

    $complete = '{"unit":"page","source_units":1,"covered":[[0,1]],"missing":[],"complete":true}';
    foreach ([RepresentationKind::Text, RepresentationKind::TextGrid, RepresentationKind::StructuredXml] as $kind) {
        $representation = DocumentRepresentation::factory()->create([
            'document_version_id' => $version->id, 'kind' => $kind, 'coverage_manifest' => $complete,
        ]);
        $candidate = $analysis->preparedCandidate($version->id);
        expect($candidate->representationId)->toBe($representation->id)
            ->and($candidate->representationHash->hex)->toBe($representation->content_hash)
            ->and($candidate->fileDisk)->toBe($version->disk)
            ->and($candidate->fileKey)->toBe($version->storage_path);
    }
    expect($store->find($version, RepresentationKind::Pdf)->id)->toBe($pdf->id);
});
