<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'intel';

    public function up(): void
    {
        DB::connection('intel')->unprepared(<<<'SQL'
            CREATE TABLE intel_workbook_staging (
                content_sha256 char(64) NOT NULL REFERENCES intel_document_ir(content_sha256) ON DELETE CASCADE,
                stream text NOT NULL CHECK (stream IN ('cells','xml','directory','sheet','member')),
                ordinal integer NOT NULL CHECK (ordinal BETWEEN 0 AND 4095),
                ciphertext text NOT NULL CHECK (octet_length(ciphertext) BETWEEN 1 AND 1048576),
                PRIMARY KEY (content_sha256,stream,ordinal)
            );
            CREATE OR REPLACE FUNCTION redact_workbook_staging() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                DELETE FROM intel_workbook_staging WHERE content_sha256 = NEW.content_sha256;
                RETURN NEW;
            END
            $$;
            CREATE TRIGGER redact_workbook_staging AFTER UPDATE OF redacted_at ON intel_document_ir
                FOR EACH ROW WHEN (NEW.redacted_at IS NOT NULL) EXECUTE FUNCTION redact_workbook_staging();
            SQL);
    }

    public function down(): void
    {
        DB::connection('intel')->unprepared(<<<'SQL'
            DROP TRIGGER redact_workbook_staging ON intel_document_ir;
            DROP FUNCTION redact_workbook_staging();
            DROP TABLE intel_workbook_staging;
            SQL);
    }
};
