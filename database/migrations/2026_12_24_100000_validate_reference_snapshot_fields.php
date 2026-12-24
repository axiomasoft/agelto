<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The preceding migration has committed and released its exclusive locks.
        DB::statement("SET LOCAL lock_timeout = '2s'");
        foreach (['ref_okved2', 'ref_okpd2'] as $table) {
            DB::statement("ALTER TABLE {$table} VALIDATE CONSTRAINT {$table}_known_validity_or_snapshot");
        }
    }

    public function down(): void
    {
        // Validation changes no data. The migration that added the checks owns their removal.
    }
};
