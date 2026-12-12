<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('чистая установка создаёт индексы диагностики по каталогу', function (): void {
    $inventory = json_decode(file_get_contents(base_path('tests/Support/ProcessCore/schema-inventory.json')), true, flags: JSON_THROW_ON_ERROR);
    $tables = $inventory['provenance']['audit_performance_indexes']['tables'];
    $expected = [];
    foreach ($tables as $table) {
        $expected += array_column($inventory['baseline']['tables'][$table]['indexes'], 'indexdef', 'indexname');
    }
    ksort($expected);

    $installed = static fn (): array => DB::table('pg_indexes')->where('schemaname', 'public')
        ->whereIn('tablename', $tables)->orderBy('indexname')->pluck('indexdef', 'indexname')->all();

    expect($installed())->toBe($expected);
});

test('откат миграции Proxyma adapter links удаляет prc_proxyma_target_links, сохраняя родительскую таблицу', function (): void {
    DB::statement('CREATE SCHEMA audit_proxyma_rollback');
    DB::statement('SET LOCAL search_path TO audit_proxyma_rollback, public');
    DB::statement('CREATE TABLE prc_source_targets (LIKE public.prc_source_targets INCLUDING INDEXES)');
    $adapter = require database_path('migrations/2026_11_11_100000_create_prc_proxyma_adapter_links.php');
    $adapter->up();

    expect(Schema::hasTable('audit_proxyma_rollback.prc_proxyma_target_links'))->toBeTrue();

    $adapter->down();

    expect(Schema::hasTable('audit_proxyma_rollback.prc_proxyma_target_links'))->toBeFalse()
        ->and(Schema::hasTable('audit_proxyma_rollback.prc_source_targets'))->toBeTrue();
});
