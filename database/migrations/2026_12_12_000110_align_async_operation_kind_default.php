<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = true;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

DO $$
BEGIN
    IF to_regclass('llm_async_operations') IS NOT NULL THEN
        ALTER TABLE llm_async_operations
            ALTER COLUMN operation_kind SET DEFAULT 'async_job';
    END IF;
END $$;
SQL);
    }

    public function down(): void
    {
        // Idempotent default alignment with controllm v1.1.0 neutral schema.
    }
};
