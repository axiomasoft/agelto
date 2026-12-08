<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Удаляет неиспользуемую колонку `prc_ai_analyses.is_shadow` с пересозданием
 * частичных индексов и проверочного ограничения, ссылавшихся на неё.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE prc_ai_analyses DROP CONSTRAINT IF EXISTS prc_ai_analyses_screening_result_schema_check');

        foreach ([
            'prc_ai_analyses_active_version_step_unique',
            'prc_ai_analyses_active_screening_type_index',
            'prc_ai_analyses_active_screening_tags_gin_index',
            'prc_ai_analyses_active_screening_cardinality_index',
            'prc_ai_analyses_active_screening_disposition_index',
            'prc_ai_analyses_active_screening_reason_index',
            'prc_ai_analyses_active_screening_summary_search_index',
        ] as $index) {
            DB::statement("DROP INDEX IF EXISTS {$index}");
        }

        Schema::table('prc_ai_analyses', function (Blueprint $table): void {
            $table->dropColumn('is_shadow');
        });

        DB::statement(
            'CREATE UNIQUE INDEX prc_ai_analyses_active_version_step_unique '
            .'ON prc_ai_analyses (document_version_id, step) '
            .'WHERE superseded_at IS NULL',
        );

        DB::statement(
            'ALTER TABLE prc_ai_analyses ADD CONSTRAINT prc_ai_analyses_screening_result_schema_check '
            ."CHECK (step <> 'screening' OR status <> 'succeeded' OR superseded_at IS NOT NULL OR ("
            ."result IS NOT NULL AND COALESCE(result->>'schema_version' = '2', false) "
            ."AND COALESCE(jsonb_typeof(result->'screening') = 'object', false) "
            ."AND COALESCE(jsonb_typeof(result->'decision') = 'object', false)))",
        );

        DB::statement(
            'CREATE INDEX prc_ai_analyses_active_screening_type_index ON prc_ai_analyses (document_type) '
            ."WHERE step = 'screening' AND superseded_at IS NULL "
            ."AND result->>'schema_version' = '2'",
        );
        DB::statement(
            'CREATE INDEX prc_ai_analyses_active_screening_tags_gin_index ON prc_ai_analyses '
            ."USING GIN ((result #> '{screening,tags}')) "
            ."WHERE step = 'screening' AND superseded_at IS NULL "
            ."AND result->>'schema_version' = '2'",
        );

        foreach ([
            'cardinality' => "result->'screening'->>'estimate_cardinality'",
            'disposition' => "result->'decision'->>'disposition'",
            'reason' => "result->'decision'->>'reason'",
        ] as $name => $expression) {
            DB::statement(
                "CREATE INDEX prc_ai_analyses_active_screening_{$name}_index ON prc_ai_analyses (({$expression})) "
                ."WHERE step = 'screening' AND superseded_at IS NULL "
                ."AND result->>'schema_version' = '2'",
            );
        }

        DB::statement(
            'CREATE INDEX prc_ai_analyses_active_screening_summary_search_index ON prc_ai_analyses '
            ."USING GIN (to_tsvector('russian', coalesce(result #>> '{screening,summary}', ''))) "
            ."WHERE step = 'screening' AND superseded_at IS NULL "
            ."AND result->>'schema_version' = '2'",
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE prc_ai_analyses DROP CONSTRAINT IF EXISTS prc_ai_analyses_screening_result_schema_check');

        foreach ([
            'prc_ai_analyses_active_version_step_unique',
            'prc_ai_analyses_active_screening_type_index',
            'prc_ai_analyses_active_screening_tags_gin_index',
            'prc_ai_analyses_active_screening_cardinality_index',
            'prc_ai_analyses_active_screening_disposition_index',
            'prc_ai_analyses_active_screening_reason_index',
            'prc_ai_analyses_active_screening_summary_search_index',
        ] as $index) {
            DB::statement("DROP INDEX IF EXISTS {$index}");
        }

        Schema::table('prc_ai_analyses', function (Blueprint $table): void {
            $table->boolean('is_shadow')->default(false);
        });

        DB::statement(
            'CREATE UNIQUE INDEX prc_ai_analyses_active_version_step_unique '
            .'ON prc_ai_analyses (document_version_id, step) '
            .'WHERE superseded_at IS NULL AND is_shadow = false',
        );

        DB::statement(
            'ALTER TABLE prc_ai_analyses ADD CONSTRAINT prc_ai_analyses_screening_result_schema_check '
            ."CHECK (step <> 'screening' OR status <> 'succeeded' OR superseded_at IS NOT NULL OR is_shadow = true OR ("
            ."result IS NOT NULL AND COALESCE(result->>'schema_version' = '2', false) "
            ."AND COALESCE(jsonb_typeof(result->'screening') = 'object', false) "
            ."AND COALESCE(jsonb_typeof(result->'decision') = 'object', false)))",
        );

        DB::statement(
            'CREATE INDEX prc_ai_analyses_active_screening_type_index ON prc_ai_analyses (document_type) '
            ."WHERE step = 'screening' AND superseded_at IS NULL AND is_shadow = false "
            ."AND result->>'schema_version' = '2'",
        );
        DB::statement(
            'CREATE INDEX prc_ai_analyses_active_screening_tags_gin_index ON prc_ai_analyses '
            ."USING GIN ((result #> '{screening,tags}')) "
            ."WHERE step = 'screening' AND superseded_at IS NULL AND is_shadow = false "
            ."AND result->>'schema_version' = '2'",
        );

        foreach ([
            'cardinality' => "result->'screening'->>'estimate_cardinality'",
            'disposition' => "result->'decision'->>'disposition'",
            'reason' => "result->'decision'->>'reason'",
        ] as $name => $expression) {
            DB::statement(
                "CREATE INDEX prc_ai_analyses_active_screening_{$name}_index ON prc_ai_analyses (({$expression})) "
                ."WHERE step = 'screening' AND superseded_at IS NULL AND is_shadow = false "
                ."AND result->>'schema_version' = '2'",
            );
        }

        DB::statement(
            'CREATE INDEX prc_ai_analyses_active_screening_summary_search_index ON prc_ai_analyses '
            ."USING GIN (to_tsvector('russian', coalesce(result #>> '{screening,summary}', ''))) "
            ."WHERE step = 'screening' AND superseded_at IS NULL AND is_shadow = false "
            ."AND result->>'schema_version' = '2'",
        );
    }
};
