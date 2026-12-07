<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prc_desktop_workstations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 128)->unique();
            $table->string('route_profile_key', 128)->nullable();
            $table->string('token_hash', 64)->unique();
            $table->boolean('enabled')->default(true);
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('prc_desktop_profile_bindings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('workstation_id');
            $table->string('platform_code', 32)->default('default');
            $table->string('profile_name', 48);
            $table->uuid('route_id')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->boolean('auto_managed')->default(false);
            $table->bigInteger('binding_revision')->default(1);
            $table->string('desired_generation', 128)->nullable();
            $table->string('applied_generation', 128)->nullable();
            $table->string('apply_status', 32)->default('pending_sync');
            $table->string('apply_error', 255)->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampsTz();

            $table->unique(['workstation_id', 'profile_name']);
            $table->index('route_id');
            $table->foreign('workstation_id')
                ->references('id')
                ->on('prc_desktop_workstations')
                ->cascadeOnDelete();
        });

        // Жёсткий инвариант 1:1: один прокси-маршрут не может одновременно принадлежать двум профилям на одной станции.
        DB::statement('CREATE UNIQUE INDEX prc_desktop_profile_bindings_ws_route_unique ON prc_desktop_profile_bindings (workstation_id, route_id) WHERE route_id IS NOT NULL');

        Schema::create('prc_desktop_captures', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('workstation_id');
            $table->uuid('work_uuid');
            $table->bigInteger('work_revision');
            $table->string('profile_name', 48);
            $table->uuid('route_id')->nullable();
            $table->string('applied_generation', 128)->nullable();
            $table->string('schema_name', 64);
            $table->string('reg_number', 32);
            $table->string('event_kind', 32);
            $table->jsonb('payload');
            $table->timestampTz('accepted_at');

            $table->unique(['work_uuid', 'work_revision']);
            $table->index(['workstation_id', 'profile_name']);
            $table->foreign('workstation_id')
                ->references('id')
                ->on('prc_desktop_workstations')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prc_desktop_captures');
        Schema::dropIfExists('prc_desktop_profile_bindings');
        Schema::dropIfExists('prc_desktop_workstations');
    }
};
