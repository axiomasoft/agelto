<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Имена и типы колонок заданы контрактом PostgreSQL consumer Centrifugo.
        Schema::create('prc_desktop_centrifugo_outbox', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('method');
            $table->jsonb('payload');
            $table->integer('partition')->default(0);
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prc_desktop_centrifugo_outbox');
    }
};
