<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** PostgreSQL сохраняет невалидный индекс при прерванном CREATE INDEX CONCURRENTLY. */
abstract class ConcurrentIndexes extends Migration
{
    public $withinTransaction = false;

    /** @return array<string, string> */
    abstract protected function indexes(): array;

    public function up(): void
    {
        $this->apply(drop: false);
    }

    public function down(): void
    {
        $this->apply(drop: true);
    }

    private function apply(bool $drop): void
    {
        $previous = DB::scalar("SELECT current_setting('lock_timeout')");
        DB::statement("SET lock_timeout = '5s'");
        try {
            foreach ($this->indexes() as $name => $definition) {
                if ($drop) {
                    DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");

                    continue;
                }

                $table = explode(' ', $definition, 2)[0];
                $index = DB::selectOne(
                    'SELECT indisvalid, indrelid = to_regclass(?) AS expected_table
                     FROM pg_index WHERE indexrelid = to_regclass(?)',
                    [$table, $name],
                );
                if ($index !== null) {
                    if (! $index->expected_table) {
                        throw new \LogicException("Index {$name} belongs to another table.");
                    }
                    if ($index->indisvalid) {
                        continue;
                    }
                    DB::statement("DROP INDEX CONCURRENTLY {$name}");
                }
                DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$name} ON {$definition}");
            }
        } finally {
            DB::selectOne("SELECT set_config('lock_timeout', ?, false)", [$previous]);
        }
    }
}
