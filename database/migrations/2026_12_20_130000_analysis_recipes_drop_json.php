<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Drops redundant prc_analysis_runs.recipe_json and transitional M1.2 sync trigger
 * after fail-closed verification that every run matches prc_analysis_recipes 1-to-1.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        // A missing recipe must be reported even if the referencing constraint is missing too.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                mismatch_run_id uuid;
            BEGIN
                SELECT r.id
                INTO mismatch_run_id
                FROM prc_analysis_runs r
                LEFT JOIN prc_analysis_recipes d ON d.recipe_hash = r.recipe_hash
                WHERE d.recipe_hash IS NULL
                   OR d.recipe_json IS DISTINCT FROM r.recipe_json
                LIMIT 1;

                IF mismatch_run_id IS NOT NULL THEN
                    RAISE EXCEPTION 'Cannot drop prc_analysis_runs.recipe_json: unbackfilled or mismatched recipe for run_id=%', mismatch_run_id
                        USING ERRCODE = '23514';
                END IF;
            END $$;
            SQL);

        // The ADD ... NOT VALID transaction has committed. New writes already enforce the FK.
        DB::statement(<<<'SQL'
            ALTER TABLE prc_analysis_runs
                VALIDATE CONSTRAINT prc_analysis_runs_recipe_hash_fkey
            SQL);

        // Only remove the insert bridge and redundant JSON after verifying every immutable recipe.
        // The rollback recreates both from the dictionary.
        DB::statement('DROP TRIGGER IF EXISTS prc_analysis_runs_sync_recipe_before_insert ON prc_analysis_runs');
        DB::statement("-- squawk-ignore ban-drop-function\nDROP FUNCTION IF EXISTS prc_analysis_runs_sync_recipe_before_insert_guard()");
        DB::statement("-- squawk-ignore ban-drop-column\nALTER TABLE prc_analysis_runs DROP COLUMN recipe_json");
    }

    public function down(): void
    {
        DB::transaction(static function (): void {
            DB::statement('ALTER TABLE prc_analysis_runs ADD COLUMN recipe_json jsonb NULL');
            DB::statement('ALTER TABLE prc_analysis_runs DISABLE TRIGGER prc_analysis_runs_immutable');

            DB::statement(<<<'SQL'
                UPDATE prc_analysis_runs r
                SET recipe_json = d.recipe_json
                FROM prc_analysis_recipes d
                WHERE d.recipe_hash = r.recipe_hash
                SQL);

            DB::statement('ALTER TABLE prc_analysis_runs ALTER COLUMN recipe_json SET NOT NULL');
            DB::statement('ALTER TABLE prc_analysis_runs ENABLE TRIGGER prc_analysis_runs_immutable');

            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prc_analysis_runs_sync_recipe_before_insert_guard() RETURNS trigger LANGUAGE plpgsql AS $$
                DECLARE
                    existing_json jsonb;
                BEGIN
                    IF NEW.recipe_hash IS NULL OR NEW.recipe_json IS NULL THEN
                        RETURN NEW;
                    END IF;

                    INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
                    VALUES (NEW.recipe_hash, NEW.recipe_json, clock_timestamp())
                    ON CONFLICT (recipe_hash) DO NOTHING;

                    SELECT recipe_json
                    INTO existing_json
                    FROM prc_analysis_recipes
                    WHERE recipe_hash = NEW.recipe_hash
                    FOR KEY SHARE;

                    IF existing_json IS DISTINCT FROM NEW.recipe_json THEN
                        RAISE EXCEPTION 'Analysis recipe hash conflict for recipe_hash=%', encode(NEW.recipe_hash, 'hex')
                            USING ERRCODE = '23514';
                    END IF;

                    RETURN NEW;
                END $$;

                CREATE TRIGGER prc_analysis_runs_sync_recipe_before_insert
                    BEFORE INSERT ON prc_analysis_runs
                    FOR EACH ROW EXECUTE FUNCTION prc_analysis_runs_sync_recipe_before_insert_guard();
                SQL);
        });
    }
};
