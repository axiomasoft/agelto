<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE llm_async_operations
    ADD COLUMN IF NOT EXISTS webhook_event_ids jsonb NOT NULL DEFAULT '[]'::jsonb;
SQL);

        if (Schema::hasColumn('llm_async_operations', 'last_webhook_event_id')) {
            DB::unprepared(<<<'SQL'
UPDATE llm_async_operations
SET webhook_event_ids = CASE
    WHEN last_webhook_event_id IS NOT NULL THEN jsonb_build_array(lower(last_webhook_event_id::text))
    ELSE '[]'::jsonb
END
WHERE last_webhook_event_id IS NOT NULL;
SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE llm_async_operations
    DROP COLUMN IF EXISTS webhook_event_ids;
SQL);
    }
};
