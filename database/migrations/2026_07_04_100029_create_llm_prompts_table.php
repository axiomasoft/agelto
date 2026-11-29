<?php

declare(strict_types=1);

use App\Models\Llm\Prompt;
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

            $table->text('key');
            $table->text('step');
            $table->text('content');
            $table->integer('version');
            $table->integer('priority')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_protected')->default(false);

            $table->timestamps();

        });

        DB::statement("ALTER TABLE {$this->table()}
            ADD COLUMN document_type prc_ai_document_scope NOT NULL,
            ADD CONSTRAINT llm_prompts_document_type_key_version_unique UNIQUE (document_type, key, version)");
        DB::statement("COMMENT ON COLUMN {$this->table()}.document_type IS 'шаг какого типа документа композирует промт: значение AiDocumentType либо сентинел any (кросс-документный промт)'");

    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Prompt)->getTable();
    }
};
