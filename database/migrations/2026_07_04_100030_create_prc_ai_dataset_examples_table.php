<?php

declare(strict_types=1);

use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Реестр версий эталонных ответов связан с отдельным реестром эталонных файлов.
 * `analysis_id` хранит точный анализ-предшественник DPO-снапшота, а не результат
 * `Analysis::active()`. Ведущие FK индексированы; связь с документом сохраняет `NO ACTION`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            $table->foreignId('document_version_id')
                ->index()
                ->constrained(table: (new DocumentVersion)->getTable())
                ->onDelete('NO ACTION');

            // Без constrained(): prc_ai_fixtures создаётся позже (100053); FK связывается там.
            $table->unsignedBigInteger('fixture_id')->nullable()->index();

            $table->foreignId('analysis_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Analysis)->getTable())
                ->nullOnDelete();

            $table->jsonb('gold')->nullable();
            $table->text('gold_ref')->nullable()->comment('object storage — для крупных эталонов');
            $table->text('source')->comment('llm/manual/corrected');

            $table->foreignId('verified_by')
                ->nullable()
                ->index()
                ->constrained(table: (new User)->getTable())
                ->nullOnDelete();

            $table->timestampTz('verified_at')->nullable();
            $table->integer('version')->default(1);

            $table->timestamps();
        });

        DB::statement("ALTER TABLE {$this->table()}
            ADD COLUMN document_type prc_ai_document_type NOT NULL,
            ADD COLUMN task prc_ai_analysis_step NOT NULL");
        DB::statement("COMMENT ON COLUMN {$this->table()}.document_type IS 'тип разобранного документа — эталон всегда про конкретный документ, значения AiDocumentType'");
        DB::statement("COMMENT ON COLUMN {$this->table()}.task IS 'screening/extraction'");

    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new DatasetExample)->getTable();
    }
};
