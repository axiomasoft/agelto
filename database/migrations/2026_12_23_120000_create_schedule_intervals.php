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
            CREATE TABLE prc_schedule_intervals (
                document_version_id bigint NOT NULL REFERENCES prc_document_versions(id) ON DELETE CASCADE,
                ir_hash char(64) NOT NULL,
                recipe text NOT NULL,
                region_address text NOT NULL,
                source_address text NOT NULL,
                activity text NOT NULL,
                first_day integer NOT NULL CHECK (first_day >= 1),
                last_day integer NOT NULL CHECK (last_day >= first_day),
                days integer NOT NULL CHECK (days = last_day - first_day + 1),
                PRIMARY KEY (document_version_id, ir_hash, recipe, source_address)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE prc_schedule_intervals');
    }
};
