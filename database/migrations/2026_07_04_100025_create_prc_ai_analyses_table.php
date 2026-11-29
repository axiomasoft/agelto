<?php

declare(strict_types=1);

use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Связи анализа с версией документа и прогоном сохраняют `NO ACTION`.
 * Выражения по `result.branch_reason` и `result.needs_review` индексированы для
 * `pipeline:stuck-check` и `PipelineStatus`, чтобы не распаковывать TOAST всех строк.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->foreignId('document_version_id')
                ->index()
                ->constrained(table: (new DocumentVersion)->getTable())
                ->onDelete('NO ACTION');

            // Canonical run FK is attached after its baseline table exists.
            $table->uuid('analysis_run_id')->nullable()->index();

            $table->jsonb('result')->nullable();
            $table->text('provider')->nullable();
            $table->text('model')->nullable();

            // Слепок расхода вызова — заполняется, здесь только схема.
            $table->integer('prompt_tokens')->nullable();
            $table->integer('completion_tokens')->nullable();
            $table->integer('cached_tokens')->nullable();
            $table->integer('total_tokens')->nullable();
            $table->bigInteger('cost_micros')->nullable();

            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();

            // Обратная связь оператора сохраняется отдельно от результата анализа.
            $table->text('review_status')->default('unreviewed')->comment('unreviewed/approved/rejected');
            $table->foreignId('reviewed_by')
                ->nullable()
                ->index()
                ->constrained(table: (new User)->getTable())
                ->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('operator_comment')->nullable();

            $table->foreignId('parent_analysis_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Analysis)->getTable())
                ->nullOnDelete();
            $table->timestampTz('superseded_at')->nullable();
            $table->boolean('is_shadow')->default(false)->comment('D24 — теневой прогон, вне активного unique');

            $table->timestamps();
        });

        DB::statement("ALTER TABLE {$this->table()}
            ADD COLUMN document_type prc_ai_document_type NULL,
            ADD COLUMN step prc_ai_analysis_step NOT NULL,
            ADD COLUMN status prc_ai_result_status NOT NULL");
        DB::statement("COMMENT ON COLUMN {$this->table()}.document_type IS 'вердикт скрининга; значения — AiDocumentType'");
        DB::statement("COMMENT ON COLUMN {$this->table()}.step IS 'screening/extraction'");
        DB::statement("COMMENT ON COLUMN {$this->table()}.status IS 'Accepted result metadata; execution authority is prc_process_work.'");

        // Partial unique: один АКТИВНЫЙ боевой анализ на версию+шаг — история перепрогонов
        // (superseded_at) и теневые прогоны (is_shadow) вне ограничения.
        DB::statement(
            'CREATE UNIQUE INDEX prc_ai_analyses_active_version_step_unique '
            .'ON prc_ai_analyses (document_version_id, step) '
            .'WHERE superseded_at IS NULL AND is_shadow = false',
        );

        DB::statement(
            "CREATE INDEX {$this->table()}_result_branch_reason_index "
            ."ON {$this->table()} ((result->>'branch_reason'))",
        );
        DB::statement(
            "CREATE INDEX {$this->table()}_result_needs_review_index "
            ."ON {$this->table()} (((result->>'needs_review')::boolean))",
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prc_ai_accepted_result_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP='DELETE' THEN
                    RAISE EXCEPTION 'Accepted analysis result is immutable' USING ERRCODE='23514';
                END IF;
                IF (to_jsonb(OLD)-ARRAY['review_status','reviewed_by','reviewed_at','operator_comment','superseded_at','updated_at']) IS DISTINCT FROM
                   (to_jsonb(NEW)-ARRAY['review_status','reviewed_by','reviewed_at','operator_comment','superseded_at','updated_at']) OR
                   (OLD.superseded_at IS NOT NULL AND OLD.superseded_at IS DISTINCT FROM NEW.superseded_at) THEN
                    RAISE EXCEPTION 'Accepted analysis result is immutable' USING ERRCODE='23514';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER prc_ai_accepted_result_immutable BEFORE UPDATE OR DELETE ON prc_ai_analyses
                FOR EACH ROW EXECUTE FUNCTION prc_ai_accepted_result_guard();
            SQL);

        DB::statement(
            "ALTER TABLE {$this->table()} ADD CONSTRAINT prc_ai_analyses_screening_result_schema_check "
            ."CHECK (step <> 'screening' OR status <> 'succeeded' OR superseded_at IS NOT NULL OR is_shadow = true OR ("
            ."result IS NOT NULL AND COALESCE(result->>'schema_version' = '2', false) "
            ."AND COALESCE(jsonb_typeof(result->'screening') = 'object', false) "
            ."AND COALESCE(jsonb_typeof(result->'decision') = 'object', false)))",
        );

        DB::statement(
            "CREATE INDEX prc_ai_analyses_active_screening_type_index ON {$this->table()} (document_type) "
            ."WHERE step = 'screening' AND superseded_at IS NULL AND is_shadow = false "
            ."AND result->>'schema_version' = '2'",
        );
        DB::statement(
            "CREATE INDEX prc_ai_analyses_active_screening_tags_gin_index ON {$this->table()} "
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
                "CREATE INDEX prc_ai_analyses_active_screening_{$name}_index ON {$this->table()} (({$expression})) "
                ."WHERE step = 'screening' AND superseded_at IS NULL AND is_shadow = false "
                ."AND result->>'schema_version' = '2'",
            );
        }

        DB::statement(
            "CREATE INDEX prc_ai_analyses_active_screening_summary_search_index ON {$this->table()} "
            ."USING GIN (to_tsvector('russian', coalesce(result #>> '{screening,summary}', ''))) "
            ."WHERE step = 'screening' AND superseded_at IS NULL AND is_shadow = false "
            ."AND result->>'schema_version' = '2'",
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS prc_ai_analyses_active_version_step_unique');
        Schema::dropIfExists($this->table());
        DB::statement('DROP FUNCTION IF EXISTS prc_ai_accepted_result_guard()');
    }

    private function table(): string
    {
        return (new Analysis)->getTable();
    }
};
