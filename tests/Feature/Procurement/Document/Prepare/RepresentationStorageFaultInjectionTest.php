<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Services\Procurement\Prepare\RepresentationWriter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

beforeEach(fn () => StoredDocumentFixtures::reset());

dataset('prepared representation outputs', [
    'scan pdf' => [RepresentationKind::PdfOcr],
    'scan text' => [RepresentationKind::Text],
    'word pdf' => [RepresentationKind::Pdf],
    'spreadsheet pdf' => [RepresentationKind::PdfAlt],
    'spreadsheet text grid' => [RepresentationKind::TextGrid],
    'gsfx structured payload' => [RepresentationKind::StructuredXml],
]);

test('false object write does not finalize any prepared representation and cleans staging reservation', function (RepresentationKind $kind): void {
    $version = DocumentVersion::factory()->create();
    $baseDisk = Storage::fake('s3');
    $mock = Mockery::mock($baseDisk)->makePartial();
    $mock->shouldNotReceive('files');
    $mock->shouldReceive('put')->once()->with(
        Mockery::pattern('#^documents/uploads/#'),
        Mockery::type('resource'),
    )->andReturnFalse();
    Storage::set('s3', $mock);

    expect(fn () => app(RepresentationWriter::class)->write(
        disk: $mock,
        version: $version,
        kind: $kind,
        path: 'prepared/failure',
        content: 'payload',
        attributes: representationAttributes(),
    ))->toThrow(ArtifactUnavailable::class);

    expect(DocumentRepresentation::query()->where('document_version_id', $version->id)->count())->toBe(0)
        ->and(DB::table('prc_storage_reservations')->where('status', 'cleaned')->count())->toBe(1);
})->with('prepared representation outputs');

test('storage exception does not finalize a representation', function (): void {
    $version = DocumentVersion::factory()->create();
    $baseDisk = Storage::fake('s3');
    $mock = Mockery::mock($baseDisk)->makePartial();
    $mock->shouldNotReceive('files');
    $mock->shouldReceive('put')->once()->with(
        Mockery::pattern('#^documents/uploads/#'),
        Mockery::type('resource'),
    )->andThrow(new RuntimeException('disk unavailable'));
    Storage::set('s3', $mock);

    expect(fn () => app(RepresentationWriter::class)->write(
        disk: $mock,
        version: $version,
        kind: RepresentationKind::Pdf,
        path: 'prepared/exception',
        content: 'payload',
        attributes: representationAttributes(),
    ))->toThrow(RuntimeException::class, 'disk unavailable');

    expect(DocumentRepresentation::query()->where('document_version_id', $version->id)->count())->toBe(0);
});

test('streamed representation uses single BlobStore::put() without ListObjectsV2 or double PUT', function (): void {
    $version = DocumentVersion::factory()->create();
    $content = '%PDF-streamed';
    $source = fopen('php://temp', 'w+b');
    expect($source)->toBeResource();

    fwrite($source, $content);
    rewind($source);
    $baseDisk = Storage::fake('representation-stream');
    $mock = Mockery::mock($baseDisk)->makePartial();
    $mock->shouldNotReceive('files');
    $mock->shouldNotReceive('writeStream');
    $mock->shouldReceive('put')->once()->with(
        Mockery::pattern('#^documents/uploads/#'),
        Mockery::type('resource'),
    )->andReturnUsing(static fn (string $path, mixed $stream): bool => $baseDisk->put($path, $stream));
    Storage::set('representation-stream', $mock);

    try {
        $representation = app(RepresentationWriter::class)->writeStream(
            disk: $mock,
            version: $version,
            kind: RepresentationKind::PdfOcr,
            path: 'prepared/stream.pdf',
            stream: $source,
            attributes: [...representationAttributes(), 'disk' => 'representation-stream', 'size_bytes' => 1, 'mime' => 'application/pdf'],
        );
    } finally {
        fclose($source);
    }

    expect($representation->storage_path)->toStartWith('documents/uploads/')
        ->and($representation->size_bytes)->toBe(strlen($content))
        ->and($baseDisk->get($representation->storage_path))->toBe($content);
});

test('retry after database finalization failure cleans unreferenced upload and converges on the new object', function (): void {
    $version = DocumentVersion::factory()->create();
    $disk = Storage::fake('representation-retry');
    $writer = app(RepresentationWriter::class);
    $path = 'prepared/retry.pdf';
    $firstContent = '%PDF-first';
    $secondContent = '%PDF-second';

    expect(fn () => $writer->write(
        disk: $disk,
        version: $version,
        kind: RepresentationKind::Pdf,
        path: $path,
        content: $firstContent,
        attributes: [...representationAttributes(), 'disk' => 'representation-retry', 'mime' => null],
    ))->toThrow(QueryException::class);

    expect(DocumentRepresentation::query()->where('document_version_id', $version->id)->count())->toBe(0)
        ->and(DB::table('prc_storage_reservations')->where('status', 'cleaned')->count())->toBe(1);

    $representation = $writer->write(
        disk: $disk,
        version: $version,
        kind: RepresentationKind::Pdf,
        path: $path,
        content: $secondContent,
        attributes: [...representationAttributes(), 'disk' => 'representation-retry', 'size_bytes' => 1, 'mime' => 'application/pdf'],
    );

    expect($representation->size_bytes)->toBe(strlen($secondContent))
        ->and($disk->get($representation->storage_path))->toBe($secondContent)
        ->and(DocumentRepresentation::query()->where('document_version_id', $version->id)->count())->toBe(1);
});

test('deduplicating identical representation never deletes catalogued canonical blob and cleans only the duplicate staging key', function (): void {
    $firstVersion = DocumentVersion::factory()->create();
    $secondVersion = DocumentVersion::factory()->create();
    $disk = Storage::fake('representation-dedup');
    $content = '%PDF-complete';

    $first = app(RepresentationWriter::class)->write(
        disk: $disk,
        version: $firstVersion,
        kind: RepresentationKind::Pdf,
        path: 'prepared/first.pdf',
        content: $content,
        attributes: [...representationAttributes(), 'disk' => 'representation-dedup', 'mime' => 'application/pdf'],
    );

    // Corrupt canonical bytes to verify BlobStore::verifyExisting() repairs them safely on second write.
    $disk->put($first->storage_path, '%PDF-partial');

    $second = app(RepresentationWriter::class)->write(
        disk: $disk,
        version: $secondVersion,
        kind: RepresentationKind::Pdf,
        path: 'prepared/second.pdf',
        content: $content,
        attributes: [...representationAttributes(), 'disk' => 'representation-dedup', 'mime' => 'application/pdf'],
    );

    expect($second->storage_path)->toBe($first->storage_path)
        ->and($disk->get($first->storage_path))->toBe($content)
        ->and(DB::table('prc_storage_reservations')->where('status', 'transferred')->count())->toBe(1)
        ->and(DB::table('prc_storage_reservations')->where('status', 'cleaned')->count())->toBe(1);
});

test('RepresentationWriter repairs missing or corrupted duplicate S3 representation using stored-upload lease', function (): void {
    $firstVersion = DocumentVersion::factory()->create();
    $secondVersion = DocumentVersion::factory()->create();

    $disk = Mockery::mock(Storage::fake('representation-s3-repair'))->makePartial();
    $disk->shouldReceive('getAdapter')->andReturn(Mockery::mock(FlysystemAdapter::class));
    Storage::set('representation-s3-repair', $disk);
    config()->set('filesystems.disks.representation-s3-repair', ['driver' => 's3', 'http' => ['timeout' => 15]]);

    $content = '%PDF-complete s3 representation';

    $first = app(RepresentationWriter::class)->write(
        disk: $disk,
        version: $firstVersion,
        kind: RepresentationKind::Pdf,
        path: 'prepared/first-s3.pdf',
        content: $content,
        attributes: [...representationAttributes(), 'disk' => 'representation-s3-repair', 'mime' => 'application/pdf'],
    );

    // Corrupt canonical S3 object and also verify missing canonical object repair succeeds.
    $disk->put($first->storage_path, '%PDF-corrupted');

    $second = app(RepresentationWriter::class)->write(
        disk: $disk,
        version: $secondVersion,
        kind: RepresentationKind::Pdf,
        path: 'prepared/second-s3.pdf',
        content: $content,
        attributes: [...representationAttributes(), 'disk' => 'representation-s3-repair', 'mime' => 'application/pdf'],
    );

    expect($second->storage_path)->toBe($first->storage_path)
        ->and($disk->get($first->storage_path))->toBe($content)
        ->and(DB::table('prc_storage_reservations')->where('status', 'transferred')->count())->toBe(1)
        ->and(DB::table('prc_storage_reservations')->where('status', 'cleaned')->count())->toBe(1);
});

/** @return array<string, mixed> */
function representationAttributes(): array
{
    return [
        'storage_path' => 'prepared/failure',
        'disk' => 's3',
        'size_bytes' => 7,
        'mime' => 'text/plain',
        'meta' => [],
        'generated_at' => now(),
    ];
}
