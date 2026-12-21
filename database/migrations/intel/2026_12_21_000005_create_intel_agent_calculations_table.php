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

        // Непартиционированная таблица воспроизводимых расчётов метрик агента (06.1b, S06, S11 §3).
        $connection->statement(<<<'SQL'
            CREATE TABLE intel_agent_calculations (
                id UUID PRIMARY KEY,
                selection_id UUID NOT NULL REFERENCES intel_agent_selections (id) ON DELETE CASCADE,
                created_by BIGINT NOT NULL,
                tenant_id UUID NULL,
                metric_key TEXT NOT NULL,
                metric_version INTEGER NOT NULL,
                reproducible_inputs_hash BYTEA NOT NULL,
                result_payload JSONB NOT NULL,
                contributors_payload JSONB NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT intel_agent_calculations_created_by_chk CHECK (created_by > 0),
                CONSTRAINT intel_agent_calculations_tenant_null_chk CHECK (tenant_id IS NULL),
                CONSTRAINT intel_agent_calculations_metric_version_chk CHECK (metric_version > 0),
                CONSTRAINT intel_agent_calculations_inputs_hash_len_chk CHECK (octet_length(reproducible_inputs_hash) = 32),
                CONSTRAINT intel_agent_calculations_idempotent_uniq UNIQUE (selection_id, metric_key, metric_version, reproducible_inputs_hash)
            )
            SQL);

        $connection->statement(<<<'SQL'
            ALTER TABLE intel_agent_calculations
                ALTER COLUMN result_payload SET COMPRESSION lz4,
                ALTER COLUMN contributors_payload SET COMPRESSION lz4
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_agent_calculations_created_by_created_at_idx
                ON intel_agent_calculations (created_by, created_at DESC)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_agent_calculations_selection_id_created_at_idx
                ON intel_agent_calculations (selection_id, created_at DESC)
            SQL);
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        $connection->statement('DROP TABLE IF EXISTS intel_agent_calculations');
    }
};
