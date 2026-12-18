<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '1s'");
        DB::statement('ALTER TABLE prc_process_outbox SET (autovacuum_vacuum_scale_factor = 0.01)');
    }

    public function down(): void
    {
        // Значение исходной миграции ledger, остальные reloptions не менялись.
        DB::statement("SET LOCAL lock_timeout = '1s'");
        DB::statement('ALTER TABLE prc_process_outbox SET (autovacuum_vacuum_scale_factor = 0.005)');
    }
};
