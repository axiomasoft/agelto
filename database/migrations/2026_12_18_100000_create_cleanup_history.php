<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cleanup_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 16);
            $table->timestampTz('started_at', 6)->index();
            $table->timestampTz('finished_at', 6)->nullable();
        });
        Schema::create('cleanup_handler_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cleanup_run_id')->constrained()->cascadeOnDelete();
            $table->string('handler');
            $table->string('status', 16);
            $table->timestampTz('started_at', 6);
            $table->integer('duration_ms');
            $table->integer('eligible');
            $table->integer('deleted');
            $table->integer('archived');
            $table->integer('failed');
            $table->integer('skipped');
            $table->bigInteger('candidate_bytes');
            $table->string('reason')->nullable();
            $table->jsonb('policy')->nullable();
            $table->index(['handler', 'started_at']);
            $table->index('cleanup_run_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cleanup_handler_runs');
        Schema::dropIfExists('cleanup_runs');
    }
};
