<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE llm_async_operations
    ADD COLUMN webhook_event_ids jsonb NOT NULL DEFAULT '[]'::jsonb;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE llm_async_operations
    DROP COLUMN IF EXISTS webhook_event_ids;
SQL);
    }
};
