<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'intel';

    public function up(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        // Непартиционированная таблица сохранённых поисков с повторной проверкой прав AzGuard и retraction (06.2, S06, S11 §3).
        $connection->statement(<<<'SQL'
            CREATE TABLE intel_saved_searches (
                id UUID PRIMARY KEY,
                owner_user_id BIGINT NOT NULL,
                tenant_id UUID NULL,
                title TEXT NOT NULL,
                query_spec JSONB NOT NULL,
                last_snapshot_refs JSONB NOT NULL DEFAULT '[]'::jsonb,
                retracted_count INTEGER NOT NULL DEFAULT 0,
                last_executed_at TIMESTAMPTZ NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT intel_saved_searches_owner_user_id_chk CHECK (owner_user_id > 0),
                CONSTRAINT intel_saved_searches_tenant_null_chk CHECK (tenant_id IS NULL),
                CONSTRAINT intel_saved_searches_title_chk CHECK (btrim(title) <> ''),
                CONSTRAINT intel_saved_searches_retracted_count_chk CHECK (retracted_count >= 0),
                CONSTRAINT intel_saved_searches_snapshot_refs_array_chk CHECK (jsonb_typeof(last_snapshot_refs) = 'array')
            )
            SQL);

        $connection->statement(<<<'SQL'
            ALTER TABLE intel_saved_searches
                ALTER COLUMN query_spec SET COMPRESSION lz4,
                ALTER COLUMN last_snapshot_refs SET COMPRESSION lz4
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_saved_searches_owner_user_id_created_at_idx
                ON intel_saved_searches (owner_user_id, created_at DESC)
            SQL);
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        $connection->statement('DROP TABLE IF EXISTS intel_saved_searches');
    }
};
