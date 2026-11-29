<?php

declare(strict_types=1);

use App\Models\Procurement\Ai\EvalRun;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            $table->text('dataset_version');
            $table->text('provider');
            $table->text('model');
            $table->jsonb('prompt_version_set')->nullable();
            $table->jsonb('metrics')->nullable()->comment('precision/recall/F1, row_coverage');
            $table->text('ci_status')->comment('pass/fail');

            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();

            $table->timestamps();
        });

        DB::statement("ALTER TABLE {$this->table()}
            ADD COLUMN document_type prc_ai_document_scope NOT NULL,
            ADD COLUMN task prc_ai_analysis_step NOT NULL");
        DB::statement("COMMENT ON COLUMN {$this->table()}.document_type IS 'тип разбираемого документа в этом прогоне, либо сентинел any для кросс-документного прогона скрининга — значения AiDocumentType'");
        DB::statement("COMMENT ON COLUMN {$this->table()}.task IS 'screening/extraction — какую задачу прогоняет этот EvalRun'");

    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new EvalRun)->getTable();
    }
};
