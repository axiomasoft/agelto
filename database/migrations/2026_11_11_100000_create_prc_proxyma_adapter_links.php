<?php

declare(strict_types=1);

use App\Models\Procurement\Network\SourceTarget;
use App\Models\Procurement\Proxyma\TargetLink;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new TargetLink)->getTable(), function (Blueprint $table): void {
            $table->uuid('source_target_id')->primary();
            $table->foreign('source_target_id')->references('id')->on((new SourceTarget)->getTable());
            $table->text('tenant_key');
            $table->uuid('target_id');
            $table->bigInteger('source_revision');
            $table->unique(['tenant_key', 'target_id'], 'prc_pxm_target_identity');
        });
        $table = (new TargetLink)->getTable();
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_valid CHECK (source_revision > 0)");
    }

    public function down(): void
    {
        Schema::dropIfExists((new TargetLink)->getTable());
    }
};
