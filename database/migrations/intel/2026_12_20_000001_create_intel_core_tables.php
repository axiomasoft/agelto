<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'intel';

    public function up(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        $connection->statement('CREATE EXTENSION IF NOT EXISTS pgcrypto');
        $connection->statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        $connection->statement(<<<'SQL'
            CREATE TABLE intel_document_syntheses (
                epoch_month DATE NOT NULL,
                id UUID NOT NULL,
                subject_kind_id SMALLINT NOT NULL,
                subject_id BIGINT NOT NULL,
                procurement_id BIGINT NULL,
                lot_id BIGINT NULL,
                tenant_id INTEGER NULL,
                document_id BIGINT NOT NULL,
                document_version_id BIGINT NOT NULL,
                content_sha256 CHAR(64) NOT NULL,
                structural_fingerprint CHAR(64) NULL,
                analysis_run_id UUID NOT NULL,
                core_analysis_id BIGINT NULL,
                step TEXT NOT NULL,
                schema_version TEXT NOT NULL,
                recipe_hash CHAR(64) NOT NULL,
                state SMALLINT NOT NULL,
                is_active BOOLEAN NOT NULL DEFAULT false,
                sections_summary JSONB NOT NULL,
                coverage JSONB NOT NULL,
                pii_state SMALLINT NOT NULL,
                redactor_version SMALLINT NOT NULL,
                redacted_at TIMESTAMPTZ NULL,
                payload_storage SMALLINT NOT NULL,
                payload_inline JSONB NULL,
                payload_disk TEXT NULL,
                payload_ref TEXT NULL,
                payload_byte_offset BIGINT NULL,
                payload_byte_length INTEGER NULL,
                payload_sha256 CHAR(64) NOT NULL,
                payload_bytes INTEGER NOT NULL,
                source_observed_at TIMESTAMPTZ NULL,
                published_at TIMESTAMPTZ NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                PRIMARY KEY (epoch_month, id),
                CONSTRAINT intel_doc_syntheses_run_uniq UNIQUE (epoch_month, document_version_id, analysis_run_id),
                CONSTRAINT intel_doc_syntheses_pii_state_chk CHECK (pii_state IN (0, 1, 2)),
                CONSTRAINT intel_doc_syntheses_payload_storage_chk CHECK (payload_storage IN (1, 2))
            ) PARTITION BY RANGE (epoch_month)
            SQL);

        $connection->statement(<<<'SQL'
            ALTER TABLE intel_document_syntheses
                ALTER COLUMN sections_summary SET COMPRESSION lz4,
                ALTER COLUMN coverage SET COMPRESSION lz4,
                ALTER COLUMN payload_inline SET COMPRESSION lz4
            SQL);

        $connection->statement(<<<'SQL'
            CREATE UNIQUE INDEX intel_doc_syntheses_active_uniq
                ON intel_document_syntheses (epoch_month, document_version_id, step)
                WHERE is_active = true AND redacted_at IS NULL
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_doc_syntheses_active_procurement_idx
                ON intel_document_syntheses (epoch_month, procurement_id)
                WHERE is_active = true AND redacted_at IS NULL
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_doc_syntheses_content_sha256_idx
                ON intel_document_syntheses (content_sha256)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE TABLE intel_document_sections (
                epoch_month DATE NOT NULL,
                id UUID NOT NULL,
                synthesis_id UUID NOT NULL,
                section_role_id SMALLINT NOT NULL,
                span_hash CHAR(64) NOT NULL,
                fragment_span JSONB NOT NULL,
                section_schema TEXT NOT NULL,
                status_id SMALLINT NOT NULL,
                null_reason_id SMALLINT NULL,
                estimate_id BIGINT NULL,
                source_channel_id SMALLINT NULL,
                prompt_version TEXT NOT NULL,
                claims_count INTEGER NOT NULL DEFAULT 0,
                issues_count INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (epoch_month, id),
                CONSTRAINT intel_doc_sections_synthesis_fk
                    FOREIGN KEY (epoch_month, synthesis_id)
                    REFERENCES intel_document_syntheses (epoch_month, id)
                    ON DELETE CASCADE,
                CONSTRAINT intel_doc_sections_span_uniq
                    UNIQUE (epoch_month, synthesis_id, section_role_id, section_schema, span_hash)
            ) PARTITION BY RANGE (epoch_month)
            SQL);

        $connection->statement(<<<'SQL'
            ALTER TABLE intel_document_sections
                ALTER COLUMN fragment_span SET COMPRESSION lz4
            SQL);

        $connection->statement(<<<'SQL'
            CREATE TABLE intel_archive_registry (
                id BIGSERIAL PRIMARY KEY,
                table_name TEXT NOT NULL,
                epoch_month DATE NOT NULL,
                s3_bucket TEXT NOT NULL,
                s3_prefix TEXT NOT NULL,
                manifest_sha256 CHAR(64) NOT NULL,
                row_count BIGINT NOT NULL,
                distinct_procurements BIGINT NOT NULL,
                sum_num_min_si NUMERIC(24, 6) NULL,
                parquet_bytes BIGINT NOT NULL,
                state SMALLINT NOT NULL,
                quarantine_until TIMESTAMPTZ NULL,
                verified_at TIMESTAMPTZ NULL,
                dropped_at TIMESTAMPTZ NULL,
                CONSTRAINT intel_archive_registry_table_month_uniq UNIQUE (table_name, epoch_month)
            )
            SQL);

        $connection->statement(<<<'SQL'
            CREATE TABLE intel_archive_takedowns (
                procurement_id BIGINT PRIMARY KEY,
                epoch_month DATE NOT NULL,
                redacted_at TIMESTAMPTZ NOT NULL,
                rewritten_at TIMESTAMPTZ NULL
            )
            SQL);

        $baseMonth = CarbonImmutable::now('UTC')->startOfMonth();
        foreach (['intel_document_syntheses', 'intel_document_sections'] as $table) {
            for ($offset = -1; $offset <= 3; $offset++) {
                $from = $baseMonth->addMonthsNoOverflow($offset);
                $to = $from->addMonthsNoOverflow(1);
                $partition = sprintf('%s_%s', $table, $from->format('Y_m'));
                $fromLiteral = $from->format('Y-m-d');
                $toLiteral = $to->format('Y-m-d');

                $connection->statement(
                    "CREATE TABLE IF NOT EXISTS {$partition} PARTITION OF {$table} FOR VALUES FROM ('{$fromLiteral}') TO ('{$toLiteral}')"
                );
            }
        }
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        $connection->statement('DROP TABLE IF EXISTS intel_document_sections');
        $connection->statement('DROP TABLE IF EXISTS intel_document_syntheses');
        $connection->statement('DROP TABLE IF EXISTS intel_archive_takedowns');
        $connection->statement('DROP TABLE IF EXISTS intel_archive_registry');
    }
};
