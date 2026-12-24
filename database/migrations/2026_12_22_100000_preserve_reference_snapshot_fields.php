<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");
        // The source may omit the national code. An unknown value must stay distinct from an empty code.
        DB::statement('-- squawk-ignore ban-drop-not-null
            ALTER TABLE ref_okei ALTER COLUMN national_code DROP NOT NULL');
        foreach (['ref_okved2', 'ref_okpd2'] as $table) {
            // varchar(255) to text preserves the sort order. Snapshots without a start date require provenance.
            DB::statement(<<<SQL
                ALTER TABLE {$table}
                    -- squawk-ignore changing-column-type
                    ALTER COLUMN name TYPE text,
                    -- squawk-ignore ban-drop-not-null
                    ALTER COLUMN valid_from DROP NOT NULL,
                    ADD CONSTRAINT {$table}_known_validity_or_snapshot CHECK (
                        valid_from IS NOT NULL OR (
                            valid_to IS NULL
                            AND (attributes->>'source_sha256' ~ '^[0-9a-f]{64}$') IS TRUE
                            AND (attributes->>'source_revision' <> '') IS TRUE
                            AND (attributes->>'source_url' <> '') IS TRUE
                        )
                    ) NOT VALID
                SQL);
        }
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");
        // PostgreSQL refuses the rollback if it would truncate names or lose unknown values.
        DB::statement('ALTER TABLE ref_okei ALTER COLUMN national_code SET NOT NULL');
        foreach (['ref_okved2', 'ref_okpd2'] as $table) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_known_validity_or_snapshot,
                ALTER COLUMN valid_from SET NOT NULL, ALTER COLUMN name TYPE varchar(255)");
        }
    }
};
