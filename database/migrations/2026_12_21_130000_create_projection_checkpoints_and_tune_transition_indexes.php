<?php

declare(strict_types=1);

use Database\Migrations\Support\ConcurrentIndexes;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/ConcurrentIndexes.php';

/**
 * Создаёт неизменяемую таблицу checkpoint-снимков проекций (`prc_process_projection_checkpoints`)
 * и переводит индексы `prc_process_transitions_run_time_idx` / `work_time_idx` в частичные
 * (`WHERE run_id IS NOT NULL` / `WHERE work_id IS NOT NULL`) по ADR 0012 (M3.1).
 */
return new class extends ConcurrentIndexes
{
    protected function indexes(): array
    {
        return [
            'prc_process_transitions_run_time_idx' => 'prc_process_transitions (run_id, occurred_at, event_id) WHERE run_id IS NOT NULL',
            'prc_process_transitions_work_time_idx' => 'prc_process_transitions (work_id, occurred_at, event_id) WHERE work_id IS NOT NULL',
        ];
    }

    public function up(): void
    {
        $this->replaceIndexes($this->indexes());
        DB::transaction(static function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement(<<<'SQL'
                CREATE TABLE prc_process_projection_checkpoints (
                    projector_key text NOT NULL REFERENCES prc_process_projection_states(projector_key),
                    checkpoint_generation bigint NOT NULL CHECK (checkpoint_generation > 0),
                    covered_until timestamptz NOT NULL,
                    totals_json jsonb NOT NULL,
                    event_count bigint NOT NULL CHECK (event_count >= 0),
                    digest text NOT NULL,
                    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                    CONSTRAINT prc_process_projection_checkpoints_pkey PRIMARY KEY (projector_key, checkpoint_generation),
                    CONSTRAINT prc_process_projection_checkpoints_covered_unique UNIQUE (projector_key, covered_until),
                    CONSTRAINT prc_process_projection_checkpoints_totals_json_check CHECK (jsonb_typeof(totals_json) = 'array'),
                    CONSTRAINT prc_process_projection_checkpoints_digest_check CHECK (digest ~ '^[0-9a-f]{64}$')
                )
                SQL);
        });
    }

    public function down(): void
    {
        $this->replaceIndexes([
            'prc_process_transitions_run_time_idx' => 'prc_process_transitions (run_id, occurred_at, event_id)',
            'prc_process_transitions_work_time_idx' => 'prc_process_transitions (work_id, occurred_at, event_id)',
        ]);
        DB::statement('DROP TABLE IF EXISTS prc_process_projection_checkpoints');
    }
};
