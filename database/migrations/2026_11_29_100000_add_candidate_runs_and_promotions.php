<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE prc_analysis_runs
    ADD COLUMN run_role text NOT NULL DEFAULT 'default',
    ADD COLUMN input_mode text NOT NULL DEFAULT 'windowed_structured',
    ADD COLUMN basis_run_id uuid NULL REFERENCES prc_analysis_runs(id);

ALTER TABLE prc_analysis_runs
    ADD CONSTRAINT prc_analysis_runs_role_check
        CHECK (run_role IN ('default', 'candidate')),
    ADD CONSTRAINT prc_analysis_runs_input_mode_check
        CHECK (input_mode IN ('windowed_structured', 'attached_document_dialogue'));

CREATE INDEX prc_analysis_runs_version_role_idx
    ON prc_analysis_runs (document_version_id, run_role, publication_status);

CREATE INDEX prc_analysis_runs_basis_idx
    ON prc_analysis_runs (basis_run_id)
    WHERE basis_run_id IS NOT NULL;

CREATE TABLE prc_analysis_promotions (
    id uuid PRIMARY KEY,
    document_version_id bigint NOT NULL REFERENCES prc_document_versions(id),
    selection_revision bigint NOT NULL CHECK (selection_revision >= 1),
    command_id uuid NOT NULL UNIQUE,
    from_run_id uuid NULL REFERENCES prc_analysis_runs(id),
    to_run_id uuid NOT NULL REFERENCES prc_analysis_runs(id),
    to_publication_digest bytea NOT NULL CHECK (octet_length(to_publication_digest) = 32),
    actor_id bigint NULL REFERENCES users(id) ON DELETE SET NULL,
    reason text NOT NULL CHECK (length(reason) > 0),
    occurred_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT prc_analysis_promotions_revision_unique UNIQUE (document_version_id, selection_revision),
    FOREIGN KEY (to_run_id, document_version_id) REFERENCES prc_analysis_runs(id, document_version_id)
);

CREATE INDEX prc_analysis_promotions_version_rev_idx
    ON prc_analysis_promotions (document_version_id, selection_revision DESC);

CREATE OR REPLACE FUNCTION prc_analysis_promotions_immutable_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Primary selection audit history is append-only' USING ERRCODE = '23514';
END $$;

CREATE TRIGGER prc_analysis_promotions_immutable
    BEFORE UPDATE OR DELETE ON prc_analysis_promotions
    FOR EACH ROW EXECUTE FUNCTION prc_analysis_promotions_immutable_guard();

ALTER TABLE prc_estimates DROP CONSTRAINT prc_estimates_provenance_schema,
    ADD CONSTRAINT prc_estimates_provenance_schema CHECK (analysis_provenance_schema_version IS NULL OR analysis_provenance_schema_version IN (1, 2));
ALTER TABLE prc_estimate_items DROP CONSTRAINT prc_estimate_items_provenance_schema,
    ADD CONSTRAINT prc_estimate_items_provenance_schema CHECK (analysis_provenance_schema_version IS NULL OR analysis_provenance_schema_version IN (1, 2));
ALTER TABLE prc_estimate_resources DROP CONSTRAINT prc_estimate_resources_provenance_schema,
    ADD CONSTRAINT prc_estimate_resources_provenance_schema CHECK (analysis_provenance_schema_version IS NULL OR analysis_provenance_schema_version IN (1, 2));
ALTER TABLE prc_estimate_sections DROP CONSTRAINT prc_estimate_sections_provenance_schema,
    ADD CONSTRAINT prc_estimate_sections_provenance_schema CHECK (analysis_provenance_schema_version IS NULL OR analysis_provenance_schema_version IN (1, 2));
ALTER TABLE prc_estimate_totals DROP CONSTRAINT prc_estimate_totals_provenance_schema,
    ADD CONSTRAINT prc_estimate_totals_provenance_schema CHECK (analysis_provenance_schema_version IS NULL OR analysis_provenance_schema_version IN (1, 2));
SQL);
    }

    public function down(): void
    {
        foreach (['prc_estimates', 'prc_estimate_items', 'prc_estimate_resources', 'prc_estimate_sections', 'prc_estimate_totals'] as $table) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_provenance_schema,
                ADD CONSTRAINT {$table}_provenance_schema CHECK (analysis_provenance_schema_version IS NULL OR analysis_provenance_schema_version = 1)");
        }
        DB::statement('DROP TABLE prc_analysis_promotions');
        DB::statement('DROP FUNCTION prc_analysis_promotions_immutable_guard()');
        DB::statement('ALTER TABLE prc_analysis_runs DROP COLUMN basis_run_id, DROP COLUMN input_mode, DROP COLUMN run_role');
    }
};
