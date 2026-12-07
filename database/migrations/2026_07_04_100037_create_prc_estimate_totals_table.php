<?php

declare(strict_types=1);

use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Total;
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

            $table->foreignId('estimate_id')
                ->index()
                ->constrained(table: (new Estimate)->getTable())
                ->cascadeOnDelete();

            // Иерархия итогов («Итого» → «в т.ч. НДС»), перенос рекурсии EstimateFooterItem из v1.
            $table->foreignId('parent_id')
                ->nullable()
                ->index()
                ->constrained(table: $this->table())
                ->nullOnDelete();

            $table->integer('position');
            $table->text('label');

            // Text + PHP backed enum TotalKind; без значения модели поле остаётся пустым.
            $table->text('kind')->nullable()->comment('direct_costs|labor|machinist_salary|materials|machines|equipment|overhead|profit|limited|contingency_reserve|subtotal_no_vat|input_vat_compensation|subtotal_with_compensation|vat|grand_total|returnable_informational|total|additional|other');

            // Nullable: начисление-процент может не иметь суммы вовсе — признак «задано
            // процентом» это rate IS NOT NULL, фиктивный ноль не пишется.

            // глава сводного расчёта и ставка начисления, заданного процентом.
            $table->smallInteger('chapter_number')->nullable();

            $table->timestamps();
            $table->jsonb('analysis_provenance')->nullable();
            $table->smallInteger('analysis_provenance_schema_version')->nullable();
            $table->text('source_node_id')->nullable();
            $table->text('source_parent_node_id')->nullable();
            $table->unique(['estimate_id', 'source_node_id'], 'prc_estimate_totals_source_node_unique');
        });

        DB::statement("ALTER TABLE {$this->table()}
                ADD COLUMN amount numeric NULL,
                ADD COLUMN rate numeric NULL,
                ADD CONSTRAINT prc_estimate_totals_provenance_pair CHECK ((analysis_provenance IS NULL) = (analysis_provenance_schema_version IS NULL)),
                ADD CONSTRAINT prc_estimate_totals_provenance_schema CHECK (analysis_provenance_schema_version IS NULL OR analysis_provenance_schema_version IN (1, 2))");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Total)->getTable();
    }
};
