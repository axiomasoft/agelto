<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Str;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\TestEnvironmentGuard;
use Tests\Support\TestIdentity;

uses(RefreshesIntelDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function intelSynthesisRow(array $overrides = []): array
{
    $month = CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');

    return array_merge([
        'epoch_month' => $month,
        'id' => (string) Str::uuid(),
        'subject_kind_id' => 1,
        'subject_id' => 1001,
        'procurement_id' => 1001,
        'lot_id' => null,
        'tenant_id' => null,
        'document_id' => 2001,
        'document_version_id' => 3001,
        'content_sha256' => str_repeat('a', 64),
        'structural_fingerprint' => str_repeat('b', 64),
        'analysis_run_id' => (string) Str::uuid(),
        'core_analysis_id' => 4001,
        'step' => 'extraction',
        'schema_version' => 'document-extraction/1',
        'recipe_hash' => str_repeat('c', 64),
        'state' => 2,
        'is_active' => true,
        'sections_summary' => json_encode(['tech_spec' => 1], JSON_THROW_ON_ERROR),
        'coverage' => json_encode(['pages_total' => 5], JSON_THROW_ON_ERROR),
        'pii_state' => 1,
        'redactor_version' => 1,
        'redacted_at' => null,
        'payload_storage' => 1,
        'payload_inline' => json_encode(['schema' => 'document-extraction/1'], JSON_THROW_ON_ERROR),
        'payload_disk' => null,
        'payload_ref' => null,
        'payload_byte_offset' => null,
        'payload_byte_length' => null,
        'payload_sha256' => str_repeat('d', 64),
        'payload_bytes' => 36,
        'source_observed_at' => null,
        'published_at' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function intelSectionRow(string $synthesisId, string $epochMonth, array $overrides = []): array
{
    return array_merge([
        'epoch_month' => $epochMonth,
        'id' => (string) Str::uuid(),
        'synthesis_id' => $synthesisId,
        'section_role_id' => 1,
        'span_hash' => str_repeat('e', 64),
        'fragment_span' => json_encode(['start_page' => 1, 'end_page' => 5], JSON_THROW_ON_ERROR),
        'section_schema' => 'tech-spec/1',
        'status_id' => 1,
        'null_reason_id' => null,
        'estimate_id' => null,
        'source_channel_id' => null,
        'prompt_version' => 'v1',
        'claims_count' => 3,
        'issues_count' => 0,
    ], $overrides);
}

/** @return list<string> */
function intelOwnedTables(): array
{
    return [
        'intel_agent_calculations',
        'intel_agent_selections',
        'intel_archive_registry',
        'intel_archive_takedowns',
        'intel_document_ir',
        'intel_document_sections',
        'intel_document_syntheses',
        'intel_entity_tags',
        'intel_link_decisions',
        'intel_lot_profiles',
        'intel_package_membership_events',
        'intel_package_reviews',
        'intel_private_preparations',
        'intel_review_sentences',
        'intel_saved_searches',
        'intel_searchable_facts',
        'intel_taxonomy_terms',
        'intel_workbook_blocks',
        'intel_workbook_staging',
    ];
}

test('AC-1: agelto_test и agelto_intel_test полностью изолированы по схемам, конфигу и обычному migrate', function (): void {
    $coreIntelTables = DB::connection('pgsql')->select(
        "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r', 'p') AND relname LIKE 'intel_%'"
    );
    $intelCoreTables = DB::connection('intel')->select(
        "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r', 'p') AND relname LIKE 'prc_%'"
    );
    $intelOwnedTables = array_map(
        static fn (object $row): string => (string) $row->relname,
        DB::connection('intel')->select(
            "SELECT relname FROM pg_class c
             WHERE c.relnamespace = 'public'::regnamespace
               AND c.relkind IN ('r', 'p')
               AND c.relname LIKE 'intel_%'
               AND NOT EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = c.oid)
             ORDER BY c.relname"
        ),
    );
    $extensions = array_map(
        static fn (object $row): string => (string) $row->extname,
        DB::connection('intel')->select("SELECT extname FROM pg_extension WHERE extname IN ('pgcrypto', 'pg_trgm') ORDER BY extname"),
    );

    expect($coreIntelTables)->toBe([])
        ->and($intelCoreTables)->toBe([])
        ->and($intelOwnedTables)->toBe(intelOwnedTables())
        ->and($extensions)->toBe(['pg_trgm', 'pgcrypto'])
        ->and(config('intel.payload.storage'))->toBe('inline_only')
        ->and(config('intel.payload.disk'))->toBe('intel_s3')
        ->and(config('intel.payload.inline_max_bytes'))->toBe(8192)
        ->and(config('intel.partitions.premake_months'))->toBe(3)
        ->and(config('intel.partitions.gin_freeze_after_months'))->toBe(2)
        ->and(config('filesystems.disks.intel_s3'))->toBeArray();

    // Обычный php artisan migrate на pgsql не видит database/migrations/intel/.
    expect(Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]))->toBe(0);
    $coreIntelTablesAfterMigrate = DB::connection('pgsql')->select(
        "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r', 'p') AND relname LIKE 'intel_%'"
    );
    expect($coreIntelTablesAfterMigrate)->toBe([]);
});

test('AC-2: партиционирование PG19, LZ4-сжатие, составной FK ON DELETE CASCADE и unique/check-ограничения работают физически', function (): void {
    $intel = DB::connection('intel');

    // Все помесячные таблицы партиционированы по RANGE (epoch_month).
    $partitioned = $intel->select(<<<'SQL'
        SELECT c.relname, pt.partstrat, a.attname
        FROM pg_partitioned_table pt
        JOIN pg_class c ON c.oid = pt.partrelid
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = pt.partattrs[0]
        WHERE c.relnamespace = 'public'::regnamespace
        ORDER BY c.relname
        SQL);

    expect(array_map(static fn (object $row): array => [
        'table' => (string) $row->relname,
        'strategy' => (string) $row->partstrat,
        'column' => (string) $row->attname,
    ], $partitioned))->toBe([
        ['table' => 'intel_document_sections', 'strategy' => 'r', 'column' => 'epoch_month'],
        ['table' => 'intel_document_syntheses', 'strategy' => 'r', 'column' => 'epoch_month'],
        ['table' => 'intel_entity_tags', 'strategy' => 'r', 'column' => 'epoch_month'],
        ['table' => 'intel_package_membership_events', 'strategy' => 'r', 'column' => 'epoch_month'],
        ['table' => 'intel_review_sentences', 'strategy' => 'r', 'column' => 'epoch_month'],
        ['table' => 'intel_searchable_facts', 'strategy' => 'r', 'column' => 'epoch_month'],
    ]);

    // Стартовые помесячные партиции [current_month - 1 .. +3] созданы миграцией.
    $baseMonth = CarbonImmutable::now('UTC')->startOfMonth();
    foreach (['intel_document_syntheses', 'intel_document_sections'] as $table) {
        $children = array_map(
            static fn (object $row): string => (string) $row->relname,
            $intel->select(
                'SELECT child.relname FROM pg_inherits i
                 JOIN pg_class parent ON parent.oid = i.inhparent
                 JOIN pg_class child ON child.oid = i.inhrelid
                 WHERE parent.relname = ?
                 ORDER BY child.relname',
                [$table],
            ),
        );

        for ($offset = -1; $offset <= 3; $offset++) {
            $expectedPartition = sprintf('%s_%s', $table, $baseMonth->addMonthsNoOverflow($offset)->format('Y_m'));
            expect($children)->toContain($expectedPartition);
        }
    }

    // SET COMPRESSION lz4 ('l') установлен на крупных JSONB-колонках.
    $compressions = $intel->select(<<<'SQL'
        SELECT c.relname, a.attname, a.attcompression
        FROM pg_attribute a
        JOIN pg_class c ON c.oid = a.attrelid
        WHERE c.relnamespace = 'public'::regnamespace
          AND ((c.relname = 'intel_document_syntheses' AND a.attname IN ('sections_summary', 'coverage', 'payload_inline'))
            OR (c.relname = 'intel_document_sections' AND a.attname = 'fragment_span'))
        ORDER BY c.relname, a.attname
        SQL);

    expect(array_map(static fn (object $row): array => [
        'table' => (string) $row->relname,
        'column' => (string) $row->attname,
        'compression' => (string) $row->attcompression,
    ], $compressions))->toBe([
        ['table' => 'intel_document_sections', 'column' => 'fragment_span', 'compression' => 'l'],
        ['table' => 'intel_document_syntheses', 'column' => 'coverage', 'compression' => 'l'],
        ['table' => 'intel_document_syntheses', 'column' => 'payload_inline', 'compression' => 'l'],
        ['table' => 'intel_document_syntheses', 'column' => 'sections_summary', 'compression' => 'l'],
    ]);

    // Валидная запись + составной FK ON DELETE CASCADE.
    $month = $baseMonth->format('Y-m-d');
    $synthesis = intelSynthesisRow(['epoch_month' => $month]);
    $intel->table('intel_document_syntheses')->insert($synthesis);
    $section = intelSectionRow($synthesis['id'], $month);
    $intel->table('intel_document_sections')->insert($section);

    // Дубль (epoch_month, synthesis_id, section_role_id, section_schema, span_hash) -> UniqueViolation (23505).
    try {
        $intel->table('intel_document_sections')->insert(array_merge($section, ['id' => (string) Str::uuid()]));
        $this->fail('Ожидался UniqueViolation на intel_document_sections.');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('23505');
    }

    // Дубль (epoch_month, document_version_id, analysis_run_id) -> UniqueViolation (23505).
    try {
        $intel->table('intel_document_syntheses')->insert(intelSynthesisRow([
            'epoch_month' => $month,
            'document_version_id' => $synthesis['document_version_id'],
            'analysis_run_id' => $synthesis['analysis_run_id'],
            'is_active' => false,
        ]));
        $this->fail('Ожидался UniqueViolation на (epoch_month, document_version_id, analysis_run_id).');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('23505');
    }

    // Два is_active=true AND redacted_at IS NULL на (epoch_month, document_version_id, step) -> 23505.
    try {
        $intel->table('intel_document_syntheses')->insert(intelSynthesisRow([
            'epoch_month' => $month,
            'document_version_id' => $synthesis['document_version_id'],
            'step' => $synthesis['step'],
            'is_active' => true,
            'redacted_at' => null,
        ]));
        $this->fail('Ожидался partial UniqueViolation на intel_doc_syntheses_active_uniq.');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('23505');
    }

    // Невалидные pii_state=9 и payload_storage=3 -> CheckViolation (23514).
    try {
        $intel->table('intel_document_syntheses')->insert(intelSynthesisRow([
            'epoch_month' => $month,
            'document_version_id' => 9001,
            'pii_state' => 9,
        ]));
        $this->fail('Ожидался CheckViolation на pii_state=9.');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('23514');
    }

    try {
        $intel->table('intel_document_syntheses')->insert(intelSynthesisRow([
            'epoch_month' => $month,
            'document_version_id' => 9002,
            'payload_storage' => 3,
        ]));
        $this->fail('Ожидался CheckViolation на payload_storage=3.');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('23514');
    }

    // Разрешено: два is_active=false и один redacted_at IS NOT NULL + один is_active=true.
    $intel->table('intel_document_syntheses')->insert(intelSynthesisRow([
        'epoch_month' => $month,
        'document_version_id' => $synthesis['document_version_id'],
        'step' => $synthesis['step'],
        'is_active' => false,
    ]));
    $intel->table('intel_document_syntheses')->insert(intelSynthesisRow([
        'epoch_month' => $month,
        'document_version_id' => $synthesis['document_version_id'],
        'step' => $synthesis['step'],
        'is_active' => false,
    ]));
    $intel->table('intel_document_syntheses')->insert(intelSynthesisRow([
        'epoch_month' => $month,
        'document_version_id' => $synthesis['document_version_id'],
        'step' => $synthesis['step'],
        'is_active' => true,
        'redacted_at' => CarbonImmutable::now('UTC')->toIso8601String(),
    ]));

    // Удаление родительского синтеза каскадно удаляет секции.
    $intel->table('intel_document_syntheses')
        ->where('epoch_month', $month)
        ->where('id', $synthesis['id'])
        ->delete();
    expect($intel->table('intel_document_sections')->where('synthesis_id', $synthesis['id'])->count())->toBe(0);

    // Архивные таблицы: UNIQUE (table_name, epoch_month) и PK (procurement_id).
    $intel->table('intel_archive_registry')->insert([
        'table_name' => 'intel_document_syntheses',
        'epoch_month' => $month,
        's3_bucket' => 'core-test-intel',
        's3_prefix' => 'archive/2026/12',
        'manifest_sha256' => str_repeat('f', 64),
        'row_count' => 10,
        'distinct_procurements' => 5,
        'sum_num_min_si' => null,
        'parquet_bytes' => 1024,
        'state' => 3,
    ]);
    try {
        $intel->table('intel_archive_registry')->insert([
            'table_name' => 'intel_document_syntheses',
            'epoch_month' => $month,
            's3_bucket' => 'core-test-intel',
            's3_prefix' => 'archive/2026/12-dup',
            'manifest_sha256' => str_repeat('1', 64),
            'row_count' => 1,
            'distinct_procurements' => 1,
            'sum_num_min_si' => null,
            'parquet_bytes' => 512,
            'state' => 1,
        ]);
        $this->fail('Ожидался UniqueViolation на intel_archive_registry.');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('23505');
    }

    $intel->table('intel_archive_takedowns')->insert([
        'procurement_id' => 777001,
        'epoch_month' => $month,
        'redacted_at' => CarbonImmutable::now('UTC')->toIso8601String(),
    ]);
    try {
        $intel->table('intel_archive_takedowns')->insert([
            'procurement_id' => 777001,
            'epoch_month' => $month,
            'redacted_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ]);
        $this->fail('Ожидался UniqueViolation на intel_archive_takedowns PK.');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('23505');
    }
});

test('AC-3 (шаг 1/2): транзакция pgsql изолирована от intel и оставляет маркер для проверки очистки между тестами', function (): void {
    $month = CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');

    DB::connection('pgsql')->beginTransaction();
    try {
        DB::connection('intel')->table('intel_archive_takedowns')->insert([
            'procurement_id' => 888001,
            'epoch_month' => $month,
            'redacted_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ]);
        DB::connection('intel')->table('intel_document_syntheses')->insert(intelSynthesisRow([
            'epoch_month' => $month,
            'procurement_id' => 888001,
        ]));
    } finally {
        DB::connection('pgsql')->rollBack();
    }

    // Откат транзакции pgsql не откатывает запись в intel.
    expect(DB::connection('intel')->table('intel_archive_takedowns')->where('procurement_id', 888001)->count())->toBe(1)
        ->and(DB::connection('intel')->table('intel_document_syntheses')->where('procurement_id', 888001)->count())->toBe(1);
});

test('AC-3 (шаг 2/2): RefreshesIntelDatabase очищает состояние между тестами и изолирует TEST_TOKEN', function (): void {
    // От предыдущего теста не осталось никаких хвостов.
    expect(DB::connection('intel')->table('intel_archive_takedowns')->count())->toBe(0)
        ->and(DB::connection('intel')->table('intel_document_syntheses')->count())->toBe(0);

    $month = CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');
    $originalDb = (string) config('database.connections.intel.database');
    $token = 'intel_iso_'.getmypid();
    $tokenDb = TestIdentity::forToken($token)->intelDatabase();

    expect($tokenDb)->toBe('agelto_intel_test_test_'.$token)
        ->and(TestIdentity::forToken(null)->intelDatabase())->toBe(TestIdentity::INTEL_SERIAL_DATABASE);

    // Изоляция под TEST_TOKEN: отдельная БД создаётся, наполняется, очищается повторным refreshIntelDatabase().
    ParallelTesting::partialMock()->shouldReceive('token')->andReturn($token);

    try {
        $this->refreshIntelDatabase();

        expect(DB::connection('intel')->getDatabaseName())->toBe($tokenDb);

        DB::connection('intel')->table('intel_archive_takedowns')->insert([
            'procurement_id' => 999001,
            'epoch_month' => $month,
            'redacted_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ]);

        expect(DB::connection('intel')->table('intel_archive_takedowns')->where('procurement_id', 999001)->count())->toBe(1);

        // Повторный refreshIntelDatabase() сбрасывает данные через TestDatabaseBaseline.
        $this->refreshIntelDatabase();
        expect(DB::connection('intel')->table('intel_archive_takedowns')->count())->toBe(0);
    } finally {
        DB::purge('intel');
        config(['database.connections.intel.database' => $originalDb]);
        DB::purge('intel');

        $maintenanceConfig = [...(array) config('database.connections.intel'), 'database' => 'postgres'];
        config(['database.connections.intel_cleanup_maintenance' => $maintenanceConfig]);
        try {
            DB::connection('intel_cleanup_maintenance')->statement(
                'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()',
                [$tokenDb],
            );
            DB::connection('intel_cleanup_maintenance')->statement(
                'DROP DATABASE IF EXISTS '.DB::connection('intel_cleanup_maintenance')->getQueryGrammar()->wrap($tokenDb)
            );
        } finally {
            DB::purge('intel_cleanup_maintenance');
        }
    }

    // В serial-БД ничего не протекло.
    expect(DB::connection('intel')->table('intel_archive_takedowns')->count())->toBe(0);
});

test('AC-4: TestEnvironmentGuard отвергает prod agelto_intel и различает non-intel и intel при TEST_TOKEN', function (): void {
    $originalPgsql = config('database.connections.pgsql.database');
    $originalIntel = config('database.connections.intel.database');

    try {
        // Prod agelto_intel отвергается до первого SQL во всех стражах.
        config(['database.connections.intel.database' => 'agelto_intel']);
        expect(fn () => TestEnvironmentGuard::assertBootstrapTestDatabase($this->app))
            ->toThrow(RuntimeException::class, 'ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА')
            ->and(fn () => TestEnvironmentGuard::assertActiveTestDatabase($this->app))
            ->toThrow(RuntimeException::class, 'ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА')
            ->and(fn () => TestEnvironmentGuard::assertActiveIntelDatabase($this->app))
            ->toThrow(RuntimeException::class, 'ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА');

        // Параллельный TEST_TOKEN=7 с pgsql=agelto_test_test_7 и intel=agelto_intel_test:
        // проходит assertActiveTestDatabase(), но отклоняется строгим assertActiveIntelDatabase().
        ParallelTesting::partialMock()->shouldReceive('token')->andReturn('7');
        config([
            'database.connections.pgsql.database' => 'agelto_test_test_7',
            'database.connections.intel.database' => TestIdentity::INTEL_SERIAL_DATABASE,
        ]);

        TestEnvironmentGuard::assertActiveTestDatabase($this->app);
        expect(fn () => TestEnvironmentGuard::assertActiveIntelDatabase($this->app))
            ->toThrow(RuntimeException::class, 'ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА');

        // С matching intel token DB проходят оба стража.
        config(['database.connections.intel.database' => 'agelto_intel_test_test_7']);
        TestEnvironmentGuard::assertActiveTestDatabase($this->app);
        TestEnvironmentGuard::assertActiveIntelDatabase($this->app);
    } finally {
        config([
            'database.connections.pgsql.database' => $originalPgsql,
            'database.connections.intel.database' => $originalIntel,
        ]);
    }
});

test('откат миграций Intel удаляет все таблицы в правильном порядке и up() восстанавливает схему', function (): void {
    expect(Artisan::call('migrate:rollback', [
        '--database' => 'intel',
        '--path' => 'database/migrations/intel',
        '--force' => true,
        '--no-interaction' => true,
    ]))->toBe(0);

    $remaining = DB::connection('intel')->select(
        "SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r', 'p') AND relname LIKE 'intel_%'"
    );
    expect($remaining)->toBe([]);

    expect(Artisan::call('migrate', [
        '--database' => 'intel',
        '--path' => 'database/migrations/intel',
        '--force' => true,
        '--no-interaction' => true,
    ]))->toBe(0);

    $restored = DB::connection('intel')->select(
        "SELECT relname FROM pg_class c
         WHERE c.relnamespace = 'public'::regnamespace
           AND c.relkind IN ('r', 'p')
           AND c.relname LIKE 'intel_%'
           AND NOT EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = c.oid)"
    );
    $names = array_column($restored, 'relname');
    sort($names);
    expect($names)->toBe(intelOwnedTables());
});
