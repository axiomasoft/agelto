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

        // Непартиционированная таблица приватных воспроизводимых выборок агента (06.1a, S06, S11 §3).
        $connection->statement(<<<'SQL'
            CREATE TABLE intel_agent_selections (
                id UUID PRIMARY KEY,
                created_by BIGINT NOT NULL,
                tenant_id UUID NULL,
                query_spec JSONB NOT NULL,
                subject_refs JSONB NOT NULL,
                subjects_count INTEGER NOT NULL,
                expires_at TIMESTAMPTZ NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT intel_agent_selections_created_by_chk CHECK (created_by > 0),
                CONSTRAINT intel_agent_selections_tenant_null_chk CHECK (tenant_id IS NULL),
                CONSTRAINT intel_agent_selections_subjects_count_chk CHECK (subjects_count >= 0)
            )
            SQL);

        $connection->statement(<<<'SQL'
            ALTER TABLE intel_agent_selections
                ALTER COLUMN query_spec SET COMPRESSION lz4,
                ALTER COLUMN subject_refs SET COMPRESSION lz4
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_agent_selections_created_by_created_at_idx
                ON intel_agent_selections (created_by, created_at DESC)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_agent_selections_expires_at_idx
                ON intel_agent_selections (expires_at)
                WHERE expires_at IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        $connection->statement('DROP TABLE IF EXISTS intel_agent_selections');
    }
};
