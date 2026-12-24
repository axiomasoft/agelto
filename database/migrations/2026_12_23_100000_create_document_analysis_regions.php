<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::unprepared(<<<'SQL'
            CREATE TABLE prc_analysis_regions (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                document_version_id bigint NOT NULL REFERENCES prc_document_versions(id),
                prepared_hash text NOT NULL CHECK(prepared_hash ~ '^[0-9a-f]{64}$'),
                ir_hash text NOT NULL CHECK(ir_hash ~ '^[0-9a-f]{64}$'),
                planner text NOT NULL,
                analyzer text NOT NULL,
                addresses jsonb NOT NULL CHECK(jsonb_array_length(addresses)>0),
                evidence text NOT NULL,
                input_hash text NOT NULL CHECK(input_hash ~ '^[0-9a-f]{64}$'),
                input_bytes int NOT NULL CHECK(input_bytes > 0),
                UNIQUE(document_version_id, prepared_hash, ir_hash, planner, analyzer, input_hash),
                UNIQUE(id, document_version_id)
            );
            CREATE TABLE prc_region_runs (
                region_id bigint NOT NULL,
                document_version_id bigint NOT NULL,
                parent_run_id uuid NOT NULL,
                analysis_run_id uuid,
                reason text,
                PRIMARY KEY(parent_run_id, region_id),
                FOREIGN KEY(region_id,document_version_id) REFERENCES prc_analysis_regions(id,document_version_id),
                FOREIGN KEY(parent_run_id,document_version_id) REFERENCES prc_analysis_runs(id,document_version_id),
                FOREIGN KEY(analysis_run_id,document_version_id) REFERENCES prc_analysis_runs(id,document_version_id),
                CHECK ((analysis_run_id IS NULL) = (reason IS NOT NULL))
            );
            CREATE INDEX prc_region_runs_region ON prc_region_runs(region_id);
            CREATE INDEX prc_region_runs_run ON prc_region_runs(analysis_run_id);
            CREATE UNIQUE INDEX prc_region_runs_child ON prc_region_runs(analysis_run_id) WHERE analysis_run_id <> parent_run_id;
            SQL);
        foreach (['prc_technical_requirements', 'prc_contract_terms'] as $table) {
            DB::statement("CREATE TABLE $table (
                analysis_run_id uuid NOT NULL REFERENCES prc_analysis_runs(id),
                ordinal int NOT NULL CHECK(ordinal>=0),
                fact_kind text NOT NULL,
                source_address text NOT NULL CHECK(source_address<>''),
                fact jsonb NOT NULL,
                PRIMARY KEY(analysis_run_id,ordinal)
            )");
        }
    }

    public function down(): void
    {
        foreach (['prc_analysis_regions', 'prc_technical_requirements', 'prc_contract_terms'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Откат приведёт к потере областей или фактов.');
            }
        }
        DB::statement('DROP TABLE prc_region_runs, prc_analysis_regions, prc_technical_requirements, prc_contract_terms');
    }
};
