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

        $connection->statement(<<<'SQL'
            CREATE TABLE intel_package_membership_events (
                epoch_month DATE NOT NULL,
                id BIGSERIAL,
                subject_kind_id SMALLINT NOT NULL,
                subject_id BIGINT NOT NULL,
                tenant_id INTEGER NULL,
                document_id BIGINT NOT NULL,
                document_version_id BIGINT NULL,
                event_kind_id SMALLINT NOT NULL,
                content_hash CHAR(64) NULL,
                source_revision_ref TEXT NULL,
                observed_at TIMESTAMPTZ NOT NULL,
                PRIMARY KEY (epoch_month, id),
                CONSTRAINT intel_pkg_membership_subject_kind_chk CHECK (subject_kind_id IN (1, 2, 3)),
                CONSTRAINT intel_pkg_membership_event_kind_chk CHECK (event_kind_id IN (1, 2, 3, 4)),
                CONSTRAINT intel_pkg_membership_content_hash_chk CHECK (content_hash IS NULL OR content_hash ~ '^[0-9a-f]{64}$')
            ) PARTITION BY RANGE (epoch_month)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_pkg_membership_subject_observed_idx
                ON intel_package_membership_events (epoch_month, subject_kind_id, subject_id, observed_at)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_pkg_membership_document_observed_idx
                ON intel_package_membership_events (epoch_month, document_id, observed_at)
            SQL);

        $baseMonth = CarbonImmutable::now('UTC')->startOfMonth();
        for ($offset = -1; $offset <= 3; $offset++) {
            $from = $baseMonth->addMonthsNoOverflow($offset);
            $to = $from->addMonthsNoOverflow(1);
            $partition = sprintf('intel_package_membership_events_%s', $from->format('Y_m'));
            $fromLiteral = $from->format('Y-m-d');
            $toLiteral = $to->format('Y-m-d');

            $connection->statement(
                "CREATE TABLE IF NOT EXISTS {$partition} PARTITION OF intel_package_membership_events FOR VALUES FROM ('{$fromLiteral}') TO ('{$toLiteral}')"
            );
        }
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        $connection->statement('DROP TABLE IF EXISTS intel_package_membership_events');
    }
};
