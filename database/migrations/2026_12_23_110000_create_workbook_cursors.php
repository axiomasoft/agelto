<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::statement(<<<'SQL'
            CREATE TABLE prc_workbook_cursors (
                document_version_id bigint NOT NULL REFERENCES prc_document_versions(id) ON DELETE CASCADE,
                receipt_hash char(64) NOT NULL,
                consumer varchar(128) NOT NULL,
                next_block int NOT NULL CHECK(next_block BETWEEN 0 AND 4096),
                PRIMARY KEY (document_version_id, receipt_hash, consumer)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE prc_workbook_cursors');
    }
};
