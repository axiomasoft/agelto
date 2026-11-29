<?php

declare(strict_types=1);

use App\Models\Llm\LlmRoute;
use App\Models\Llm\Provider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Маршрут сохраняет `NO ACTION` к провайдеру: используемого провайдера нельзя
 * удалить, оставив маршрут без связанной конфигурации.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            $table->text('purpose')->comment('совпадает с llm_provider_calls.purpose');

            $table->foreignId('provider_id')
                ->index()
                ->constrained(table: (new Provider)->getTable())
                ->onDelete('NO ACTION');

            $table->text('model');
            $table->jsonb('options')->nullable();
            $table->integer('priority')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('shadow')->default(false)->comment('теневой прогон, не значение purpose');

            $table->timestamps();

        });

        DB::statement("ALTER TABLE {$this->table()}
            ADD COLUMN document_type prc_ai_document_scope NOT NULL,
            ADD CONSTRAINT llm_routes_document_type_purpose_priority_shadow_unique UNIQUE (document_type, purpose, priority, shadow)");
        DB::statement("COMMENT ON COLUMN {$this->table()}.document_type IS 'ключ маршрутизации: значение AiDocumentType либо сентинел any (кросс-документный маршрут)'");

    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new LlmRoute)->getTable();
    }
};
