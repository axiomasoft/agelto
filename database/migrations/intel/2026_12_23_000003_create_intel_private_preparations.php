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
            CREATE TABLE intel_private_preparations (
                content_sha256 char(64) NOT NULL REFERENCES intel_document_ir(content_sha256) ON DELETE CASCADE,
                ordinal smallint NOT NULL CHECK (ordinal BETWEEN 0 AND 31),
                ciphertext text NOT NULL CHECK (octet_length(ciphertext) BETWEEN 1 AND 1048576),
                PRIMARY KEY (content_sha256, ordinal)
            );
            CREATE OR REPLACE FUNCTION redact_private_preparations() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                DELETE FROM intel_private_preparations WHERE content_sha256 = NEW.content_sha256;
                RETURN NEW;
            END
            $$;
            CREATE TRIGGER redact_preparation AFTER UPDATE OF redacted_at ON intel_document_ir
                FOR EACH ROW WHEN (NEW.redacted_at IS NOT NULL) EXECUTE FUNCTION redact_private_preparations();
            SQL);
    }

    public function down(): void
    {
        DB::connection('intel')->unprepared(<<<'SQL'
            DROP TRIGGER redact_preparation ON intel_document_ir;
            DROP FUNCTION redact_private_preparations();
            DROP TABLE intel_private_preparations;
            SQL);
    }
};
