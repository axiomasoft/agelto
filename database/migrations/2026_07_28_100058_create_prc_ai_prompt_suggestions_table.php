<?php

declare(strict_types=1);

use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Ai\PromptSuggestion;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ведущие nullable FK `analysis_id`, `fixture_id`, `eval_run_id`, `decided_by`
 * индексированы для обратных связей. При создании схемы используются обычные индексы
 * без `CONCURRENTLY`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->text('kind');
            $table->text('status')->default('pending');

            $table->foreignId('analysis_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Analysis)->getTable())
                ->nullOnDelete();

            $table->foreignId('fixture_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Fixture)->getTable())
                ->nullOnDelete();

            $table->foreignId('eval_run_id')
                ->nullable()
                ->index()
                ->constrained(table: (new EvalRun)->getTable())
                ->nullOnDelete();

            // Canonical physical call FK is attached after the ledger exists.
            $table->uuid('llm_call_id')->nullable()->index();

            $table->text('prompt_key')->nullable()->comment('для correction_hint пусто');
            $table->text('prompt_step')->nullable()->comment('для correction_hint пусто');
            $table->integer('base_version')->nullable()->comment('версия, поверх которой предложен патч');
            $table->text('proposed_content')->nullable()->comment('полный текст нового тела промта — для prompt_patch');
            $table->text('hint')->nullable()->comment('переформулировка для correction_hint');
            $table->text('rationale')->comment('чем критик обосновал предложение');
            $table->jsonb('evidence')->default('[]')->comment('выжимка diff: адреса расхождений');

            $table->foreignId('decided_by')
                ->nullable()
                ->index()
                ->constrained(table: (new User)->getTable())
                ->nullOnDelete();

            $table->timestampTz('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->integer('applied_version')->nullable();
            $table->timestampTz('reverted_at')->nullable();

            $table->timestamps();

            $table->index('status');
            $table->index('prompt_key');
        });

        DB::statement("ALTER TABLE {$this->table()}
            ADD COLUMN document_type prc_ai_document_scope NOT NULL,
            ADD COLUMN analysis_step prc_ai_analysis_step NULL");
        DB::statement("COMMENT ON COLUMN {$this->table()}.document_type IS 'предмет предложения (D21): значение AiDocumentType либо сентинел any (кросс-документный промт), заполняется для ВСЕХ форм kind'");
        DB::statement("COMMENT ON COLUMN {$this->table()}.analysis_step IS 'стадия AnalysisStep, к которой относится предложение (D21); NULL — предложение не привязано к одной стадии (патч кросс-стадийного промта global)'");

    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new PromptSuggestion)->getTable();
    }
};
