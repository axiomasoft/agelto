<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Immutable dictionary of canonical analysis recipes keyed by SHA-256 recipe_hash,
 * backfilled 1-to-1 from existing prc_analysis_runs.recipe_hash without dropping recipe_json.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE prc_analysis_recipes (
                recipe_hash bytea PRIMARY KEY CHECK (octet_length(recipe_hash) = 32),
                recipe_json jsonb NOT NULL CHECK (jsonb_typeof(recipe_json) = 'object'),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prc_analysis_recipes_immutable_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Analysis recipes dictionary is immutable' USING ERRCODE = '23514';
            END $$;

            CREATE TRIGGER prc_analysis_recipes_immutable
                BEFORE UPDATE OR DELETE ON prc_analysis_recipes
                FOR EACH ROW EXECUTE FUNCTION prc_analysis_recipes_immutable_guard();
            SQL);

        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                conflict_hex text;
            BEGIN
                SELECT encode(recipe_hash, 'hex')
                INTO conflict_hex
                FROM prc_analysis_runs
                GROUP BY recipe_hash
                HAVING count(DISTINCT recipe_json) > 1
                LIMIT 1;

                IF conflict_hex IS NOT NULL THEN
                    RAISE EXCEPTION 'Analysis recipe hash collision detected during backfill for recipe_hash=%', conflict_hex
                        USING ERRCODE = '23514';
                END IF;
            END $$;
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
            SELECT DISTINCT ON (recipe_hash) recipe_hash, recipe_json, clock_timestamp()
            FROM prc_analysis_runs
            ORDER BY recipe_hash, id
            ON CONFLICT (recipe_hash) DO NOTHING
            SQL);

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

        DB::statement(<<<'SQL'
            ALTER TABLE prc_analysis_runs
                ADD CONSTRAINT prc_analysis_runs_recipe_hash_fkey
                FOREIGN KEY (recipe_hash) REFERENCES prc_analysis_recipes (recipe_hash)
                NOT VALID
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE prc_analysis_runs
                VALIDATE CONSTRAINT prc_analysis_runs_recipe_hash_fkey
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS prc_analysis_runs_sync_recipe_before_insert ON prc_analysis_runs');
        DB::statement('DROP FUNCTION IF EXISTS prc_analysis_runs_sync_recipe_before_insert_guard()');
        DB::statement('ALTER TABLE prc_analysis_runs DROP CONSTRAINT IF EXISTS prc_analysis_runs_recipe_hash_fkey');
        DB::statement('DROP TRIGGER IF EXISTS prc_analysis_recipes_immutable ON prc_analysis_recipes');
        DB::statement('DROP TABLE IF EXISTS prc_analysis_recipes');
        DB::statement('DROP FUNCTION IF EXISTS prc_analysis_recipes_immutable_guard()');
    }
};
