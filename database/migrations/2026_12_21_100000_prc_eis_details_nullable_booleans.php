<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Makes the five boolean flags on prc_eis_details nullable without a false default
 * so NULL means "not observed in source" and false means "explicitly not required".
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            -- Preserve existing values. A missing observation must no longer become explicit false.
            ALTER TABLE prc_eis_details
                -- squawk-ignore ban-drop-default
                ALTER COLUMN bid_security_required DROP DEFAULT,
                -- squawk-ignore ban-drop-not-null
                ALTER COLUMN bid_security_required DROP NOT NULL,
                -- squawk-ignore ban-drop-default
                ALTER COLUMN performance_security_required DROP DEFAULT,
                -- squawk-ignore ban-drop-not-null
                ALTER COLUMN performance_security_required DROP NOT NULL,
                -- squawk-ignore ban-drop-default
                ALTER COLUMN is_smp_only DROP DEFAULT,
                -- squawk-ignore ban-drop-not-null
                ALTER COLUMN is_smp_only DROP NOT NULL,
                -- squawk-ignore ban-drop-default
                ALTER COLUMN anti_dumping_applied DROP DEFAULT,
                -- squawk-ignore ban-drop-not-null
                ALTER COLUMN anti_dumping_applied DROP NOT NULL,
                -- squawk-ignore ban-drop-default
                ALTER COLUMN treasury_support DROP DEFAULT,
                -- squawk-ignore ban-drop-not-null
                ALTER COLUMN treasury_support DROP NOT NULL
            SQL);
    }

    public function down(): void
    {
        DB::transaction(static function (): void {
            DB::statement(<<<'SQL'
                UPDATE prc_eis_details
                SET
                    bid_security_required = COALESCE(bid_security_required, false),
                    performance_security_required = COALESCE(performance_security_required, false),
                    is_smp_only = COALESCE(is_smp_only, false),
                    anti_dumping_applied = COALESCE(anti_dumping_applied, false),
                    treasury_support = COALESCE(treasury_support, false)
                WHERE bid_security_required IS NULL
                   OR performance_security_required IS NULL
                   OR is_smp_only IS NULL
                   OR anti_dumping_applied IS NULL
                   OR treasury_support IS NULL
                SQL);

            DB::statement(<<<'SQL'
                ALTER TABLE prc_eis_details
                    ALTER COLUMN bid_security_required SET DEFAULT false,
                    ALTER COLUMN bid_security_required SET NOT NULL,
                    ALTER COLUMN performance_security_required SET DEFAULT false,
                    ALTER COLUMN performance_security_required SET NOT NULL,
                    ALTER COLUMN is_smp_only SET DEFAULT false,
                    ALTER COLUMN is_smp_only SET NOT NULL,
                    ALTER COLUMN anti_dumping_applied SET DEFAULT false,
                    ALTER COLUMN anti_dumping_applied SET NOT NULL,
                    ALTER COLUMN treasury_support SET DEFAULT false,
                    ALTER COLUMN treasury_support SET NOT NULL
                SQL);
        });
    }
};
