<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use LogicException;

/** PostgreSQL сохраняет невалидный индекс при прерванном CREATE INDEX CONCURRENTLY. */
abstract class ConcurrentIndexes extends Migration
{
    public $withinTransaction = false;

    /** @return array<string, string> */
    abstract protected function indexes(): array;

    public function up(): void
    {
        $this->apply($this->indexes());
    }

    public function down(): void
    {
        $this->apply($this->indexes(), drop: true);
    }

    /**
     * Build the entire replacement set before retiring either old unique index.
     * Keep it enforcing uniqueness until both public names are valid again.
     *
     * @param  array<string, string>  $indexes
     */
    protected function replaceIndexes(array $indexes, bool $unique = false): void
    {
        $guards = [];
        foreach ($indexes as $name => $definition) {
            $guards[$name.'_'.substr(hash('sha256', $definition), 0, 12)] = $definition;
        }
        $this->apply($guards, unique: $unique);
        $this->apply($indexes, drop: true);
        $this->apply($indexes, unique: $unique);
        $this->apply($guards, drop: true);
    }

    /** @param  array<string, string>  $indexes */
    private function apply(array $indexes, bool $drop = false, bool $unique = false): void
    {
        $previous = DB::scalar("SELECT current_setting('lock_timeout')");
        DB::statement("SET lock_timeout = '5s'");
        try {
            foreach ($indexes as $name => $definition) {
                $table = explode(' ', $definition, 2)[0];
                $mode = ' CONCURRENTLY';
                if (DB::transactionLevel() > 0) {
                    // PostgreSQL forbids CONCURRENTLY inside an explicit transaction. Only
                    // allow an atomic schema round trip on an uncontended empty relation.
                    DB::statement("LOCK TABLE {$table} IN SHARE MODE NOWAIT");
                    if (DB::scalar("SELECT EXISTS (SELECT 1 FROM {$table})")) {
                        throw new LogicException("Index migration on populated {$table} must run outside a transaction.");
                    }
                    $mode = '';
                }
                $index = DB::selectOne(
                    'SELECT indisvalid, indisunique, indrelid = to_regclass(?) AS expected_table
                     FROM pg_index WHERE indexrelid = to_regclass(?)',
                    [$table, $name],
                );
                if ($index !== null && ! $index->expected_table) {
                    throw new LogicException("Index {$name} belongs to another table.");
                }
                if ($drop) {
                    DB::statement("DROP INDEX{$mode} IF EXISTS {$name}");

                    continue;
                }
                if ($index !== null) {
                    if ($index->indisvalid) {
                        if ($unique && ! $index->indisunique) {
                            throw new LogicException("Index {$name} does not enforce uniqueness.");
                        }

                        continue;
                    }
                    DB::statement("DROP INDEX{$mode} {$name}");
                }
                $kind = $unique ? 'UNIQUE INDEX' : 'INDEX';
                DB::statement("CREATE {$kind}{$mode} IF NOT EXISTS {$name} ON {$definition}");
            }
        } finally {
            DB::selectOne("SELECT set_config('lock_timeout', ?, false)", [$previous]);
        }
    }
}
