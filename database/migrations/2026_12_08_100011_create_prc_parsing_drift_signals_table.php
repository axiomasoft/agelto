<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Таблица агрегированных сигналов дрейфа разбора (`parsing.drift_detected`)
 * для отображения в панели оператора с дневной дедупликацией и TTL (`expires_at`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prc_parsing_drift_signals', function (Blueprint $table): void {
            $table->id();
            $table->char('dedup_key', 64)->unique();
            $table->date('bucket_date');
            $table->text('signal_code');
            $table->text('stage');
            $table->text('field_or_selector');
            $table->text('severity');
            $table->text('expected')->nullable();
            $table->text('actual')->nullable();
            $table->bigInteger('occurrences')->default(1);
            $table->timestampTz('first_seen_at')->useCurrent();
            $table->timestampTz('last_seen_at')->useCurrent();
            $table->timestampTz('expires_at');

            $table->index(['last_seen_at'], 'prc_parsing_drift_signals_last_seen_idx');
            $table->index(['severity', 'last_seen_at'], 'prc_parsing_drift_signals_severity_seen_idx');
            $table->index(['expires_at'], 'prc_parsing_drift_signals_expires_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prc_parsing_drift_signals');
    }
};
