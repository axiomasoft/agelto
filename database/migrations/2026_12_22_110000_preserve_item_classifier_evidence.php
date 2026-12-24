<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");
        // Unresolved source codes are retained in classifier_evidence without inventing a classifier code.
        DB::statement('-- squawk-ignore ban-drop-not-null
            ALTER TABLE prc_items ALTER COLUMN classifier_code DROP NOT NULL,
            ADD COLUMN classifier_evidence jsonb');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::statement('LOCK TABLE prc_items IN ACCESS EXCLUSIVE MODE');
        if (DB::table('prc_items')->whereNotNull('classifier_evidence')->exists()) {
            throw new RuntimeException('Откат приведёт к потере исходных кодов позиций.');
        }
        DB::statement('ALTER TABLE prc_items ALTER COLUMN classifier_code SET NOT NULL,
            DROP COLUMN classifier_evidence');
    }
};
