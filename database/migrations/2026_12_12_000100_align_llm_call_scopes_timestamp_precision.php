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
SET LOCAL statement_timeout = '15min';

DO $$
BEGIN
    IF to_regclass('llm_call_scopes') IS NOT NULL
       AND EXISTS (
           SELECT 1
           FROM information_schema.columns
           WHERE table_schema = current_schema()
             AND table_name = 'llm_call_scopes'
             AND column_name IN ('expires_at', 'created_at', 'updated_at')
             AND datetime_precision IS DISTINCT FROM 6
       ) THEN
        ALTER TABLE llm_call_scopes
            ALTER COLUMN expires_at TYPE timestamptz(6),
            ALTER COLUMN created_at TYPE timestamptz(6),
            ALTER COLUMN updated_at TYPE timestamptz(6);
    END IF;
END $$;
SQL);
    }

    public function down(): void
    {
        // Idempotent precision alignment; reverting timestamp(6) to timestamp(0) would truncate sub-second precision.
    }
};
