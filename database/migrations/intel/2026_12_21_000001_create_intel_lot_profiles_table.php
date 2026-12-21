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

        $connection->statement(<<<'SQL'
            CREATE TABLE intel_lot_profiles (
                id UUID PRIMARY KEY,
                procurement_id BIGINT NOT NULL,
                lot_id BIGINT NULL,
                lot_external_key TEXT NOT NULL,
                binding_id SMALLINT NOT NULL,
                tenant_id INTEGER NULL,
                lot_number INTEGER NULL,
                title TEXT NULL,
                initial_price NUMERIC(20,2) NULL,
                currency CHAR(3) NULL,
                status TEXT NULL,
                okpd2_code TEXT NULL,
                primary_category_term_id INTEGER NULL,
                coverage JSONB NOT NULL DEFAULT '{}'::jsonb,
                summary_json JSONB NOT NULL DEFAULT '{}'::jsonb,
                input_signature_hash CHAR(64) NOT NULL,
                observed_at TIMESTAMPTZ NOT NULL,
                updated_at TIMESTAMPTZ NOT NULL,
                CONSTRAINT intel_lot_profiles_procurement_lot_key_unique UNIQUE (procurement_id, lot_external_key),
                CONSTRAINT intel_lot_profiles_binding_chk CHECK (binding_id IN (1, 2)),
                CONSTRAINT intel_lot_profiles_binding_lot_chk CHECK (
                    (binding_id = 1 AND lot_id IS NOT NULL)
                    OR (binding_id = 2 AND lot_id IS NULL)
                ),
                CONSTRAINT intel_lot_profiles_input_sig_chk CHECK (input_signature_hash ~ '^[0-9a-f]{64}$')
            )
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_lot_profiles_primary_category_procurement_idx
                ON intel_lot_profiles (primary_category_term_id, procurement_id)
                WHERE tenant_id IS NULL
            SQL);
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        $connection->statement('DROP TABLE IF EXISTS intel_lot_profiles');
    }
};
