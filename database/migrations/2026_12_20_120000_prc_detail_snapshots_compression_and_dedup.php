<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '1s'");
        DB::statement(<<<'SQL'
            ALTER TABLE prc_detail_snapshots
                ADD COLUMN payload_hash bytea NULL CHECK (payload_hash IS NULL OR octet_length(payload_hash) = 32),
                ALTER COLUMN result_ref SET COMPRESSION lz4
            SQL);
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '1s'");
        DB::statement(<<<'SQL'
            ALTER TABLE prc_detail_snapshots
                ALTER COLUMN result_ref SET COMPRESSION default,
                DROP COLUMN IF EXISTS payload_hash
            SQL);
    }
};
