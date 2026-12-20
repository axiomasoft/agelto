<?php

declare(strict_types=1);

use App\Enums\Procurement\Intelligence\Contract\AssertionActor;
use App\Enums\Procurement\Intelligence\Contract\AssertionPolarity;
use App\Enums\Procurement\Intelligence\Contract\AssertionRole;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Enums\Procurement\Intelligence\Contract\ProvenanceTier;
use App\Enums\Procurement\Intelligence\Contract\ValueKind;
use App\Enums\Procurement\Intelligence\Storage\ActorCode;
use App\Enums\Procurement\Intelligence\Storage\ArchiveStateCode;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\PolarityCode;
use App\Enums\Procurement\Intelligence\Storage\ProvenanceTierCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SourceChannelCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Enums\Procurement\Intelligence\Storage\ValueKindCode;
use App\Repositories\Procurement\Intelligence\Storage\IntelPartitionRepository;
use App\Services\Procurement\Intelligence\Storage\AnalysisPayloadStore;
use App\Services\Procurement\Intelligence\Storage\IntelCapabilities;
use App\Services\Procurement\Intelligence\Storage\IntelPartitionManager;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use App\Services\Procurement\Intelligence\Storage\StoredPayloadRef;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\RefreshesIntelDatabase;

uses(RefreshesIntelDatabase::class);

/**
 * Создаёт реальный S3-диск к изолированному Silo `core-test-intel` в обход `TestFilesystemIsolation`
 * со строгой проверкой окружения `agelto_core_test`.
 */
function buildCoreTestIntelSiloDisk(): Filesystem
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
        throw new RuntimeException('Отказ обращения к S3: тест Silo разрешён только внутри agelto_core_test (http://object-storage:9000 / core-test-intel).');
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

/**
 * @return array<string, mixed>
 */
function largeIntelPayload(int $approxBytes = 12000): array
{
    $items = [];
    $chunk = str_repeat('Арматура А500С ГОСТ 34028-2016 диаметр 12мм ', 12);
    $count = max(1, (int) ceil($approxBytes / strlen($chunk)));
    for ($i = 1; $i <= $count; $i++) {
        $items[] = [
            'ordinal' => $i,
            'name' => sprintf('Позиция #%d: %s', $i, $chunk),
            'quantity' => $i * 10,
            'unit' => 'т',
        ];
    }

    return [
        'schema' => 'document-extraction/1',
        'meta' => ['z_key' => 'last', 'a_key' => 'first'],
        'items' => $items,
    ];
}

test('AC-1: все 14 SMALLINT-словарей строго соответствуют S11 §2/§3 и согласованы с Contract enums', function (): void {
    $expectedMaps = [
        SubjectKindCode::class => [
            1 => 'procurement',
            2 => 'workspace_project',
            3 => 'contract',
        ],
        SourceFamilyCode::class => [
            1 => 'card_item',
            2 => 'estimate',
            3 => 'tech_spec',
            4 => 'specification',
            5 => 'vor',
            6 => 'contract_draft',
            7 => 'schedule',
            8 => 'kac',
            9 => 'marketplace_offer',
        ],
        ValueKindCode::class => [
            1 => 'quantity',
            2 => 'numeric_range',
            3 => 'categorical',
            4 => 'dimension_tuple',
            5 => 'schedule',
            6 => 'money_price',
            7 => 'regulatory',
        ],
        RoleCode::class => [
            1 => 'required',
            2 => 'example',
            3 => 'offer',
            4 => 'context',
            5 => 'uncertain',
        ],
        ActorCode::class => [
            1 => 'contractor',
            2 => 'customer',
            3 => 'other',
            4 => 'unknown',
        ],
        PolarityCode::class => [
            1 => 'affirmed',
            2 => 'negated',
            3 => 'conditional',
            4 => 'uncertain',
        ],
        ProvenanceTierCode::class => [
            1 => 'structured',
            2 => 'text',
            3 => 'ocr',
            4 => 'inferred',
            5 => 'rule',
            6 => 'human_verified',
        ],
        PiiStateCode::class => [
            0 => 'unchecked',
            1 => 'clean',
            2 => 'redacted',
        ],
        PayloadStorageCode::class => [
            1 => 'inline',
            2 => 's3',
        ],
        SectionRoleCode::class => [
            1 => 'tech_spec',
            2 => 'specification',
            3 => 'vor',
            4 => 'contract_draft',
            5 => 'schedule',
            6 => 'kac',
            7 => 'marketplace_offer',
            8 => 'estimate_ref',
            9 => 'psd_stamp',
            10 => 'other',
        ],
        SectionStatusCode::class => [
            1 => 'accepted',
            2 => 'partial',
            3 => 'empty',
            4 => 'failed',
            5 => 'ref_only',
        ],
        SourceChannelCode::class => [
            1 => 'ozon',
            2 => 'wildberries',
            3 => 'vendor_kp',
            4 => 'price_list',
        ],
        SynthesisStateCode::class => [
            1 => 'candidate',
            2 => 'active',
            3 => 'superseded',
            4 => 'redacted',
        ],
        ArchiveStateCode::class => [
            1 => 'exporting',
            2 => 'uploaded',
            3 => 'verified',
            4 => 'detached',
            5 => 'quarantined',
            6 => 'dropped',
        ],
    ];

    expect($expectedMaps)->toHaveCount(14);

    foreach ($expectedMaps as $enumClass => $expected) {
        $actual = [];
        foreach ($enumClass::cases() as $case) {
            $actual[$case->value] = $case->key();
            expect($enumClass::fromKey($case->key()))->toBe($case)
                ->and($case->label())->toBeString()->not->toBeEmpty();
        }

        expect($actual)->toBe($expected)
            ->and($enumClass::values())->toBe(array_keys($expected))
            ->and(fn () => $enumClass::fromKey('nonexistent_code_key'))->toThrow(InvalidArgumentException::class);
    }

    // Согласованность кодов с Contract-перечислениями фазы 02.
    foreach (ValueKind::cases() as $case) {
        expect(ValueKindCode::from($case->storageCode())->key())->toBe($case->value);
    }
    foreach (AssertionRole::cases() as $case) {
        expect(RoleCode::from($case->storageCode())->key())->toBe($case->value);
    }
    foreach (AssertionActor::cases() as $case) {
        expect(ActorCode::from($case->storageCode())->key())->toBe($case->value);
    }
    foreach (AssertionPolarity::cases() as $case) {
        expect(PolarityCode::from($case->storageCode())->key())->toBe($case->value);
    }
    foreach (ProvenanceTier::cases() as $case) {
        expect(ProvenanceTierCode::from($case->storageCode())->key())->toBe($case->value);
    }
    foreach (PiiState::cases() as $case) {
        expect(PiiStateCode::from($case->storageCode())->key())->toBe($case->value);
    }

    // Инвариант 152-ФЗ: unchecked=0 не допускается к публикации в витрины.
    expect(PiiStateCode::Unchecked->isPublishable())->toBeFalse()
        ->and(PiiStateCode::Clean->isPublishable())->toBeTrue()
        ->and(PiiStateCode::Redacted->isPublishable())->toBeTrue();
});

test('AC-2: inline_only не обращается к S3 даже при payload > 8 КБ, детерминирует sha256 и ловит 1-байтовую подмену', function (): void {
    $diskResolverCalled = 0;
    $store = new AnalysisPayloadStore(
        storageMode: AnalysisPayloadStore::MODE_INLINE_ONLY,
        diskName: 'intel_s3',
        inlineMaxBytes: 8192,
        diskResolver: static function (string $disk) use (&$diskResolverCalled): Filesystem {
            $diskResolverCalled++;
            throw new RuntimeException("S3 не должен вызываться в режиме inline_only (диск: {$disk}).");
        },
    );

    $payload = largeIntelPayload(14000);
    $ref = $store->put($payload, 'syntheses/2026-12');

    expect($diskResolverCalled)->toBe(0)
        ->and($ref->isInline())->toBeTrue()
        ->and($ref->storage)->toBe(PayloadStorageCode::Inline)
        ->and($ref->disk)->toBeNull()
        ->and($ref->ref)->toBeNull()
        ->and($ref->byteOffset)->toBeNull()
        ->and($ref->byteLength)->toBeNull()
        ->and($ref->bytes)->toBeGreaterThan(8192)
        ->and($ref->sha256)->toMatch('/^[0-9a-f]{64}$/');

    // Каноническая сериализация даёт одинаковый sha256 вне зависимости от порядка ключей.
    $refA = $store->put(['b' => 2, 'a' => ['y' => 1, 'x' => 0]], 'syntheses/2026-12');
    $refB = $store->put(['a' => ['x' => 0, 'y' => 1], 'b' => 2], 'syntheses/2026-12');
    expect($refA->sha256)->toBe($refB->sha256)
        ->and($refA->bytes)->toBe($refB->bytes)
        ->and($store->get($ref))->toBe($ref->inlinePayload);

    // Подмена 1 байта в inlinePayload -> PayloadIntegrityException.
    $tamperedInline = $ref->inlinePayload;
    expect($tamperedInline)->toBeArray();
    $tamperedInline['schema'] = 'document-extraction/2';

    $tamperedRef = new StoredPayloadRef(
        storage: $ref->storage,
        inlinePayload: $tamperedInline,
        disk: $ref->disk,
        ref: $ref->ref,
        byteOffset: $ref->byteOffset,
        byteLength: $ref->byteLength,
        sha256: $ref->sha256,
        bytes: $ref->bytes,
    );

    expect(fn () => $store->get($tamperedRef))->toThrow(PayloadIntegrityException::class);

    // delete() на inline не трогает S3.
    $store->delete($ref);
    expect($diskResolverCalled)->toBe(0);
});

test('AC-2: hybrid_s3 реально сжимает zstd и пишет в Silo core-test-intel, ловит подмену 1 байта и идемпотентно удаляет', function (): void {
    $silo = buildCoreTestIntelSiloDisk();
    $prefix = 'tests/intel-storage/'.Str::uuid();

    $store = new AnalysisPayloadStore(
        storageMode: AnalysisPayloadStore::MODE_HYBRID_S3,
        diskName: 'intel_s3',
        inlineMaxBytes: 8192,
        zstdEnabled: true,
        diskResolver: static fn (): Filesystem => $silo,
    );

    $smallRef = $store->put(['schema' => 'document-extraction/1', 'claims' => []], $prefix);
    expect($smallRef->isInline())->toBeTrue();

    $payload = largeIntelPayload(16000);
    $ref = $store->put($payload, $prefix);

    try {
        expect($ref->isExternal())->toBeTrue()
            ->and($ref->storage)->toBe(PayloadStorageCode::S3)
            ->and($ref->disk)->toBe('intel_s3')
            ->and($ref->ref)->toStartWith($prefix.'/')
            ->and($ref->ref)->toEndWith('.json.zst')
            ->and($ref->byteOffset)->toBe(0)
            ->and($ref->byteLength)->toBeGreaterThan(0)
            ->and($ref->byteLength)->toBeLessThan($ref->bytes);

        // Проверяем реальные zstd magic bytes в Silo.
        $rawBytes = $silo->get((string) $ref->ref);
        expect($rawBytes)->toBeString()
            ->and(substr((string) $rawBytes, 0, 4))->toBe("\x28\xB5\x2F\xFD")
            ->and($store->get($ref))->toEqual($store->put($payload, $prefix)->isExternal() ? $store->get($ref) : []);

        $roundTrip = $store->get($ref);
        expect($roundTrip['schema'])->toBe('document-extraction/1')
            ->and($roundTrip['items'])->toHaveCount(count($payload['items']));

        // Подмена ровно 1 байта в объекте S3 -> PayloadIntegrityException.
        $corrupted = (string) $rawBytes;
        $pos = strlen($corrupted) - 1;
        $corrupted[$pos] = chr(ord($corrupted[$pos]) ^ 0x01);
        $silo->put((string) $ref->ref, $corrupted);

        expect(fn () => $store->get($ref))->toThrow(PayloadIntegrityException::class);

        // Удаление и повторное удаление (152-ФЗ retry) идемпотентны.
        $store->delete($ref);
        expect($silo->exists((string) $ref->ref))->toBeFalse()
            ->and(fn () => $store->get($ref))->toThrow(PayloadIntegrityException::class);

        $store->delete($ref);
        expect($silo->exists((string) $ref->ref))->toBeFalse();
    } finally {
        if ($ref->ref !== null) {
            $silo->delete($ref->ref);
        }
    }
});

test('AC-2: hybrid_s3 делает 0 вызовов ListObjectsV2 (files/allFiles) и поддерживает gzip-fallback при отключённом zstd', function (): void {
    $objects = [];

    $mockDisk = Mockery::mock(Filesystem::class);
    $mockDisk->shouldReceive('put')
        ->once()
        ->andReturnUsing(static function (string $path, string $contents) use (&$objects): bool {
            $objects[$path] = $contents;

            return true;
        });
    $mockDisk->shouldReceive('get')
        ->twice()
        ->andReturnUsing(static function (string $path) use (&$objects): ?string {
            return $objects[$path] ?? null;
        });
    $mockDisk->shouldReceive('delete')
        ->twice()
        ->andReturnUsing(static function (string $path) use (&$objects): bool {
            unset($objects[$path]);

            return true;
        });

    // Жёсткий запрет ListObjectsV2: ни одного вызова files/allFiles/directories/allDirectories.
    $mockDisk->shouldNotReceive('files');
    $mockDisk->shouldNotReceive('allFiles');
    $mockDisk->shouldNotReceive('directories');
    $mockDisk->shouldNotReceive('allDirectories');

    $gzipStore = new AnalysisPayloadStore(
        storageMode: AnalysisPayloadStore::MODE_HYBRID_S3,
        diskName: 'intel_s3',
        inlineMaxBytes: 128,
        zstdEnabled: false,
        diskResolver: static fn (): Filesystem => $mockDisk,
    );

    $payload = largeIntelPayload(2048);
    $ref = $gzipStore->put($payload, 'syntheses/gzip-fallback', forceExternal: true);

    expect($ref->isExternal())->toBeTrue()
        ->and($ref->ref)->toEndWith('.json.gz')
        ->and(substr($objects[(string) $ref->ref], 0, 2))->toBe("\x1F\x8B");

    $decoded = $gzipStore->get($ref);
    expect($decoded['schema'])->toBe('document-extraction/1')
        ->and($decoded['items'])->toHaveCount(count($payload['items']));

    // 1-байтовая подмена в gzip payload -> PayloadIntegrityException.
    $raw = $objects[(string) $ref->ref];
    $last = strlen($raw) - 1;
    $raw[$last] = chr(ord($raw[$last]) ^ 0x01);
    $objects[(string) $ref->ref] = $raw;
    expect(fn () => $gzipStore->get($ref))->toThrow(PayloadIntegrityException::class);

    // Идемпотентный delete() на существующем и уже удалённом ключе.
    $gzipStore->delete($ref);
    $gzipStore->delete($ref);
    expect($objects)->toBe([]);
});

test('AC-3: IntelCapabilities точно определяет pgcrypto/pg_trgm и безопасно возвращает false для отсутствующих расширений', function (): void {
    $capabilities = app(IntelCapabilities::class);
    $capabilities->refresh();

    expect($capabilities->hasPgCrypto())->toBeTrue()
        ->and($capabilities->hasPgTrgm())->toBeTrue()
        ->and($capabilities->hasPgTextsearch())->toBeFalse()
        ->and($capabilities->hasBm25())->toBeFalse()
        ->and($capabilities->hasPgVector())->toBeFalse()
        ->and($capabilities->hasPgDuckdb())->toBeFalse()
        ->and($capabilities->hasPgRepack())->toBeFalse()
        ->and($capabilities->hasExtension(''))->toBeFalse()
        ->and($capabilities->hasExtension('unknown_extension_xyz'))->toBeFalse()
        ->and($capabilities->installedExtensions())->toContain('pgcrypto', 'pg_trgm')
        ->and($capabilities->summary())->toMatchArray([
            'pgcrypto' => true,
            'pg_trgm' => true,
            'pg_textsearch' => false,
            'vector' => false,
            'pg_duckdb' => false,
            'pg_repack' => false,
        ]);
});

test('AC-3: IntelPartitionRepository защищён от SQL-инъекции идентификаторов таблицы', function (): void {
    $repository = app(IntelPartitionRepository::class);
    $month = CarbonImmutable::create(2026, 12, 1, 0, 0, 0, 'UTC');

    $invalidNames = [
        '',
        'prc_procurements',
        'intel_document_syntheses; DROP TABLE intel_document_syntheses;--',
        'public.intel_document_syntheses',
        'intel_UPPERCASE',
        'intel_bad-name',
        'intel_'.str_repeat('a', 60),
    ];

    foreach ($invalidNames as $name) {
        expect(fn () => $repository->ensureMonthlyPartition($name, $month))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $repository->listChildPartitions($name))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $repository->freezeOldGinIndexes($name, $month))->toThrow(InvalidArgumentException::class);
    }
});

test('AC-3: intel:partitions:ensure динамически обнаруживает intel_* таблицы, идемпотентно создаёт партиции +3 мес. и замораживает старые GIN-индексы', function (): void {
    $intel = DB::connection('intel');
    $repository = app(IntelPartitionRepository::class);
    $manager = app(IntelPartitionManager::class);

    expect($repository->discoverPartitionedTables())->toBe([
        'intel_document_sections',
        'intel_document_syntheses',
    ]);

    // Создаём новую партиционированную таблицу intel_dynamic_probe во время теста,
    // чтобы доказать динамическое обнаружение через pg_partitioned_table без правок реестра.
    $probeTable = 'intel_dynamic_probe';
    $intel->statement(<<<SQL
        CREATE TABLE {$probeTable} (
            epoch_month DATE NOT NULL,
            id BIGINT NOT NULL,
            meta JSONB NOT NULL DEFAULT '{}'::jsonb,
            PRIMARY KEY (epoch_month, id)
        ) PARTITION BY RANGE (epoch_month)
        SQL);

    try {
        // Создаём старую партицию (2025-01, старше 2 мес.) и свежую (2027-06) с GIN-индексами.
        $oldMonth = CarbonImmutable::create(2025, 1, 1, 0, 0, 0, 'UTC');
        $referenceMonth = CarbonImmutable::create(2027, 6, 1, 0, 0, 0, 'UTC');

        expect($repository->ensureMonthlyPartition($probeTable, $oldMonth))->toBeTrue()
            ->and($repository->ensureMonthlyPartition($probeTable, $oldMonth))->toBeFalse();

        // Индекс на родительской таблице автоматически создаётся на каждой дочерней партиции.
        $intel->statement("CREATE INDEX {$probeTable}_meta_gin_idx ON {$probeTable} USING gin (meta)");

        // Первый прогон Artisan-команды для опорного месяца 2027-06:
        // создаёт [-1 .. +3] (2027_05 .. 2027_09) на всех трёх таблицах и переводит старый GIN (2025_01) в fastupdate=off.
        $exit1 = Artisan::call('intel:partitions:ensure', [
            '--reference-month' => '2027-06',
            '--months' => '3',
            '--freeze-after' => '2',
            '--json' => true,
        ]);
        expect($exit1)->toBe(0);

        /** @var array{tables: list<string>, created_partitions: list<string>, frozen_gin_indexes: list<string>} $firstRun */
        $firstRun = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);

        expect($firstRun['tables'])->toBe([
            'intel_document_sections',
            'intel_document_syntheses',
            $probeTable,
        ]);

        foreach (['2027_05', '2027_06', '2027_07', '2027_08', '2027_09'] as $suffix) {
            expect($firstRun['created_partitions'])->toContain("{$probeTable}_{$suffix}")
                ->and($firstRun['created_partitions'])->toContain("intel_document_syntheses_{$suffix}")
                ->and($firstRun['created_partitions'])->toContain("intel_document_sections_{$suffix}");
        }

        expect($firstRun['frozen_gin_indexes'])->not->toBeEmpty();

        // Проверяем в системных каталогах PG: на старой партиции 2025_01 fastupdate=off,
        // а на свежей партиции 2027_06 fastupdate НЕ переведён в off.
        $oldGinOptions = $intel->selectOne(<<<'SQL'
            SELECT COALESCE(array_to_string(idx.reloptions, ','), '') AS options_csv
            FROM pg_index i
            JOIN pg_class tbl ON tbl.oid = i.indrelid
            JOIN pg_class idx ON idx.oid = i.indexrelid
            JOIN pg_am am ON am.oid = idx.relam
            WHERE tbl.relname = ?
              AND am.amname = 'gin'
            LIMIT 1
            SQL, ["{$probeTable}_2025_01"]);
        $recentGinOptions = $intel->selectOne(<<<'SQL'
            SELECT COALESCE(array_to_string(idx.reloptions, ','), '') AS options_csv
            FROM pg_index i
            JOIN pg_class tbl ON tbl.oid = i.indrelid
            JOIN pg_class idx ON idx.oid = i.indexrelid
            JOIN pg_am am ON am.oid = idx.relam
            WHERE tbl.relname = ?
              AND am.amname = 'gin'
            LIMIT 1
            SQL, ["{$probeTable}_2027_06"]);

        expect((string) ($oldGinOptions->options_csv ?? ''))->toContain('fastupdate=off')
            ->and((string) ($recentGinOptions->options_csv ?? ''))->not->toContain('fastupdate=off');

        // Повторный запуск полностью идемпотентен: 0 новых партиций, 0 повторно замороженных GIN-индексов.
        $secondRun = $manager->ensure(referenceMonth: $referenceMonth, premakeMonths: 3, ginFreezeAfterMonths: 2);
        expect($secondRun['created_partitions'])->toBe([])
            ->and($secondRun['frozen_gin_indexes'])->toBe([])
            ->and($repository->listChildPartitions($probeTable))->toContain(
                "{$probeTable}_2025_01",
                "{$probeTable}_2027_05",
                "{$probeTable}_2027_06",
                "{$probeTable}_2027_07",
                "{$probeTable}_2027_08",
                "{$probeTable}_2027_09",
            );

        // Повторный запуск команды при невалидном аргументе возвращает INVALID (2).
        expect(Artisan::call('intel:partitions:ensure', ['--reference-month' => '2027-99']))->toBe(2);
    } finally {
        $intel->statement("DROP TABLE IF EXISTS {$probeTable}");
        foreach (['intel_document_sections', 'intel_document_syntheses'] as $parent) {
            foreach (['2027_05', '2027_06', '2027_07', '2027_08', '2027_09'] as $suffix) {
                $partition = "{$parent}_{$suffix}";
                $exists = $intel->selectOne(
                    "SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relname = ?",
                    [$partition],
                );
                if ($exists !== null) {
                    $intel->statement("ALTER TABLE \"public\".\"{$parent}\" DETACH PARTITION \"public\".\"{$partition}\"");
                    $intel->statement("DROP TABLE IF EXISTS \"public\".\"{$partition}\"");
                }
            }
        }
    }
});
