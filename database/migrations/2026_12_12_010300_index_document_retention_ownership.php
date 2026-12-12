<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('CREATE INDEX prc_work_intent_retention_idx ON prc_process_work (intent_id) WHERE intent_id IS NOT NULL');
        DB::statement("CREATE INDEX prc_repr_reuse_retention_idx ON prc_document_representations ((meta->>'reused_from_representation_id'))
            WHERE meta->>'reused_from_representation_id' IS NOT NULL");
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('DROP INDEX prc_repr_reuse_retention_idx');
        DB::statement('DROP INDEX prc_work_intent_retention_idx');
    }
};
