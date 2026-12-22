<?php

declare(strict_types=1);

use BrowseHub\Database\BrowseHubSchemaSets;
use ControLlm\Database\ControLlmSchemaSets;
use Illuminate\Support\Facades\DB;

test('adopted llm_* and bh_* tables match fresh package migrations with zero schema drift', function (): void {
    $tables = [
        'llm_providers',
        'llm_models',
        'llm_accounts',
        'llm_execution_targets',
        'llm_account_quota_snapshots',
        'llm_prompts',
        'llm_budget_accounts',
        'llm_budget_periods',
        'llm_budget_reservations',
        'llm_provider_requests',
        'llm_provider_calls',
        'llm_financial_actions',
        'llm_file_assets',
        'llm_context_caches',
        'llm_routing_policies',
        'llm_async_operations',
        'llm_call_scopes',
        'bh_workstations',
        'bh_profile_bindings',
        'bh_tasks',
        'bh_control_outbox',
    ];

    $freshSchema = 'modular_fresh_parity_'.bin2hex(random_bytes(4));
    $origSearchPath = (string) DB::selectOne('SHOW search_path')->search_path;

    try {
        DB::unprepared("CREATE SCHEMA {$freshSchema}");
        DB::unprepared("SET search_path TO {$freshSchema}");

        foreach ([ControLlmSchemaSets::migrationsPath(), BrowseHubSchemaSets::migrationsPath()] as $dir) {
            $files = glob($dir.'/*.php') ?: [];
            sort($files);
            foreach ($files as $file) {
                $migration = require $file;
                $migration->up();
            }
        }

        // Индексы Agelto поверх схем пакетов (миграции 2026_12_17_110000, 2026_12_19_100000 и 2026_12_20_110000).
        DB::unprepared('CREATE INDEX prc_bh_artifact_gc_idx ON bh_tasks (artifact_ref) WHERE artifact_ref IS NOT NULL');
        DB::unprepared("CREATE INDEX bh_tasks_retention_terminal_idx ON bh_tasks (status, updated_at, id) WHERE status IN ('consumed', 'failed')");
        DB::unprepared('CREATE INDEX llm_calls_failure_call_idx ON llm_provider_calls (failure_code, physical_call_id) WHERE failure_code IS NOT NULL');
        DB::unprepared(<<<'SQL'
            CREATE INDEX llm_async_ingest_invalid_idx ON llm_async_operations (physical_call_id)
            WHERE last_error_code = 'ingest_invalid_input'
               OR CASE WHEN terminal_receipt_body IS JSON OBJECT THEN
                   COALESCE(
                       NULLIF(terminal_receipt_body::jsonb->'attempts'->-1->>'error_code', ''),
                       NULLIF(terminal_receipt_body::jsonb->>'error_code', '')
                   )
               END = 'ingest_invalid_input'
            SQL);

        DB::unprepared("SET search_path TO {$origSearchPath}");

        $placeholders = implode(',', array_fill(0, count($tables), '?'));

        $readSchema = static function (string $schema) use ($tables, $placeholders): array {
            $cols = DB::select(
                "SELECT table_name, column_name, data_type, udt_name, datetime_precision, character_maximum_length, is_nullable,
                        replace(coalesce(column_default, ''), '{$schema}.', '') AS column_default
                 FROM information_schema.columns
                 WHERE table_schema = ? AND table_name IN ({$placeholders})
                 ORDER BY table_name, column_name",
                [$schema, ...$tables],
            );

            $idxs = DB::select(
                "SELECT tablename, indexname, replace(indexdef, ' ON {$schema}.', ' ON ') AS indexdef
                 FROM pg_indexes
                 WHERE schemaname = ? AND tablename IN ({$placeholders})
                 ORDER BY tablename, indexname",
                [$schema, ...$tables],
            );

            $cons = DB::select(
                "SELECT c.relname AS tbl, con.conname, con.contype,
                        replace(pg_get_constraintdef(con.oid), '{$schema}.', '') AS def
                 FROM pg_constraint con
                 JOIN pg_class c ON c.oid = con.conrelid
                 JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = ? AND c.relname IN ({$placeholders}) AND con.contype IN ('p','f','u','c')
                 ORDER BY 1, 2",
                [$schema, ...$tables],
            );

            $trgs = DB::select(
                "SELECT c.relname AS tbl, t.tgname, p.proname,
                        md5(replace(pg_get_functiondef(p.oid), 'FUNCTION {$schema}.', 'FUNCTION ')) AS fn_md5
                 FROM pg_trigger t
                 JOIN pg_class c ON c.oid = t.tgrelid
                 JOIN pg_namespace n ON n.oid = c.relnamespace
                 JOIN pg_proc p ON p.oid = t.tgfoid
                 WHERE NOT t.tgisinternal AND n.nspname = ? AND c.relname IN ({$placeholders})
                 ORDER BY 1, 2",
                [$schema, ...$tables],
            );

            return [
                'cols' => array_map(static fn (object $r): array => (array) $r, $cols),
                'idxs' => array_map(static fn (object $r): array => (array) $r, $idxs),
                'cons' => array_map(static fn (object $r): array => (array) $r, $cons),
                'trgs' => array_map(static fn (object $r): array => (array) $r, $trgs),
            ];
        };

        $adopted = $readSchema('public');
        $fresh = $readSchema($freshSchema);

        expect($adopted['cols'])->toBe($fresh['cols'])
            ->and($adopted['idxs'])->toBe($fresh['idxs'])
            ->and($adopted['cons'])->toBe($fresh['cons'])
            ->and($adopted['trgs'])->toBe($fresh['trgs']);
    } finally {
        DB::unprepared("SET search_path TO {$origSearchPath}");
        DB::unprepared("DROP SCHEMA IF EXISTS {$freshSchema} CASCADE");
    }
});
