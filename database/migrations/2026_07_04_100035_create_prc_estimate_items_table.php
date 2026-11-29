<?php

declare(strict_types=1);

use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Estimate\Section;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nullable `quality` хранит неопределённость позиции без принудительного backfill.
 * Частичный индекс сохраняет точное условие `WHERE quality IS NOT NULL`
 * для фильтра и счётчика помеченных строк витрины.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            $table->foreignId('estimate_id')
                ->index()
                ->constrained(table: (new Estimate)->getTable())
                ->cascadeOnDelete();

            $table->foreignId('section_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Section)->getTable())
                ->nullOnDelete();

            $table->integer('row_index');
            $table->text('code')->nullable()->comment('шифр ФЕР/ТЕР');
            $table->text('name');
            $table->text('unit')->nullable()->comment('цитата документа; база+множитель — соседние колонки');
            $table->text('unit_base')->nullable();

            // унаследованные unit_price/total_price переименованы в *_curr (текущий
            // уровень), *_base — новые (базисный уровень).

            // индекс пересчёта — скаляр на позиции, каталог <Indexes> не хранится.
            $table->text('index_code')->nullable();

            // Номер позиции по любой сметной форме; допускает дробное значение.
            $table->text('source_position_number')->nullable();

            // точка ссылки на вид работ — позиция. Без constrained() —
            // prc_estimate_work_types создаётся отдельной (более поздней по номеру) миграцией;
            // FK добавляется там через Schema::table(...)->foreign(...).
            $table->unsignedBigInteger('work_type_id')->nullable()->index();

            $table->jsonb('attributes')->nullable()->comment('modifiers[] + плоские ключи КС-3 (§4)');
            $table->jsonb('quality')->nullable()
                ->comment('провенанс-ключ верхнего уровня model/validator — research/12-uncertainty-model.md §3.2');

            $table->timestamps();

            $table->unique(['estimate_id', 'row_index']);
            $table->jsonb('analysis_provenance')->nullable();
            $table->smallInteger('analysis_provenance_schema_version')->nullable();
        });

        DB::statement("ALTER TABLE {$this->table()}
                ADD COLUMN unit_multiplier numeric NULL,
                ADD COLUMN quantity numeric NULL,
                ADD COLUMN unit_price_base numeric NULL,
                ADD COLUMN unit_price_curr numeric NULL,
                ADD COLUMN total_price_base numeric NULL,
                ADD COLUMN total_price_curr numeric NULL,
                ADD COLUMN index_value numeric NULL,
                ADD CONSTRAINT prc_estimate_items_provenance_pair CHECK ((analysis_provenance IS NULL) = (analysis_provenance_schema_version IS NULL)),
                ADD CONSTRAINT prc_estimate_items_provenance_schema CHECK (analysis_provenance_schema_version IS NULL OR analysis_provenance_schema_version IN (1, 2))");

        DB::statement(sprintf(
            'create index %1$s_quality_index on %1$s (estimate_id) where quality is not null',
            $this->table(),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Item)->getTable();
    }
};
