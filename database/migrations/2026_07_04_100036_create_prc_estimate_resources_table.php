<?php

declare(strict_types=1);

use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Estimate\Resource;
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

            $table->foreignId('item_id')
                ->index()
                ->constrained(table: (new Item)->getTable())
                ->cascadeOnDelete();

            // text + PHP Backed enum (App\Enums\Procurement\Estimate\ResourceType), не Postgres native enum.
            $table->text('resource_type')->comment('labor|machine|material|equipment|overhead|other');
            $table->boolean('is_deductible')->default(false);
            $table->text('code')->nullable();
            $table->text('name');
            $table->text('unit')->nullable()->comment('цитата документа; база+множитель — соседние колонки');
            $table->text('unit_base')->nullable();

            // унаследованный price переименован в price_curr, price_base — новая.

            // индекс пересчёта — скаляр на ресурсе.
            $table->text('index_code')->nullable();
            $table->decimal('transport_cost', 18, 4)->nullable();
            $table->decimal('zsr_cost', 18, 4)->nullable();

            $table->timestamps();
            $table->jsonb('analysis_provenance')->nullable();
            $table->smallInteger('analysis_provenance_schema_version')->nullable();
        });

        DB::statement("ALTER TABLE {$this->table()}
                ADD COLUMN unit_multiplier numeric NULL,
                ADD COLUMN quantity numeric NULL,
                ADD COLUMN price_base numeric NULL,
                ADD COLUMN price_curr numeric NULL,
                ADD COLUMN index_value numeric NULL,
                ADD CONSTRAINT prc_estimate_resources_provenance_pair CHECK ((analysis_provenance IS NULL) = (analysis_provenance_schema_version IS NULL)),
                ADD CONSTRAINT prc_estimate_resources_provenance_schema CHECK (analysis_provenance_schema_version IS NULL OR analysis_provenance_schema_version IN (1, 2))");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Resource)->getTable();
    }
};
