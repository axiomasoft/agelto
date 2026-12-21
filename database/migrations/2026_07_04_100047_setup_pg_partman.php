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

        foreach (config('partitioning.tables') as $table => $spec) {
            if (! is_string($table)) {
                continue;
            }

            $isPartitioned = (bool) DB::scalar(
                "SELECT EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relname = ? AND c.relkind = 'p')",
                [$table],
            );
            if (! $isPartitioned) {
                continue;
            }

            $parentTable = 'public.'.$table;
            $column = PartitionCoverage::tableColumn($table, $spec);
            $interval = PartitionCoverage::tableInterval($table, $spec);
            $tablePremake = PartitionCoverage::tablePremake($table, $spec);

            // migrate:fresh recreates public tables while retaining the partman schema.
            DB::table('partman.part_config')->where('parent_table', $parentTable)->delete();

            if ($interval === PartitionCoverage::INTERVAL_DAILY) {
                $today = Carbon::now('UTC')->startOfDay();
                $templateTable = 'partman.template_public_'.$table;
                $hasTemplate = (bool) DB::scalar('SELECT to_regclass(?) IS NOT NULL', [$templateTable]);

                // PostgreSQL запрещает DETACH PARTITION ... CONCURRENTLY при наличии DEFAULT-партиции (SQLSTATE 55000).
                $startPartition = $today->copy()->addDays($tablePremake + 1)->toDateTimeString();
                if ($hasTemplate) {
                    DB::selectOne(
                        'SELECT partman.create_parent('
                        .'p_parent_table := ?, p_control := ?, p_type := ?, p_interval := ?, '
                        .'p_premake := ?, p_start_partition := ?, p_default_table := ?, p_template_table := ?)',
                        [
                            $parentTable,
                            $column,
                            'range',
                            '1 day',
                            $tablePremake,
                            $startPartition,
                            false,
                            $templateTable,
                        ],
                    );
                } else {
                    DB::selectOne(
                        'SELECT partman.create_parent('
                        .'p_parent_table := ?, p_control := ?, p_type := ?, p_interval := ?, '
                        .'p_premake := ?, p_start_partition := ?, p_default_table := ?)',
                        [
                            $parentTable,
                            $column,
                            'range',
                            '1 day',
                            $tablePremake,
                            $startPartition,
                            false,
                        ],
                    );
                }

                app(PartitionCoverage::class)->ensure(
                    table: $table,
                    from: $today->copy()->subDay(),
                    to: $today->copy()->addDays($tablePremake + 1),
                    interval: PartitionCoverage::INTERVAL_DAILY,
                );

                continue;
            }

            DB::selectOne(
                'SELECT partman.create_parent('
                .'p_parent_table := ?, p_control := ?, p_type := ?, p_interval := ?, '
                .'p_premake := ?, p_start_partition := ?)',
                [
                    $parentTable,
                    $column,
                    'range',
                    config('partitioning.interval'),
                    $tablePremake,
                    $currentMonth->copy()->addMonthsNoOverflow(3)->toDateTimeString(),
                ],
            );

            $historicalStart = Carbon::parse($table === 'prc_events' ? '2025-01-01' : '2025-08-01', 'UTC');
            app(PartitionCoverage::class)->ensure(
                table: $table,
                from: $historicalStart->min($rollingStart),
                to: $currentMonth->copy()->addMonthsNoOverflow($tablePremake + 1),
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
