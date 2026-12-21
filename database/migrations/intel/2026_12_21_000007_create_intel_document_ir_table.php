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

        // Непартиционированная таблица канонических слепков document-ir/1 с глобальной дедупликацией по content_sha256 (IR0.1, S12 §3).
        $connection->statement(<<<'SQL'
            CREATE TABLE intel_document_ir (
                content_sha256 CHAR(64) PRIMARY KEY,
                structural_fingerprint CHAR(64) NULL,
                ir_schema TEXT NOT NULL,
                builder_version TEXT NOT NULL,
                source_ext TEXT NULL,
                kind_flags SMALLINT NOT NULL,
                ocr_quality SMALLINT NOT NULL,
                pii_state SMALLINT NOT NULL,
                redactor_version SMALLINT NOT NULL,
                outline JSONB NOT NULL,
                ir_storage SMALLINT NOT NULL,
                ir_codec SMALLINT NOT NULL DEFAULT 1,
                ir_bytes_raw INTEGER NOT NULL,
                ir_bytes_compressed INTEGER NOT NULL,
                ir_zstd_inline BYTEA NULL,
                ir_disk TEXT NULL,
                ir_ref TEXT NULL,
                ir_byte_offset BIGINT NULL,
                ir_byte_length INTEGER NULL,
                ir_sha256 CHAR(64) NOT NULL,
                first_seen_month DATE NOT NULL,
                last_seen_month DATE NOT NULL,
                redacted_at TIMESTAMPTZ NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT intel_document_ir_content_sha256_chk CHECK (content_sha256 ~ '^[0-9a-f]{64}$'),
                CONSTRAINT intel_document_ir_ir_sha256_chk CHECK (ir_sha256 ~ '^[0-9a-f]{64}$'),
                CONSTRAINT intel_document_ir_pii_state_chk CHECK (pii_state IN (1, 2)),
                CONSTRAINT intel_document_ir_storage_chk CHECK (ir_storage IN (1, 2)),
                CONSTRAINT intel_document_ir_codec_chk CHECK (ir_codec IN (1, 2)),
                CONSTRAINT intel_document_ir_ocr_quality_chk CHECK (ocr_quality IN (1, 2, 3)),
                CONSTRAINT intel_document_ir_kind_flags_chk CHECK (kind_flags >= 0 AND kind_flags <= 15),
                CONSTRAINT intel_document_ir_bytes_raw_chk CHECK (ir_bytes_raw >= 0),
                CONSTRAINT intel_document_ir_bytes_compressed_chk CHECK (ir_bytes_compressed >= 0)
            )
            SQL);

        $connection->statement(<<<'SQL'
            ALTER TABLE intel_document_ir
                ALTER COLUMN outline SET COMPRESSION lz4
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_document_ir_last_seen_month_idx
                ON intel_document_ir (last_seen_month)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_document_ir_structural_fingerprint_idx
                ON intel_document_ir (structural_fingerprint)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_document_ir_ocr_quality_builder_idx
                ON intel_document_ir (ocr_quality, builder_version)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_document_ir_outline_gin
                ON intel_document_ir USING gin (outline jsonb_path_ops)
            SQL);
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        $connection->statement('DROP TABLE IF EXISTS intel_document_ir');
    }
};
