<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");
        foreach (['prc_workbook_amount_checks', 'prc_workbook_formula_checks'] as $table) {
            DB::statement(<<<SQL
                CREATE TABLE $table (
                    document_version_id bigint NOT NULL,
                    receipt_hash char(64) NOT NULL,
                    consumer varchar(128) NOT NULL,
                    ordinal int NOT NULL CHECK (ordinal BETWEEN 0 AND 4095),
                    source_sheet int NOT NULL CHECK (source_sheet BETWEEN 1 AND 1024),
                    first_cell varchar(10) NOT NULL,
                    last_cell varchar(10) NOT NULL,
                    checked int NOT NULL CHECK (checked BETWEEN 0 AND 2048),
                    issues int NOT NULL CHECK (issues BETWEEN 0 AND checked),
                    sealed text NOT NULL CHECK (octet_length(sealed) BETWEEN 1 AND 2097152),
                    PRIMARY KEY (document_version_id, receipt_hash, consumer, ordinal),
                    FOREIGN KEY (document_version_id, receipt_hash, consumer)
                        REFERENCES prc_workbook_cursors(document_version_id, receipt_hash, consumer) ON DELETE CASCADE
                )
                SQL);
        }
        foreach (['prc_specification_observations', 'prc_vor_observations', 'prc_requirement_observations'] as $table) {
            DB::statement(<<<SQL
                CREATE TABLE $table (
                    document_version_id bigint NOT NULL REFERENCES prc_document_versions(id) ON DELETE CASCADE,
                    ir_hash char(64) NOT NULL,
                    recipe varchar(80) NOT NULL,
                    source_address varchar(96) NOT NULL,
                    ordinal int NOT NULL CHECK (ordinal BETWEEN 0 AND 4095),
                    sealed text NOT NULL CHECK (octet_length(sealed) BETWEEN 1 AND 65536),
                    PRIMARY KEY (document_version_id, ir_hash, recipe, ordinal),
                    UNIQUE (document_version_id, ir_hash, recipe, source_address)
                )
                SQL);
        }
    }

    public function down(): void
    {
        DB::statement('DROP TABLE prc_specification_observations, prc_vor_observations, prc_requirement_observations');
        DB::statement('DROP TABLE prc_workbook_amount_checks, prc_workbook_formula_checks');
    }
};
