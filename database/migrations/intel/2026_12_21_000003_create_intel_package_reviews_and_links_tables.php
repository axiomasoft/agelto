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

        // 1. Непартиционированная таблица сводных обзоров пакета закупки (S11 §3 табл. 9, 05.3).
        $connection->statement(<<<'SQL'
            CREATE TABLE intel_package_reviews (
                id UUID PRIMARY KEY,
                subject_kind_id SMALLINT NOT NULL,
                subject_id BIGINT NOT NULL,
                procurement_id BIGINT NOT NULL,
                lot_id BIGINT NULL,
                tenant_id INTEGER NULL,
                is_active BOOLEAN NOT NULL DEFAULT false,
                source_package_fingerprint CHAR(64) NOT NULL,
                rules_version TEXT NOT NULL DEFAULT 'reconcile/1',
                coverage JSONB NOT NULL DEFAULT '{}'::jsonb,
                conflicts_count INTEGER NOT NULL DEFAULT 0,
                summary_json JSONB NOT NULL DEFAULT '{}'::jsonb,
                demand_lines_storage SMALLINT NOT NULL,
                demand_lines_count INTEGER NOT NULL DEFAULT 0,
                demand_lines_jsonb JSONB NULL,
                payload_disk TEXT NULL,
                payload_ref TEXT NULL,
                payload_byte_offset BIGINT NULL,
                payload_byte_length INTEGER NULL,
                payload_sha256 CHAR(64) NOT NULL,
                payload_bytes INTEGER NOT NULL DEFAULT 0,
                observed_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                superseded_at TIMESTAMPTZ NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT intel_package_reviews_subject_kind_chk CHECK (subject_kind_id IN (1, 2, 3)),
                CONSTRAINT intel_package_reviews_demand_lines_storage_chk CHECK (demand_lines_storage IN (1, 2)),
                CONSTRAINT intel_package_reviews_demand_lines_count_chk CHECK (demand_lines_count >= 0),
                CONSTRAINT intel_package_reviews_conflicts_count_chk CHECK (conflicts_count >= 0),
                CONSTRAINT intel_package_reviews_payload_bytes_chk CHECK (payload_bytes >= 0),
                CONSTRAINT intel_package_reviews_fingerprint_chk CHECK (source_package_fingerprint ~ '^[0-9a-f]{64}$'),
                CONSTRAINT intel_package_reviews_payload_sha256_chk CHECK (payload_sha256 ~ '^[0-9a-f]{64}$'),
                CONSTRAINT intel_package_reviews_storage_payload_chk CHECK (
                    (demand_lines_storage = 1 AND demand_lines_jsonb IS NOT NULL AND payload_disk IS NULL AND payload_ref IS NULL)
                    OR (demand_lines_storage = 2 AND demand_lines_jsonb IS NULL AND payload_disk IS NOT NULL AND payload_ref IS NOT NULL)
                )
            )
            SQL);

        $connection->statement(<<<'SQL'
            ALTER TABLE intel_package_reviews
                ALTER COLUMN coverage SET COMPRESSION lz4,
                ALTER COLUMN summary_json SET COMPRESSION lz4,
                ALTER COLUMN demand_lines_jsonb SET COMPRESSION lz4
            SQL);

        $connection->statement(<<<'SQL'
            CREATE UNIQUE INDEX intel_package_reviews_active_subject_uniq
                ON intel_package_reviews (subject_kind_id, subject_id)
                WHERE is_active = true
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_package_reviews_procurement_active_idx
                ON intel_package_reviews (procurement_id, is_active)
                WHERE tenant_id IS NULL
            SQL);

        // 2. Непартиционированная таблица решений сверки связей и операторских overrides (S11 §3 табл. 10, 05.3).
        $connection->statement(<<<'SQL'
            CREATE TABLE intel_link_decisions (
                id UUID PRIMARY KEY,
                package_review_id UUID NOT NULL,
                procurement_id BIGINT NOT NULL,
                tenant_id INTEGER NULL,
                link_key TEXT NOT NULL,
                status TEXT NOT NULL,
                conflict_kind TEXT NULL,
                relation_id SMALLINT NOT NULL DEFAULT 1,
                left_evidence_ref JSONB NOT NULL,
                right_evidence_ref JSONB NULL,
                source_versions_hash CHAR(64) NOT NULL,
                rule_version TEXT NOT NULL DEFAULT 'reconcile/1',
                operator_override_status TEXT NULL,
                operator_override_by BIGINT NULL,
                operator_override_at TIMESTAMPTZ NULL,
                operator_override_versions_hash CHAR(64) NULL,
                override_is_stale BOOLEAN NOT NULL DEFAULT false,
                override_stale_reason TEXT NULL,
                question_text TEXT NULL,
                note TEXT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT intel_link_decisions_package_review_fk
                    FOREIGN KEY (package_review_id)
                    REFERENCES intel_package_reviews (id)
                    ON DELETE CASCADE,
                CONSTRAINT intel_link_decisions_review_link_key_uniq
                    UNIQUE (package_review_id, link_key),
                CONSTRAINT intel_link_decisions_status_chk
                    CHECK (status IN ('linked', 'conflict', 'unresolved', 'excluded_duplicate')),
                CONSTRAINT intel_link_decisions_override_status_chk
                    CHECK (
                        operator_override_status IS NULL
                        OR operator_override_status IN ('linked', 'conflict', 'unresolved', 'excluded_duplicate')
                    ),
                CONSTRAINT intel_link_decisions_relation_chk CHECK (relation_id BETWEEN 1 AND 7),
                CONSTRAINT intel_link_decisions_source_versions_hash_chk
                    CHECK (source_versions_hash ~ '^[0-9a-f]{64}$'),
                CONSTRAINT intel_link_decisions_override_versions_hash_chk
                    CHECK (
                        operator_override_versions_hash IS NULL
                        OR operator_override_versions_hash ~ '^[0-9a-f]{64}$'
                    )
            )
            SQL);

        $connection->statement(<<<'SQL'
            ALTER TABLE intel_link_decisions
                ALTER COLUMN left_evidence_ref SET COMPRESSION lz4,
                ALTER COLUMN right_evidence_ref SET COMPRESSION lz4
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_link_decisions_review_status_idx
                ON intel_link_decisions (package_review_id, status)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_link_decisions_proc_override_idx
                ON intel_link_decisions (procurement_id, link_key)
                WHERE operator_override_by IS NOT NULL AND tenant_id IS NULL
            SQL);
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        $connection->statement('DROP TABLE IF EXISTS intel_link_decisions');
        $connection->statement('DROP TABLE IF EXISTS intel_package_reviews');
    }
};
