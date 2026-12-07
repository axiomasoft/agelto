<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Durable facts of request observations.
 * `prc_observation_applications` дедуплицирует применение reducer в одной транзакции
 * с обновлением projection.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->statements() as $statement) {
            DB::statement($statement);
        }

        DB::statement('CREATE INDEX prc_observations_attempt_idx ON prc_observations (attempt_id)');
        DB::statement('CREATE INDEX prc_observations_occurred_idx ON prc_observations (occurred_at)');
    }

    public function down(): void
    {
        foreach (['prc_observation_applications', 'prc_observations'] as $table) {
            DB::statement('DROP TABLE IF EXISTS '.$table);
        }
    }

    /** @return list<string> */
    private function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE prc_observations (
              observation_id uuid PRIMARY KEY,
              request_id uuid NULL,
              attempt_id uuid NULL REFERENCES prc_process_attempts(id),
              kind text NOT NULL,
              reason_code text NOT NULL,
              input_hash bytea NOT NULL CHECK (octet_length(input_hash)=32),
              generation bigint NOT NULL CHECK (generation >= 0),
              epochs jsonb NOT NULL,
              epochs_schema_version smallint NOT NULL,
              stale boolean NOT NULL DEFAULT false,
              details jsonb NULL,
              details_schema_version smallint NULL,
              occurred_at timestamptz NOT NULL,
              CONSTRAINT prc_observations_details_schema_check CHECK ((details IS NULL) = (details_schema_version IS NULL)),
              CHECK (epochs_schema_version > 0),
              CHECK (details_schema_version > 0)
            )
            SQL,
            <<<'SQL'
            CREATE TABLE prc_observation_applications (
              observation_id uuid NOT NULL REFERENCES prc_observations(observation_id),
              projection_key text NOT NULL,
              reducer_version bigint NOT NULL CHECK (reducer_version >= 1),
              applied_at timestamptz NOT NULL,
              PRIMARY KEY (observation_id, projection_key)
            )
            SQL,
        ];
    }
};
