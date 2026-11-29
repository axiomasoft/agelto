<?php

declare(strict_types=1);

use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Platform\StatusMapping;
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
            $table->foreignId('registry_id')
                ->nullable()
                ->constrained(table: (new Registry)->getTable())
                ->cascadeOnDelete();
            $table->foreignId('platform_id')->nullable()->constrained(table: (new Platform)->getTable())->cascadeOnDelete();
            $table->string('source_stage');
            $table->string('canonical_status');
            $table->timestamps();
        });

        DB::statement(
            "ALTER TABLE {$this->table()} ADD CONSTRAINT prc_status_mappings_exactly_one_applicability_check"
            .' CHECK ((platform_id IS NOT NULL) <> (registry_id IS NOT NULL))',
        );
        DB::statement(
            'CREATE UNIQUE INDEX prc_status_mappings_platform_source_stage_unique'
            ." ON {$this->table()} (platform_id, source_stage) WHERE platform_id IS NOT NULL",
        );
        DB::statement(
            'CREATE UNIQUE INDEX prc_status_mappings_registry_source_stage_unique'
            ." ON {$this->table()} (registry_id, source_stage) WHERE registry_id IS NOT NULL",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new StatusMapping)->getTable();
    }
};
