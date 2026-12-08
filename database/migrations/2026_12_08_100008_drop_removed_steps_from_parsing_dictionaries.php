<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The extraction:passport and extraction:totals prompt steps were removed. Stored dictionaries
 * (seeded with firstOrCreate, so re-seeding does not rewrite them) drop those step references.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            UPDATE llm_parsing_dictionaries
            SET applies_to_steps = (applies_to_steps - 'extraction:passport') - 'extraction:totals',
                updated_at = clock_timestamp()
            WHERE applies_to_steps @> '["extraction:passport"]'::jsonb
               OR applies_to_steps @> '["extraction:totals"]'::jsonb
            SQL);
    }

    public function down(): void {}
};
