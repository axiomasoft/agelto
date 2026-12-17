<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->install(true);
    }

    public function down(): void
    {
        // Откат не должен оставлять незнакомые старому коду незавершённые планы.
        if (DB::table('prc_analysis_runs')->where('declared_coverage_schema_version', 3)->exists()) {
            throw new LogicException('Cannot remove v3 while sealed position plans exist.');
        }
        $this->install(false);
    }

    private function install(bool $positions): void
    {
        // После первого вызова разрешён только один переход estimates из null
        // в массив. Хеш и координаты источника защищены той же блокировкой.
        $versions = $positions ? '2,3' : '2';
        $sql = <<<'SQL'
            ALTER TABLE prc_analysis_runs DROP CONSTRAINT prc_analysis_runs_coverage_source;
            ALTER TABLE prc_analysis_runs ADD CONSTRAINT prc_analysis_runs_coverage_source CHECK (
                declared_coverage_schema_version NOT IN (__VERSIONS__) OR (
                    jsonb_typeof(declared_coverage->'source') IS NOT DISTINCT FROM 'object'
                    AND (jsonb_typeof(declared_coverage->'estimates') IS NOT DISTINCT FROM 'null'
                      OR jsonb_typeof(declared_coverage->'estimates') IS NOT DISTINCT FROM 'array')
                    __MANIFEST__
                )
            );
            CREATE OR REPLACE FUNCTION prc_analysis_immutable_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP='DELETE' THEN
                    RAISE EXCEPTION 'Analysis provenance is immutable' USING ERRCODE='23514';
                END IF;
                IF TG_TABLE_NAME='prc_analysis_runs' THEN
                    IF (to_jsonb(OLD)-ARRAY['generation','publication_status','publication_digest','declared_coverage','declared_coverage_schema_version','screening_result','screening_result_schema_version','screening_disposition','complexity_tier','analysis_track']) IS DISTINCT FROM (to_jsonb(NEW)-ARRAY['generation','publication_status','publication_digest','declared_coverage','declared_coverage_schema_version','screening_result','screening_result_schema_version','screening_disposition','complexity_tier','analysis_track']) THEN
                        RAISE EXCEPTION 'Analysis recipe is immutable' USING ERRCODE='23514';
                    END IF;
                    IF OLD.declared_coverage IS NOT NULL AND (OLD.declared_coverage,OLD.declared_coverage_schema_version) IS DISTINCT FROM (NEW.declared_coverage,NEW.declared_coverage_schema_version)
                        AND NOT (OLD.declared_coverage_schema_version IN (__VERSIONS__) AND NEW.declared_coverage_schema_version=OLD.declared_coverage_schema_version
                            AND (OLD.declared_coverage - 'estimates') IS NOT DISTINCT FROM (NEW.declared_coverage - 'estimates')
                            AND OLD.declared_coverage->'estimates' IS NOT DISTINCT FROM 'null'::jsonb
                            AND jsonb_typeof(NEW.declared_coverage->'estimates') IS NOT DISTINCT FROM 'array') THEN
                        RAISE EXCEPTION 'Declared source coverage is immutable' USING ERRCODE='23514';
                    END IF;
                    IF OLD.publication_digest IS NOT NULL AND (OLD.publication_status,OLD.publication_digest) IS DISTINCT FROM (NEW.publication_status,NEW.publication_digest) THEN
                        RAISE EXCEPTION 'Accepted publication is immutable' USING ERRCODE='23514';
                    END IF;
                    IF OLD.screening_result IS NOT NULL AND
                        (OLD.screening_result,OLD.screening_result_schema_version,OLD.screening_disposition) IS DISTINCT FROM
                        (NEW.screening_result,NEW.screening_result_schema_version,NEW.screening_disposition) THEN
                        RAISE EXCEPTION 'Accepted screening is immutable' USING ERRCODE='23514';
                    END IF;
                ELSIF TG_TABLE_NAME='prc_analysis_windows' THEN
                    IF (to_jsonb(OLD)-ARRAY['state','checkpoint_version']) IS DISTINCT FROM (to_jsonb(NEW)-ARRAY['state','checkpoint_version']) THEN
                        RAISE EXCEPTION 'Analysis input is immutable' USING ERRCODE='23514';
                    END IF;
                ELSE
                    IF OLD IS DISTINCT FROM NEW THEN
                        RAISE EXCEPTION 'Accepted chunk is immutable' USING ERRCODE='23514';
                    END IF;
                END IF;
                RETURN NEW;
            END $$;
            SQL;
        $manifest = $positions ? <<<'SQL'
            AND (declared_coverage_schema_version <> 3 OR (
                jsonb_typeof(declared_coverage#>'{source,position_manifest}') IS NOT DISTINCT FROM 'object'
                AND coalesce(declared_coverage#>>'{source,position_manifest_sha256}', '') ~ '^[0-9a-f]{64}$'
            ))
            SQL : '';
        DB::unprepared(str_replace(['__VERSIONS__', '__MANIFEST__'], [$versions, $manifest], $sql));
    }
};
