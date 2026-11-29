<?php

declare(strict_types=1);

use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Section;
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

            // Дерево разделов задаётся self-reference parent_id.
            $table->foreignId('parent_id')
                ->nullable()
                ->index()
                ->constrained(table: $this->table())
                ->nullOnDelete();

            $table->integer('position');
            $table->text('title');

            // Номер раздела не хранится отдельно: контракт ответа его не передаёт.

            $table->timestamps();
            $table->jsonb('analysis_provenance')->nullable();
            $table->smallInteger('analysis_provenance_schema_version')->nullable();
        });

        DB::statement("ALTER TABLE {$this->table()}
                ADD CONSTRAINT prc_estimate_sections_provenance_pair CHECK ((analysis_provenance IS NULL) = (analysis_provenance_schema_version IS NULL)),
                ADD CONSTRAINT prc_estimate_sections_provenance_schema CHECK (analysis_provenance_schema_version IS NULL OR analysis_provenance_schema_version IN (1, 2))");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Section)->getTable();
    }
};
