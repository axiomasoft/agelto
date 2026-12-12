<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE prc_estimate_patches (
                estimate_id bigint NOT NULL REFERENCES prc_estimates(id),
                revision integer NOT NULL CHECK (revision > 0),
                actor_id bigint NOT NULL REFERENCES users(id),
                reason varchar(512) NOT NULL CHECK (btrim(reason) <> ''),
                base_hash varchar(64) NOT NULL CHECK (base_hash ~ '^[0-9a-f]{64}$'),
                operations jsonb NOT NULL CHECK (jsonb_typeof(operations) = 'array' AND jsonb_array_length(operations) BETWEEN 1 AND 100),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (estimate_id, revision)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE prc_estimate_patches');
    }
};
