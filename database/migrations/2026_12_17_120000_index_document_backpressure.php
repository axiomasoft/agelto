<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement("CREATE INDEX prc_documents_backpressure_idx ON prc_documents (status, current_version_id)
            WHERE status IN ('downloaded', 'prepared') AND removed_at IS NULL
              AND NOT failed_permanently AND deduplicated_by_document_id IS NULL");
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('DROP INDEX prc_documents_backpressure_idx');
    }
};
