<?php

declare(strict_types=1);

use App\Services\PartitionCoverage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Registers only the current partitioned baseline tables. */
return new class extends Migration
{
    public function up(): void
    {
        // pg_partman без явного SCHEMA ставится в текущую default-схему (public), а не
        // в "partman" — все функции/part_config документированы под partman.*, поэтому
        // схема создаётся и указывается явно.
        DB::statement('CREATE SCHEMA IF NOT EXISTS partman');
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_partman SCHEMA partman');

        $currentMonth = Carbon::now('UTC')->startOfMonth();
        $rollingStart = $currentMonth->copy()->subMonthsNoOverflow(12);
        $premake = config('partitioning.premake');

        foreach (config('partitioning.tables') as $table => $column) {
            $parentTable = 'public.'.$table;

            // migrate:fresh recreates public tables while retaining the partman schema.
            DB::table('partman.part_config')->where('parent_table', $parentTable)->delete();
            DB::selectOne(
                'SELECT partman.create_parent('
                .'p_parent_table := ?, p_control := ?, p_type := ?, p_interval := ?, '
                .'p_premake := ?, p_start_partition := ?)',
                [
                    $parentTable,
                    $column,
                    'range',
                    config('partitioning.interval'),
                    $premake,
                    $currentMonth->copy()->addMonthsNoOverflow(3)->toDateTimeString(),
                ],
            );

            $historicalStart = Carbon::parse($table === 'prc_events' ? '2025-01-01' : '2025-08-01', 'UTC');
            app(PartitionCoverage::class)->ensure(
                table: $table,
                from: $historicalStart->min($rollingStart),
                to: $currentMonth->copy()->addMonthsNoOverflow($premake + 1),
            );
        }
        foreach (config('partitioning.retention') as $table => $rule) {
            DB::statement(
                'UPDATE partman.part_config SET retention = ?, retention_keep_table = ? WHERE parent_table = ?',
                [sprintf('%d months', $rule['months']), $rule['keep_table'], 'public.'.$table],
            );
        }
    }

    public function down(): void
    {
        foreach (array_keys(config('partitioning.tables')) as $table) {
            DB::table('partman.part_config')->where('parent_table', 'public.'.$table)->delete();
        }

        DB::statement('DROP EXTENSION IF EXISTS pg_partman');
        DB::statement('DROP SCHEMA IF EXISTS partman CASCADE');
    }
};
