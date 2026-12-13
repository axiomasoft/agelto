<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE prc_document_representation_retirements (
                id bigint PRIMARY KEY,
                snapshot jsonb NOT NULL CHECK (jsonb_typeof(snapshot)='object' AND (snapshot->>'id')::bigint=id),
                retired_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );
            CREATE TRIGGER prc_retired_representations_immutable BEFORE UPDATE OR DELETE
                ON prc_document_representation_retirements FOR EACH ROW EXECUTE FUNCTION prc_document_immutable_guard();

            CREATE OR REPLACE FUNCTION prc_expirable_representations(days integer)
            RETURNS TABLE (id bigint, document_id bigint, version_id bigint, blob_id uuid, domain_id uuid)
            LANGUAGE sql STABLE AS $$
                SELECT old.id,d.id,v.id,b.id,b.storage_domain_id
                FROM prc_document_representations old
                JOIN prc_document_versions v ON v.id=old.document_version_id
                JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id
                    AND d.retention_pinned_at IS NULL AND d.removed_at IS NULL
                JOIN prc_analysis_runs a ON a.id=v.current_analysis_run_id AND a.id=v.published_analysis_run_id
                    AND a.document_version_id=v.id AND a.publication_status='published' AND a.run_role='default'
                JOIN prc_document_representations newer ON newer.id=a.representation_id
                    AND newer.document_version_id=v.id AND newer.kind=old.kind AND newer.range_key='complete'
                    AND newer.generated_at>old.generated_at AND newer.blob_id<>old.blob_id
                    AND newer.coverage_manifest->'complete'='true'::jsonb AND newer.coverage_manifest->'missing'='[]'::jsonb
                JOIN prc_document_blobs live ON live.id=newer.blob_id AND live.deletion_marked_at IS NULL
                    AND live.content_hash=newer.content_hash AND live.size_bytes=newer.size_bytes AND live.size_bytes>0
                JOIN prc_document_blobs b ON b.id=old.blob_id AND b.deletion_marked_at IS NULL
                    AND b.disk=old.disk AND b.object_key=old.storage_path AND old.content_hash=b.content_hash
                JOIN prc_storage_reservations s ON s.id=b.id AND s.status='transferred'
                    AND s.domain_id=b.storage_domain_id AND s.disk=b.disk AND s.object_key=b.object_key AND s.repair_attempt_id IS NULL
                WHERE days BETWEEN 1 AND 36500 AND old.range_key='complete' AND old.kind IN ('text','text_grid','pdf_ocr','structured_xml')
                    AND old.generated_at < statement_timestamp() - make_interval(days => days)
                    AND (SELECT max(e.created_at) FROM prc_estimates e WHERE e.analysis_run_id=a.id AND e.document_version_id=v.id)
                        < statement_timestamp() - make_interval(days => days)
                    AND NOT EXISTS (SELECT FROM prc_process_work w WHERE w.analysis_run_id=a.id AND w.stage='publication'
                        AND w.updated_at>=statement_timestamp()-make_interval(days => days))
                    AND NOT EXISTS (SELECT FROM prc_analysis_runs h WHERE h.representation_id=old.id
                        OR (h.document_version_id=v.id AND h.run_role='candidate'))
                    AND NOT EXISTS (SELECT FROM prc_document_versions other WHERE other.blob_id=b.id)
                    AND NOT EXISTS (SELECT FROM prc_document_representations r WHERE (r.blob_id=b.id AND r.id<>old.id)
                        OR r.meta->>'reused_from_representation_id'=old.id::text)
                    AND old.meta->>'reused_from_representation_id' IS NULL
                    AND NOT EXISTS (SELECT FROM prc_ai_fixtures f WHERE f.document_id=d.id
                        OR f.sha256 IN (encode(v.content_hash,'hex'),encode(b.content_hash,'hex'))
                        OR (f.disk=b.disk AND f.storage_path=b.object_key))
                    AND NOT EXISTS (SELECT FROM prc_estimates e WHERE e.raw_result_disk=b.disk AND e.raw_result_ref=b.object_key)
                    AND NOT EXISTS (SELECT FROM prc_process_work w WHERE w.state NOT IN ('succeeded','cancelled','superseded','failed_item')
                        AND (w.document_id=d.id OR w.document_version_id=v.id OR w.analysis_run_id=a.id
                            OR w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id=a.id)))
            $$;

            CREATE OR REPLACE FUNCTION prc_archive_expired_representation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF current_setting('agelto.retire_representation',true) IS DISTINCT FROM OLD.id::text
                    OR NOT EXISTS (SELECT FROM prc_expirable_representations(
                        nullif(current_setting('agelto.representation_days',true),'')::int) r WHERE r.id=OLD.id)
                THEN
                    RAISE EXCEPTION 'Canonical document artifact is immutable' USING ERRCODE='23514';
                END IF;
                INSERT INTO prc_document_representation_retirements(id,snapshot) VALUES (OLD.id,to_jsonb(OLD));
                RETURN OLD;
            END $$;
            CREATE OR REPLACE TRIGGER prc_representations_immutable BEFORE UPDATE ON prc_document_representations
                FOR EACH ROW EXECUTE FUNCTION prc_document_immutable_guard();
            CREATE TRIGGER prc_representations_expiry BEFORE DELETE ON prc_document_representations
                FOR EACH ROW EXECUTE FUNCTION prc_archive_expired_representation();
            SQL);
    }

    public function down(): void
    {
        DB::transaction(static function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE prc_document_representation_retirements IN ACCESS EXCLUSIVE MODE');

            if (DB::table('prc_document_representation_retirements')->exists()) {
                throw new LogicException('Нельзя удалить историю ранее освобождённых представлений.');
            }

            DB::unprepared(<<<'SQL'
                DROP TRIGGER prc_representations_expiry ON prc_document_representations;
                CREATE OR REPLACE TRIGGER prc_representations_immutable BEFORE UPDATE OR DELETE ON prc_document_representations
                    FOR EACH ROW EXECUTE FUNCTION prc_document_immutable_guard();
                DROP FUNCTION prc_archive_expired_representation();
                DROP FUNCTION prc_expirable_representations(integer);
                DROP TABLE prc_document_representation_retirements;
                SQL);
        });
    }
};
