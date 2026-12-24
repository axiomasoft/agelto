<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\ReusedPreparedDocument;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\LocalEstimateSourcePreparer;
use App\Services\Procurement\Document\PrepareHandler;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrPublisher;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\LayoutBlockInput;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use App\Services\Procurement\Prepare\RepresentationWriter;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Screening\EstimateCandidateScanner;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;
use Tests\Support\ProcessCore\StubPdfTools;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

beforeEach(function (): void {
    config()->set('intel.ir.enabled', false);
    config()->set('intel.ir.storage', 'inline_zstd');
    config()->set('intel.ir.disk', 'intel_s3');
    config()->set('intel.ir.zstd_level', 9);
});

/**
 * Создаёт S3-диск к изолированному Silo `core-test-intel` в обход `TestFilesystemIsolation`.
 */
function buildIrCoreTestIntelSiloDisk(): Filesystem
{
    $processCoreTest = getenv('PROCESS_CORE_TEST');
    $endpoint = getenv('AWS_ENDPOINT');
    $bucket = getenv('AWS_INTEL_BUCKET');
    $key = getenv('AWS_ACCESS_KEY_ID');
    $secret = getenv('AWS_SECRET_ACCESS_KEY');
    $region = getenv('AWS_DEFAULT_REGION');

    if ($processCoreTest !== '1'
        || $endpoint !== 'http://object-storage:9000'
        || $bucket !== 'core-test-intel'
        || $key !== 'core_test'
        || ! is_string($secret) || $secret === ''
        || ! is_string($region) || $region === '') {
        throw new RuntimeException('Отказ обращения к S3: тест Silo разрешён только внутри agelto_core_test.');
    }

    return Storage::build([
        'driver' => 's3',
        'key' => $key,
        'secret' => $secret,
        'region' => $region,
        'bucket' => $bucket,
        'endpoint' => $endpoint,
        'use_path_style_endpoint' => true,
        'throw' => true,
        'http' => ['connect_timeout' => 5, 'timeout' => 15],
    ]);
}

test('AC-1: intel_document_ir имеет PK, CHECK pii_state/ir_storage и все 4 индекса', function (): void {
    $intel = DB::connection('intel');

    $indexes = collect($intel->select(
        "SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'intel_document_ir' ORDER BY indexname",
    ))->mapWithKeys(static fn (object $row): array => [$row->indexname => $row->indexdef])->all();

    expect($indexes)->toHaveKeys([
        'intel_document_ir_pkey',
        'intel_document_ir_last_seen_month_idx',
        'intel_document_ir_structural_fingerprint_idx',
        'intel_document_ir_ocr_quality_builder_idx',
        'intel_document_ir_outline_gin',
    ])
        ->and($indexes['intel_document_ir_outline_gin'])->toContain('USING gin')
        ->and($indexes['intel_document_ir_outline_gin'])->toContain('jsonb_path_ops');

    $sha = hash('sha256', 'check-constraint-doc');
    $irSha = hash('sha256', '{}');

    // Негатив: попытка записать pii_state = 0 отклоняется PG CHECK.
    expect(fn () => $intel->statement(
        <<<'SQL'
            INSERT INTO intel_document_ir (
                content_sha256, structural_fingerprint, ir_schema, builder_version, source_ext,
                kind_flags, ocr_quality, pii_state, redactor_version, outline,
                ir_storage, ir_codec, ir_bytes_raw, ir_bytes_compressed, ir_zstd_inline,
                ir_sha256, first_seen_month, last_seen_month
            ) VALUES (
                ?, NULL, 'document-ir/1', 'ir-builder/1.0', 'txt',
                1, 1, 0, 1, '[]'::jsonb,
                1, 1, 2, 2, decode('7b7d', 'hex'),
                ?, '2026-12-01'::date, '2026-12-01'::date
            )
            SQL,
        [$sha, $irSha],
    ))->toThrow(QueryException::class);

    // Негатив: попытка записать недопустимый ir_storage = 3 отклоняется PG CHECK.
    expect(fn () => $intel->statement(
        <<<'SQL'
            INSERT INTO intel_document_ir (
                content_sha256, structural_fingerprint, ir_schema, builder_version, source_ext,
                kind_flags, ocr_quality, pii_state, redactor_version, outline,
                ir_storage, ir_codec, ir_bytes_raw, ir_bytes_compressed, ir_zstd_inline,
                ir_sha256, first_seen_month, last_seen_month
            ) VALUES (
                ?, NULL, 'document-ir/1', 'ir-builder/1.0', 'txt',
                1, 1, 1, 1, '[]'::jsonb,
                3, 1, 2, 2, decode('7b7d', 'hex'),
                ?, '2026-12-01'::date, '2026-12-01'::date
            )
            SQL,
        [$sha, $irSha],
    ))->toThrow(QueryException::class);

    // Негатив: валидаторы DocumentIrEnvelope и DocumentIrRepository также отвергают pii_state=0.
    expect(fn () => new DocumentIrEnvelope(
        schema: DocumentIrEnvelope::SCHEMA,
        meta: [],
        outline: [],
        parts: [],
        kindFlags: 0,
        ocrQuality: DocumentIrEnvelope::OCR_NATIVE,
        piiState: PiiState::Unchecked,
        redactorVersion: 1,
        structuralFingerprint: str_repeat('a', 64),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => app(DocumentIrRepository::class)->upsertIdempotent([
        'content_sha256' => $sha,
        'structural_fingerprint' => null,
        'ir_schema' => DocumentIrEnvelope::SCHEMA,
        'builder_version' => DocumentIrEnvelope::BUILDER_VERSION,
        'source_ext' => 'txt',
        'kind_flags' => 1,
        'ocr_quality' => 1,
        'pii_state' => 0,
        'redactor_version' => 1,
        'outline_json' => '[]',
        'ir_storage' => 1,
        'ir_codec' => 1,
        'ir_bytes_raw' => 2,
        'ir_bytes_compressed' => 2,
        'ir_zstd_inline' => '{}',
        'ir_disk' => null,
        'ir_ref' => null,
        'ir_byte_offset' => null,
        'ir_byte_length' => null,
        'ir_sha256' => $irSha,
        'first_seen_month' => '2026-12-01',
        'last_seen_month' => '2026-12-01',
    ]))->toThrow(InvalidArgumentException::class);
});

test('AC-2: DocumentIrBuilder строит flow, grid, xml_tree, layout с очисткой шума, structural_fingerprint и PiiRedactor', function (): void {
    $builder = app(DocumentIrBuilder::class);

    // 1. Flow с повторяющимися колонтитулами, пустой страницей, ЭЦП и ПДн.
    $flowContent = implode("\n", [
        '[page:1]',
        'ООО Ромашка — шаблон колонтитула',
        '1. Техническое задание на поставку насосов',
        'Контактное лицо: Иванов Иван Иванович, тел. +7 (999) 123-45-67, email: ivanov@example.ru',
        'СНИЛС 123-456-789 01, паспорт серия 45 10 номер 123456',
        '[page:2]',
        'ООО Ромашка — шаблон колонтитула',
        '   ',
        '[page:3]',
        'ООО Ромашка — шаблон колонтитула',
        'Подписано ЭП. Сертификат: 01ab23cd45ef',
        '[page:4]',
        'ООО Ромашка — шаблон колонтитула',
        '1. Техническое задание на поставку насосов',
        'Контактное лицо: Иванов Иван Иванович, тел. +7 (999) 123-45-67, email: ivanov@example.ru',
        'СНИЛС 123-456-789 01, паспорт серия 45 10 номер 123456',
    ]);

    $flowIr = $builder->build(
        kind: RepresentationKind::Text,
        content: $flowContent,
        sourceExt: 'docx',
        mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        layoutBlocks: [
            new LayoutBlockInput(
                page: 5,
                blocks: [
                    ['type' => 'image_card', 'bbox' => [0, 0, 400, 300], 'text' => 'Скриншот Ozon: Насос', 'ocr_conf' => 0.94],
                ],
                width: 1654,
                height: 2339,
                title: 'Скриншоты КП Ozon',
            ),
        ],
    );

    $flowJson = $flowIr->toCanonicalJson();
    expect($flowIr->schema)->toBe('document-ir/1')
        ->and($flowIr->kindFlags)->toBe(DocumentIrEnvelope::KIND_FLOW | DocumentIrEnvelope::KIND_LAYOUT)
        ->and($flowIr->piiState)->toBe(PiiState::Redacted)
        ->and($flowIr->ocrQuality)->toBe(DocumentIrEnvelope::OCR_HIGH)
        ->and($flowJson)->not->toContain('ivanov@example.ru')
        ->and($flowJson)->not->toContain('123-456-789 01')
        ->and($flowJson)->not->toContain('45 10 номер 123456')
        ->and($flowJson)->not->toContain('Иванов Иван Иванович')
        ->and($flowIr->parts[1]['blocks'][0]['repeated'])->toBeTrue()
        ->and($flowIr->parts[1]['blocks'][0]['text'])->toBe('ООО Ромашка — шаблон колонтитула')
        ->and($flowJson)->toContain('[EMAIL]')
        ->and($flowJson)->toContain('[PHONE]')
        ->and($flowJson)->toContain('[SNILS]')
        ->and($flowJson)->toContain('[PASSPORT]')
        ->and($flowJson)->toContain('[PERSON]')
        ->and($flowIr->outline[0]['noise_hint'])->toBeNull()
        ->and($flowIr->outline[1]['noise_hint'])->toBe('blank')
        ->and($flowIr->outline[2]['noise_hint'])->toBe('eds_signature')
        ->and($flowIr->outline[3]['noise_hint'])->toBe('duplicate_page')
        ->and($flowIr->outline[4]['kind'])->toBe('layout')
        ->and($flowIr->outline[4]['kind_hint'])->toBe('marketplace_offer');

    // 2. Grid с пустым листом и хвостовыми пустыми строками/столбцами.
    $gridA = implode("\n", [
        '=== Лист: ЛСР №02-01-01 ===',
        "№\tНаименование\tКол-во\t\t",
        "1\tКабель ВВГнг\t100\t\t",
        "\t\t\t",
        '=== Лист: Пустой лист ===',
        "\t\t",
    ]);
    $gridB = implode("\n", [
        '=== Лист: ЛСР №09-99-99 ===',
        "№\tНаименование\tКол-во",
        "1\tТруба стальная\t50",
        '=== Лист: Пустой лист ===',
    ]);

    $gridIrA = $builder->build(
        kind: RepresentationKind::TextGrid,
        content: $gridA,
        sourceExt: 'xlsx',
        meta: ['merged_ranges' => ['ЛСР №02-01-01' => ['A1:C1']]],
    );
    $gridIrB = $builder->build(
        kind: RepresentationKind::TextGrid,
        content: $gridB,
        sourceExt: 'xlsx',
    );

    expect($gridIrA->kindFlags)->toBe(DocumentIrEnvelope::KIND_GRID)
        ->and($gridIrA->parts[0]['cols'])->toBe(3)
        ->and($gridIrA->parts[0]['merged_ranges'])->toBe(['A1:C1'])
        ->and($gridIrA->parts[0]['rows'])->toHaveCount(2)
        ->and($gridIrA->outline[0]['kind_hint'])->toBe('estimate')
        ->and($gridIrA->parts[1]['rows'])->toBe([])
        ->and($gridIrA->outline[1]['noise_hint'])->toBe('blank')
        ->and($gridIrA->structuralFingerprint)->toBe($gridIrB->structuralFingerprint);

    // 3. XML tree.
    $xmlIr = $builder->build(
        kind: RepresentationKind::StructuredXml,
        content: '<?xml version="1.0" encoding="UTF-8"?><export xmlns="urn:gsfx"><item id="1"><name>ЛСР Монтаж</name></item></export>',
        sourceExt: 'gge',
        mime: 'application/xml',
    );
    expect($xmlIr->kindFlags)->toBe(DocumentIrEnvelope::KIND_XML_TREE)
        ->and($xmlIr->parts[0]['root'])->toBe('export')
        ->and($xmlIr->parts[0]['namespace'])->toBe('urn:gsfx')
        ->and($xmlIr->outline[0]['kind_hint'])->toBe('estimate');
});

test('AC-2: inline_zstd, дедупликация по content_sha256, конкурентный upsert, gzip-fallback и PayloadIntegrityException', function (): void {
    $builder = app(DocumentIrBuilder::class);
    $repo = app(DocumentIrRepository::class);
    $store = new DocumentIrStore(repository: $repo, storageMode: DocumentIrStore::MODE_INLINE_ZSTD, zstdLevel: 9);

    $sha = hash('sha256', 'dedup-inline-source');
    $envelope = $builder->build(
        kind: RepresentationKind::Text,
        content: str_repeat("Раздел 1. Техническое задание на ремонт.\n", 20),
        sourceExt: 'docx',
    );

    expect($store->put($sha, $envelope, '2026-10-01'))->toBeTrue();
    $firstRow = $repo->findBySha256($sha);
    expect($firstRow)->not->toBeNull()
        ->and($firstRow['ir_storage'])->toBe(DocumentIrEnvelope::STORAGE_INLINE_ZSTD)
        ->and($firstRow['ir_disk'])->toBeNull()
        ->and($firstRow['ir_ref'])->toBeNull()
        ->and($firstRow['first_seen_month'])->toBe('2026-10-01')
        ->and($firstRow['last_seen_month'])->toBe('2026-10-01')
        ->and($firstRow['ir_bytes_compressed'])->toBeLessThan($firstRow['ir_bytes_raw']);

    // Повторный put() в следующем месяце не дублирует байты и не перезаписывает first_seen_month/ir_sha256.
    expect($store->put($sha, $envelope, '2026-12-01'))->toBeFalse();
    $secondRow = $repo->findBySha256($sha);
    expect($secondRow['first_seen_month'])->toBe('2026-10-01')
        ->and($secondRow['last_seen_month'])->toBe('2026-12-01')
        ->and($secondRow['ir_sha256'])->toBe($firstRow['ir_sha256']);

    $revision = static fn () => DB::connection('intel')->scalar(
        'SELECT xmin::text FROM intel_document_ir WHERE content_sha256=?', [$sha],
    );
    $before = $revision();
    expect($store->put($sha, $envelope, '2026-12-31'))->toBeFalse()
        ->and($store->put($sha, $envelope, '2026-11-01'))->toBeFalse()
        ->and($revision())->toBe($before);

    // Конкурентный прямой upsertIdempotent обновляет только last_seen_month без UniqueViolation и без перезаписи тела.
    $updated = $repo->upsertIdempotent([
        'content_sha256' => $sha,
        'structural_fingerprint' => str_repeat('b', 64),
        'ir_schema' => DocumentIrEnvelope::SCHEMA,
        'builder_version' => 'ir-builder/9.9',
        'source_ext' => 'pdf',
        'kind_flags' => 8,
        'ocr_quality' => 3,
        'pii_state' => 2,
        'redactor_version' => 99,
        'outline_json' => '[]',
        'ir_storage' => 1,
        'ir_codec' => 1,
        'ir_bytes_raw' => 2,
        'ir_bytes_compressed' => 2,
        'ir_zstd_inline' => 'XX',
        'ir_disk' => null,
        'ir_ref' => null,
        'ir_byte_offset' => null,
        'ir_byte_length' => null,
        'ir_sha256' => hash('sha256', 'XX'),
        'first_seen_month' => '2025-01-01',
        'last_seen_month' => '2027-02-01',
    ]);
    expect($updated)->toBeTrue();

    $afterRace = $repo->findBySha256($sha);
    expect($afterRace['first_seen_month'])->toBe('2026-10-01')
        ->and($afterRace['last_seen_month'])->toBe('2027-02-01')
        ->and($afterRace['builder_version'])->toBe(DocumentIrEnvelope::BUILDER_VERSION)
        ->and($afterRace['ir_sha256'])->toBe($firstRow['ir_sha256']);

    $loaded = $store->get($sha);
    expect($loaded)->not->toBeNull()
        ->and($loaded->toCanonicalJson())->toBe($envelope->toCanonicalJson());

    // Принудительный gzip-fallback работает корректно.
    $gzipSha = hash('sha256', 'gzip-fallback-source');
    $gzipStore = new DocumentIrStore(
        repository: $repo,
        storageMode: DocumentIrStore::MODE_INLINE_ZSTD,
        zstdLevel: 6,
        zstdEnabled: false,
    );
    expect($gzipStore->put($gzipSha, $envelope, '2026-12-01'))->toBeTrue();
    $gzipRow = $repo->findBySha256($gzipSha);
    expect($gzipRow['ir_codec'])->toBe(DocumentIrEnvelope::CODEC_GZIP)
        ->and($gzipStore->get($gzipSha)?->toCanonicalJson())->toBe($envelope->toCanonicalJson());

    // Негатив: подмена 1 байта в ir_zstd_inline -> PayloadIntegrityException.
    DB::connection('intel')->statement(
        'UPDATE intel_document_ir SET ir_zstd_inline = set_byte(ir_zstd_inline, 2, get_byte(ir_zstd_inline, 2) # 1) WHERE content_sha256 = ?',
        [$gzipSha],
    );
    expect(fn () => $gzipStore->get($gzipSha))->toThrow(PayloadIntegrityException::class);
});

test('AC-2 & AC-3: s3_bundle без ListObjectsV2, проверка целостности S3 и 152-ФЗ redact запрещает воскрешение', function (): void {
    $builder = app(DocumentIrBuilder::class);
    $repo = app(DocumentIrRepository::class);
    $baseDisk = Storage::fake('intel_ir_s3_mock');
    $mockDisk = Mockery::mock($baseDisk)->makePartial();
    $mockDisk->shouldNotReceive('files');
    $mockDisk->shouldNotReceive('allFiles');
    $mockDisk->shouldNotReceive('directories');
    $mockDisk->shouldReceive('put')->once()->andReturnUsing(
        static fn (string $path, mixed $contents): bool => $baseDisk->put($path, $contents),
    );

    $store = new DocumentIrStore(
        repository: $repo,
        storageMode: DocumentIrStore::MODE_S3_BUNDLE,
        diskName: 'intel_ir_s3_mock',
        diskResolver: static fn (): Filesystem => $mockDisk,
    );

    $sha = hash('sha256', 's3-bundle-source');
    $envelope = $builder->build(
        kind: RepresentationKind::Text,
        content: "Раздел 1. Спецификация оборудования.\nОтветственный: Петров П.П., petrov@example.ru",
        sourceExt: 'docx',
    );

    expect($store->put($sha, $envelope, '2026-11-01'))->toBeTrue();
    // Повторный put() дедуплицирует без второго S3 PUT.
    expect($store->put($sha, $envelope, '2026-12-01'))->toBeFalse();

    $row = $repo->findBySha256($sha);
    expect($row['ir_storage'])->toBe(DocumentIrEnvelope::STORAGE_S3_BUNDLE)
        ->and($row['ir_zstd_inline'])->toBeNull()
        ->and($row['ir_ref'])->not->toBeNull()
        ->and($store->get($sha)?->toCanonicalJson())->toBe($envelope->toCanonicalJson());

    $ref = (string) $row['ir_ref'];
    $originalBytes = (string) $baseDisk->get($ref);
    expect($originalBytes)->not->toBe('');

    // Подмена 1 байта в S3-объекте -> PayloadIntegrityException.
    $corrupted = $originalBytes;
    $mid = (int) floor(strlen($corrupted) / 2);
    $corrupted[$mid] = chr(ord($corrupted[$mid]) ^ 0xFF);
    $baseDisk->put($ref, $corrupted);
    expect(fn () => $store->get($sha))->toThrow(PayloadIntegrityException::class);

    // Восстановим и отзовём по 152-ФЗ.
    $baseDisk->put($ref, $originalBytes);
    $store->redact($sha);
    // Повторный redact() идемпотентен.
    $store->redact($sha);

    $redactedRow = $repo->findBySha256($sha);
    expect($redactedRow['redacted_at'])->not->toBeNull()
        ->and($redactedRow['ir_zstd_inline'])->toBeNull()
        ->and($redactedRow['ir_disk'])->toBeNull()
        ->and($redactedRow['ir_ref'])->toBeNull()
        ->and($baseDisk->exists($ref))->toBeFalse()
        ->and($store->get($sha))->toBeNull();

    // Повторный put() НЕ воскрешает отозванную запись и НЕ пишет новый S3-объект!
    expect($store->put($sha, $envelope, '2027-01-01'))->toBeFalse()
        ->and($baseDisk->exists($ref))->toBeFalse()
        ->and($store->get($sha))->toBeNull();

    // Реальная проверка Silo core-test-intel внутри изолированного rig (как в IntelStorageServicesTest).
    if (getenv('PROCESS_CORE_TEST') === '1') {
        $silo = buildIrCoreTestIntelSiloDisk();
        $siloStore = new DocumentIrStore(
            repository: $repo,
            storageMode: DocumentIrStore::MODE_S3_BUNDLE,
            diskName: 'intel_s3',
            diskResolver: static fn (): Filesystem => $silo,
        );
        $siloSha = hash('sha256', 's3-bundle-real-silo-'.uniqid('', true));
        try {
            expect($siloStore->put($siloSha, $envelope, '2026-12-01'))->toBeTrue()
                ->and($siloStore->get($siloSha)?->toCanonicalJson())->toBe($envelope->toCanonicalJson());
        } finally {
            $siloStore->redact($siloSha);
        }
    }
});

test('AC-3: при INTEL_IR_ENABLED=false выполняется 0 обращений к intel и intel_s3', function (): void {
    StoredDocumentFixtures::reset();
    config()->set('intel.ir.enabled', false);

    $origIntel = config('database.connections.intel');
    config()->set('database.connections.intel.host', '127.0.0.1');
    config()->set('database.connections.intel.port', 1);
    DB::purge('intel');

    $intelS3Mock = Mockery::mock(Storage::fake('intel_s3_zero'));
    $intelS3Mock->shouldNotReceive('put');
    $intelS3Mock->shouldNotReceive('get');
    $intelS3Mock->shouldNotReceive('files');
    Storage::set('intel_s3', $intelS3Mock);

    $intelQueries = 0;
    DB::listen(static function (QueryExecuted $event) use (&$intelQueries): void {
        if ($event->connectionName === 'intel') {
            $intelQueries++;
        }
    });

    try {
        $version = DocumentVersion::factory()->create(['filename' => 'plain.txt', 'extension' => 'txt']);
        $disk = Storage::fake('ir-disabled-disk');
        $representation = app(RepresentationWriter::class)->write(
            disk: $disk,
            version: $version,
            kind: RepresentationKind::Text,
            path: 'prepared/plain.txt',
            content: 'Без публикации IR',
            attributes: [
                'storage_path' => 'prepared/plain.txt',
                'disk' => 'ir-disabled-disk',
                'size_bytes' => 1,
                'mime' => 'text/plain',
                'meta' => [],
                'generated_at' => now(),
            ],
        );

        expect($representation->exists)->toBeTrue()
            ->and($intelQueries)->toBe(0);
    } finally {
        config()->set('database.connections.intel', $origIntel);
        DB::purge('intel');
    }
});

test('AC-3: fail-open при отказе DB::connection(intel) не ломает RepresentationWriter::write() и PrepareHandler::execute()', function (): void {
    StoredDocumentFixtures::reset();
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();

    $origIntel = config('database.connections.intel');

    // Настраиваем заведомо недоступное подключение intel и включаем IR.
    config()->set('intel.ir.enabled', true);
    config()->set('database.connections.intel.host', '127.0.0.1');
    config()->set('database.connections.intel.port', 1);
    config()->set('database.connections.intel.connect_timeout', 1);
    DB::purge('intel');

    try {
        // 1. RepresentationWriter::write() завершается успешно без отката pgsql.
        $version = DocumentVersion::factory()->create([
            'filename' => 'tz.txt',
            'extension' => 'txt',
        ]);
        $disk = Storage::fake('ir-fail-open-disk');
        $representation = app(RepresentationWriter::class)->write(
            disk: $disk,
            version: $version,
            kind: RepresentationKind::Text,
            path: 'prepared/tz.txt',
            content: 'Техническое задание на поставку',
            attributes: [
                'storage_path' => 'prepared/tz.txt',
                'disk' => 'ir-fail-open-disk',
                'size_bytes' => 1,
                'mime' => 'text/plain',
                'meta' => [],
                'generated_at' => now(),
            ],
        );
        expect($representation->exists)->toBeTrue()
            ->and(DocumentRepresentation::query()->whereKey($representation->id)->exists())->toBeTrue();

        // 2. PrepareHandler::execute() завершается успешно (StageSucceeded) без отката pgsql.
        $f = new PrepareFixtures;
        $tools = new StubPdfTools(1);
        $ctx = $f->context();
        $firstOutcome = $f->handler($tools)->execute($f->input, $ctx);
        app(WorkFinalizer::class)->finish($ctx->lease(), $firstOutcome);

        $ctx2 = $f->context();
        $secondOutcome = $f->handler($tools)->execute($f->input, $ctx2);
        expect($secondOutcome)->toBeInstanceOf(StageSucceeded::class);
    } finally {
        config()->set('database.connections.intel', $origIntel);
        DB::purge('intel');
    }
});

test('AC-3: публикация IR через DocumentIrPublisher откладывается через DB::afterCommit вне транзакции pgsql', function (): void {
    config()->set('intel.ir.enabled', true);

    $publisher = app(DocumentIrPublisher::class);
    $store = app(DocumentIrStore::class);
    $sha = hash('sha256', 'after-commit-ir-doc');

    expect(DB::connection('pgsql')->transactionLevel())->toBe(0);

    DB::connection('pgsql')->transaction(function () use ($publisher, $store, $sha): void {
        $publisher->publishBestEffort(
            contentSha256: $sha,
            kind: RepresentationKind::Text,
            content: 'Содержимое внутри транзакции pgsql',
            sourceExt: 'txt',
        );

        // Внутри незавершённой транзакции pgsql записи в intel ещё нет!
        expect($store->get($sha))->toBeNull();
    });

    // После commit публикация выполнена.
    expect($store->get($sha))->not->toBeNull();
});

test('AC-3: PrepareHandler публикует IR на StageSucceeded и обновляет last_seen_month на ReusedPreparedDocument', function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    config()->set('intel.ir.enabled', true);

    $f = new PrepareFixtures;
    $tools = new StubPdfTools(1);
    $ctx = $f->context();
    $first = $f->handler($tools)->execute($f->input, $ctx);
    app(WorkFinalizer::class)->finish($ctx->lease(), $first);

    $ctx2 = $f->context();
    $second = $f->handler($tools)->execute($f->input, $ctx2);
    expect($second)->toBeInstanceOf(StageSucceeded::class);
    app(WorkFinalizer::class)->finish($ctx2->lease(), $second);

    $version1 = DocumentVersion::query()->findOrFail($f->input->documentVersionId);
    $sourceSha = strtolower($version1->content_hash);

    $repo = app(DocumentIrRepository::class);
    $row = $repo->findBySha256($sourceSha);
    expect($row)->not->toBeNull()
        ->and($row['ir_schema'])->toBe('document-ir/1')
        ->and($row['pii_state'])->toBeIn([1, 2]);

    // Откатим last_seen_month в прошлое и проверим, что reuse-ветка PrepareHandler обновит его.
    DB::connection('intel')->statement(
        "UPDATE intel_document_ir SET last_seen_month = '2026-01-01'::date WHERE content_sha256 = ?",
        [$sourceSha],
    );

    $rawBytes = (string) Storage::disk($version1->disk)->get($version1->storage_path);
    $domain = DocumentStorageFixtures::domain();
    $doc2 = DocumentStorageFixtures::document();
    $rev2 = DocumentStorageFixtures::observe(
        new DocumentHead($doc2->id, 1, null),
        DocumentStorageFixtures::upload($rawBytes, $domain),
        new SourceDocumentMetadata('copy.pdf', 'application/pdf'),
    );

    $work2 = new WorkId(LedgerFixtures::uuid());
    $input2 = new PrepareInput($rev2->id, $f->input->preparationRecipeHash);
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $work2,
        input: $input2,
        inputRevision: $rev2->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    $lease2 = FinalizeFixtures::running($work2);
    $ctx3 = app(ExecutionContextFactory::class)->open($lease2);
    $reusedOutcome = app()->makeWith(PrepareHandler::class, ['tools' => $tools])->execute($input2, $ctx3);
    expect($reusedOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($reusedOutcome->result)->toBeInstanceOf(ReusedPreparedDocument::class);

    $afterReuse = $repo->findBySha256($sourceSha);
    expect($afterReuse['last_seen_month'])->not->toBe('2026-01-01');
    $hash = $reusedOutcome->result->representationHash->hex;
    $proof = app(DocumentIrProof::class);
    $firstBytes = $proof->recover($version1->id, $sourceSha, $hash);
    expect($firstBytes)->not->toBeNull()->and($proof->recover($rev2->id, $sourceSha, $hash))->toBe($firstBytes);
});

test('IR восстанавливает байты и координаты TextGrid, отзыв и расхождение блокируют повтор', function (): void {
    config(['intel.ir.enabled' => true]);
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $f = new PrepareFixtures;
    $version = DocumentVersion::query()->findOrFail($f->input->documentVersionId);
    $proof = app(DocumentIrProof::class);
    $text = "## SHEET: Лист 1\n[sheet:1:row:4]\n4\tСтена\t\t3\n\n[sheet:1:row:6]\n6\tПроём\t\t2\n## SHEET: Лист 2\n[sheet:2:row:1]\n1\tБалка\t\t1\n";
    $hash = hash('sha256', $text);
    $sha = $version->content_hash;
    $builder = app(DocumentIrBuilder::class);
    $ir = $builder->build(RepresentationKind::TextGrid, $text);
    expect($ir->parts)->toHaveCount(2)
        ->and($ir->parts[0]['row_numbers'])->toBe([0, 1, 3, 4])
        ->and($proof->recover($version->id, $sha, $hash))->toBeNull()
        ->and($proof->publish($version->id, $sha, $hash, $ir))->toBeTrue()
        ->and($proof->verifyExisting($version->id, $sha, hash('sha256', $text.'.')))->toBeFalse()
        ->and($proof->recover($version->id, $sha, $hash))->toBe($text)
        ->and($proof->recover($version->id, $sha, hash('sha256', $text.'.')))->toBeNull();
    expect(fn () => $proof->publish($version->id, $sha, $hash, $builder->build(RepresentationKind::Text, 'other')))->toThrow(RuntimeException::class);
    app(DocumentIrStore::class)->redact($sha);
    expect($proof->recover($version->id, $sha, $hash))->toBeNull();
    expect(fn () => $proof->publish($version->id, $sha, $hash, $ir))->toThrow(RuntimeException::class);
});

test('IR сохраняет только обратимые входы анализа', function (): void {
    $builder = app(DocumentIrBuilder::class);
    foreach (["[page:1]\n Протокол    закупки\n", '{"items":[{"name":"Труба"}]}'] as $i => $text) {
        $ir = $builder->build($i ? RepresentationKind::StructuredXml : RepresentationKind::Text, $text);
        expect(PreparedIrBytes::restore($ir, hash('sha256', $text)))->toBe($text);
    }
    foreach (['', 'Текст test@example.ru', 'Сбой OCR'] as $text) {
        $ir = $builder->build(RepresentationKind::Text, $text, meta: $text === 'Сбой OCR' ? ['ocr_quality' => 'low'] : []);
        expect(PreparedIrBytes::restore($ir, hash('sha256', $text)))->toBeNull();
    }
});

test('IR хранит координаты объединений отдельно от текста и не переносит предпросмотр', function (): void {
    $text = "## TEXT_GRID_FORMAT: escaped_v1\n## SHEET: Лист 1\n[sheet:1:row:4]\n4\t123\t123";
    $builder = app(DocumentIrBuilder::class);
    $maps = [[[4, 1, 4, 2]]];
    $ir = $builder->build(RepresentationKind::TextGrid, $text, meta: [
        'workbook_manifest' => ['grid_merges' => $maps, 'previews' => [['head' => 'private sample']]],
    ]);
    expect($ir->meta['sheet_count'])->toBe(1)
        ->and($ir->meta['grid_merges'])->toBe($maps)
        ->and($ir->toCanonicalJson())->not->toContain('private sample')
        ->and(PreparedIrBytes::restore($ir, hash('sha256', $text)))->toBe($text);
    expect(fn () => $builder->build(RepresentationKind::TextGrid, $text, meta: [
        'workbook_manifest' => ['grid_merges' => [[[4, 1, 4, 'private sample']]]],
    ]))->toThrow(UnexpectedValueException::class);
});

test('сохраняет страницу 7 с ячейками, координатами и повторяемым скринингом', function (): void {
    $input = '';
    $geometry = [];
    for ($i = 1; $i <= 13; $i++) {
        $body = $i === 7
            ? "Пояснения\n№ | Наименование | Ед. | Количество | Цена\n1 | Укладка плитки | м2 | 17,50 | 1 250,00\nУсловия выполнения работ"
            : "Общий заголовок\nТекст $i";
        $input .= "[page:$i]\n$body\n";
        $geometry[] = ['source' => 'native', 'width' => 600, 'height' => 800, 'rotation' => 0, 'unmapped' => 0, 'page' => $i,
            'words' => $i === 7 ? [[strpos($body, '17,50'), 5, 100, 200, 125, 213]] : []];
    }
    $sha = hash('sha256', 'page-7-source');
    $store = app(DocumentIrStore::class);
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $input, 'pdf', meta: ['page_geometry' => $geometry]);
    expect($store->put($sha, $ir))->toBeTrue();
    $part = $store->part($sha, 6);
    $text = PreparedIrBytes::restore($store->get($sha), hash('sha256', $input));
    expect($part)->toBe($ir->parts[6])
        ->and($part['geometry']['words'][0][0])->toBe(2)
        ->and($part['blocks'][2]['header'])->toBe([6, 1])
        ->and($part['blocks'][2]['cells'][3])->toBe(['raw' => '17,50', 'decimal' => '17.50'])
        ->and($part['blocks'][2]['cells'][4])->toBe(['raw' => '1 250,00', 'decimal' => '1250.00'])
        ->and($text)->toBe($input)
        ->and((new EstimateCandidateScanner)->preview($text, false))->toContain('Укладка плитки')
        ->and($store->part($sha, 13))->toBeNull();

    DB::connection('intel')->update('UPDATE intel_document_ir SET ir_zstd_inline=set_byte(ir_zstd_inline,ir_bytes_compressed-1, get_byte(ir_zstd_inline,ir_bytes_compressed-1) # 1) WHERE content_sha256=?', [$sha]);
    expect($store->part($sha, 6))->toBe($part)
        ->and(fn () => $store->part($sha, 12))->toThrow(PayloadIntegrityException::class)
        ->and(fn () => $store->get($sha))->toThrow(PayloadIntegrityException::class);
    $store->redact($sha);
    expect($store->part($sha, 6))->toBeNull();
});

test('сохраняет физические адреса и связывает только однозначно пронумерованные фрагменты', function (): void {
    $pages = [
        1 => "№ | Название | Количество | Цена\n1 | Работа | 1 | 30",
        2 => '2 | Разборка | 2 |',
        3 => "| стен | | 100\n3 | Сборка | 1 | 70",
        4 => '4 | Установка | 1 | 150',
        5 => "5 | Монтаж | 1 | 50\nИтого | | | 500\nПримечания\n№ | Товар | Количество | Сумма\n1 | Болт | 1 | 20",
    ];
    $build = function (array $order, array $overrides = []) use ($pages) {
        $text = '';
        foreach ($order as $i => $n) {
            $text .= '[page:'.($i + 1)."]\nЛист $n из 5\n".($overrides[$n] ?? $pages[$n])."\n";
        }

        return (new DocumentIrBuilder)->build(RepresentationKind::Text, $text);
    };
    $store = app(DocumentIrStore::class);
    foreach ([[1, 2, 3, 4, 5], [1, 3, 2, 4, 5]] as $order) {
        $ir = $build($order);
        $sha = hash('sha256', implode(',', $order));
        $store->put($sha, $ir);
        $index = array_flip($order);
        $last = $store->part($sha, 4);
        $header = $last['blocks'][1]['header'];
        expect($ir->meta['flow']['order'])->toBe(array_values(array_map(fn ($n) => $index[$n], range(1, 5))))
            ->and($ir->meta['flow']['gaps'])->toBe([])
            ->and($store->part($sha, $header[0])['blocks'][$header[1]]['cells'][3]['raw'])->toBe('Цена')
            ->and($store->part($sha, $index[2])['blocks'][1]['continues_at'])->toBe([$index[3], 1])
            ->and($store->part($sha, $index[3])['blocks'][1]['continuation_of'])->toBe([$index[2], 1])
            ->and($last['blocks'][2]['role'])->toBe('total')
            ->and($last['blocks'][5]['header'])->toBe([4, 4]);
    }
    foreach ([[1, 2, 4, 5], [1, 2, 2, 4, 5], [1, 2, 3, 4, 5, 1]] as $order) {
        $ir = $build($order);
        expect($ir->meta['flow']['gaps'])->not->toBeEmpty()
            ->and($ir->parts[1]['blocks'][1])->not->toHaveKey('header');
    }
    $changed = $build([1, 2, 3, 4, 5], [4 => "№ | Название | Количество | Сумма\n".$pages[4]]);
    expect($changed->meta['flow']['gaps'])->toContain('new_header:3:1')
        ->and($changed->parts[3]['blocks'][2]['header'])->toBe([3, 1]);
});

test('проверка переименованной книги из корпуса и повтор из intel дают один результат без исходника', function (): void {
    config(['intel.ir.enabled' => true]);
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $source = app(LocalEstimateSourcePreparer::class)->resolveSource('EST-XLSX-KS2-003');
    $fixture = new PrepareFixtures(file_get_contents($source['path']));
    $renamed = sys_get_temp_dir().'/ir-'.bin2hex(random_bytes(8)).'.unknown';
    $reviews = new LocalDocumentReview;
    try {
        copy($source['path'], $renamed);
        $direct = $reviews->file($renamed);
        $grid = app(TextGridRenderer::class)->render($source['path'], 'xlsx');
        $sha = hash_file('sha256', $renamed);
        $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::TextGrid, $grid['text'], 'xlsx', meta: ['workbook_manifest' => $grid['workbook_manifest']]);
        $version = $fixture->input->documentVersionId;
        expect(app(DocumentIrProof::class)->publish($version, $sha, hash('sha256', $grid['text']), $ir))->toBeTrue();
    } finally {
        unset($source, $grid, $ir);
        unlink($renamed);
    }

    Storage::shouldReceive('disk')->never();
    expect($direct['positions'])->toBe(20)
        ->and($direct['digest'])->not->toBeNull()
        ->and($reviews->stored($version, $sha))->toBe($direct)
        ->and(fn () => $reviews->stored($version + 1, $sha))->toThrow(RuntimeException::class);
});

test('нативный локальный разбор GSFX без отправки в модель', function (): void {
    $source = app(LocalEstimateSourcePreparer::class)->resolveSource('EST-GSFX-LSR-001');
    $review = (new LocalDocumentReview)->file($source['path']);
    expect($review['positions'])->toBe(110)->and($review['resources'])->toBe(470);
});

test('повтор и пропуск физических якорей не дают доказательства порядка', function (int $last): void {
    $text = "[page:1]\nАкт\n[page:$last]\nИтого\n";
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $text, 'doc', meta: ['detected_format' => 'pdf']);
    expect($ir->sourceExt)->toBe('pdf')
        ->and($ir->meta['gaps'])->toContain('ambiguous_page_anchors')
        ->and(PreparedIrBytes::restore($ir, hash('sha256', $text)))->toBeNull();
})->with([1, 3]);

test('обезличенная при подготовке опись не превращается в исходную при повторной сборке', function (): void {
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::TextGrid, "## SHEET: Лист\n1 | 10\n", 'xlsx', meta: ['inventory_redacted' => true]);
    expect($ir->piiState)->toBe(PiiState::Redacted)->and($ir->meta)->not->toHaveKey('separators');
});

test('без описи листов или геометрии PDF подтверждение структуры закрыто', function (): void {
    $builder = new DocumentIrBuilder;
    $grid = $builder->build(RepresentationKind::TextGrid, "## SHEET: Лист\n1\t10\n", 'xlsx');
    $pdf = $builder->build(RepresentationKind::Text, "[page:1]\nПротокол", 'pdf');
    expect($grid->meta['gaps'])->toContain('missing_sheet_inventory')
        ->and($pdf->meta['gaps'])->toContain('geometry_incomplete');
});

test('два поля CSV сохраняются, оборванная запись остаётся пробелом', function (): void {
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, "Работа;Объём\nМонтаж;2,5\n\"Оборвано;3\n", 'txt', meta: ['delimiter' => ';']);
    expect($ir->parts[0]['blocks'][1]['cells'][1]['decimal'])->toBe('2.5')
        ->and($ir->meta['gaps'])->toContain('unparsed_record:0:2');
});

test('поздний PUT другого слепка не перезаписывает подтверждённый объект того же исходника', function (): void {
    $repo = app(DocumentIrRepository::class);
    $disk = Storage::fake('intel_ir_race');
    $first = new DocumentIrStore($repo, DocumentIrStore::MODE_S3_BUNDLE, 'intel_ir_race');
    $sha = hash('sha256', 'concurrent-ir');
    $builder = app(DocumentIrBuilder::class);
    $committed = $builder->build(RepresentationKind::Text, 'Первая подготовка');
    $other = $builder->build(RepresentationKind::Text, 'Повторная подготовка');
    $delayed = Mockery::mock($disk)->makePartial();
    $delayed->shouldReceive('put')->once()->andReturnUsing(
        static function (string $path, string $contents) use ($first, $sha, $committed, $disk): bool {
            expect($first->put($sha, $committed))->toBeTrue();

            return $disk->put($path, $contents);
        },
    );
    $second = new DocumentIrStore($repo, DocumentIrStore::MODE_S3_BUNDLE, 'intel_ir_race', diskResolver: static fn (): Filesystem => $delayed);
    expect($second->put($sha, $other))->toBeFalse()
        ->and($first->get($sha)?->toCanonicalJson())->toBe($committed->toCanonicalJson())
        ->and($disk->allFiles())->toBe([$repo->findBySha256($sha)['ir_ref']]);
});

test('потеря подтверждения DELETE оставляет отзыв в силе и допускает повтор', function (bool $deleted): void {
    $repo = app(DocumentIrRepository::class);
    $disk = Storage::fake('intel_ir_timeout');
    $store = new DocumentIrStore($repo, DocumentIrStore::MODE_S3_BUNDLE, 'intel_ir_timeout');
    $sha = hash('sha256', 'redact-retry');
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, 'Образец');
    expect($store->put($sha, $ir))->toBeTrue();
    $ref = $repo->findBySha256($sha)['ir_ref'];
    $fault = Mockery::mock($disk)->makePartial();
    $fault->shouldReceive('delete')->once()->andReturnUsing(static function (string $path) use ($deleted, $disk): bool {
        if ($deleted) {
            $disk->delete($path);
            throw new RuntimeException('lost response');
        }

        return false;
    });
    $worker = new DocumentIrStore($repo, DocumentIrStore::MODE_S3_BUNDLE, 'intel_ir_timeout', diskResolver: static fn (): Filesystem => $fault);
    expect(fn () => $worker->redact($sha))->toThrow(RuntimeException::class, $deleted ? 'lost response' : 'IR object deletion failed.')
        ->and($store->get($sha))->toBeNull()
        ->and($store->put($sha, $ir))->toBeFalse()
        ->and($repo->findBySha256($sha)['ir_ref'])->toBe($ref)
        ->and($disk->exists($ref))->toBe(! $deleted);
    $store->redact($sha);
    expect($repo->findBySha256($sha)['ir_ref'])->toBeNull()
        ->and($disk->exists($ref))->toBeFalse();
})->with([false, true]);
