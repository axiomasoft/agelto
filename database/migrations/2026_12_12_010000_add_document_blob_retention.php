<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('ALTER TABLE prc_documents ADD COLUMN retention_pinned_at timestamptz');
        DB::statement('ALTER TABLE prc_document_blobs ADD COLUMN evicted_at timestamptz,
            ADD CONSTRAINT prc_document_blobs_eviction_mark CHECK (evicted_at IS NULL OR deletion_marked_at IS NOT NULL)');
        DB::statement('ALTER TABLE prc_storage_reservations ADD COLUMN repair_deletion_generation bigint CHECK (repair_deletion_generation >= 0)');
        DB::statement('CREATE INDEX prc_versions_blob_idx ON prc_document_versions (blob_id) WHERE blob_id IS NOT NULL');
        DB::statement('CREATE INDEX prc_repr_blob_idx ON prc_document_representations (blob_id) WHERE blob_id IS NOT NULL');
        DB::statement("CREATE INDEX prc_retention_intents_idx ON prc_operation_intents (subject_kind,subject_id,state) WHERE stage IN ('download','screening')");
        DB::statement("CREATE INDEX prc_retention_manual_idx ON prc_process_runs ((split_part(trigger_key,':',2)))
            WHERE trigger_key LIKE 'document-analysis:%' AND discovery_outcome='collecting' AND cancel_requested_at IS NULL");
        DB::statement('CREATE INDEX prc_retention_tasks_idx ON prc_browsehub_task_links (document_id) WHERE is_active');
        DB::statement('CREATE INDEX prc_retention_links_idx ON prc_procurement_documents (document_id)');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('LOCK TABLE prc_documents, prc_document_blobs, prc_storage_reservations IN ACCESS EXCLUSIVE MODE');
        if (DB::table('prc_document_blobs')->whereNotNull('deletion_marked_at')->exists()
            || DB::table('prc_documents')->whereNotNull('retention_pinned_at')->exists()
            || DB::table('prc_storage_reservations')->whereNotNull('repair_deletion_generation')->exists()) {
            throw new LogicException('Cannot remove active retention or repair state.');
        }
        foreach (['prc_retention_tasks_idx', 'prc_retention_manual_idx', 'prc_retention_links_idx', 'prc_retention_intents_idx', 'prc_repr_blob_idx', 'prc_versions_blob_idx'] as $index) {
            DB::statement("DROP INDEX {$index}");
        }
        DB::statement('ALTER TABLE prc_storage_reservations DROP COLUMN repair_deletion_generation');
        DB::statement('ALTER TABLE prc_document_blobs DROP COLUMN evicted_at');
        DB::statement('ALTER TABLE prc_documents DROP COLUMN retention_pinned_at');
    }
};
