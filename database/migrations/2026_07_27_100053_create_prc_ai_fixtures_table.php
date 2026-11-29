<?php

declare(strict_types=1);

use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Адрес исходного файла эталона сохраняет выбранный диск независимо от последующих
 * изменений конфигурации. Legacy fallback — `ai.fixtures.disk`; default отсутствует,
 * чтобы пропуск записи диска оставался заметным. `verified_by` индексирован.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            $table->text('code')->unique();
            $table->text('source_format');
            $table->text('storage_path');
            $table->text('disk')->nullable()->comment('null = диск эталонов config(ai.fixtures.disk)');
            $table->text('sha256')->unique();
            $table->bigInteger('size_bytes');
            $table->text('mime');
            $table->text('original_filename');
            $table->text('source_path')->comment('относительный путь в корпусе-источнике — провенанс');
            $table->text('generator')->nullable();
            $table->text('cluster_id')->nullable()->index();
            $table->text('title')->comment('человекочитаемое название эталона — для поиска и понимания, чисто читательское (D90, §6.3)');
            $table->jsonb('quirks')->default('[]');
            $table->jsonb('type_profile')->default('{}')->comment('поля профиля анализатора типа — class/form/expected_estimates/expected_rows/gold_source (§6.2 document-type-axis.md), без индексов (§6.4)');
            $table->boolean('is_verified')->default(false);

            // Прямая связь «эталон ↔ рабочая копия»: один эталон →
            // не более одной рабочей копии-документа. Удаление документа — эталон переживает
            // копию (ON DELETE SET NULL); удаление эталона документ НЕ трогает (FK смотрит сюда).
            $table->foreignId('document_id')
                ->nullable()
                ->unique()
                ->constrained(table: (new Document)->getTable())
                ->nullOnDelete();

            $table->foreignId('verified_by')
                ->nullable()
                ->index()
                ->constrained(table: (new User)->getTable())
                ->nullOnDelete();

            $table->timestampTz('verified_at')->nullable();
            $table->text('notes')->nullable();

            $table->timestamps();
        });

        DB::statement("ALTER TABLE {$this->table()}
            ADD COLUMN document_type prc_ai_document_type NOT NULL,
            ADD COLUMN owner_document_type prc_ai_document_type NOT NULL");
        DB::statement("COMMENT ON COLUMN {$this->table()}.document_type IS 'фактический тип файла = ожидаемый вердикт скрининга; значения — AiDocumentType'");
        DB::statement("COMMENT ON COLUMN {$this->table()}.owner_document_type IS 'тип, чей анализатор владеет корпусом и валидирует type_profile (§6.1 document-type-axis.md)'");

        Schema::table((new DatasetExample)->getTable(), function (Blueprint $table): void {
            $table->foreign('fixture_id')
                ->references('id')
                ->on($this->table())
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table((new DatasetExample)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['fixture_id']);
        });

        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Fixture)->getTable();
    }
};
