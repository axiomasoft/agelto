<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE llm_parsing_dictionaries (
    id                  bigserial PRIMARY KEY,
    code                text NOT NULL UNIQUE,
    document_type       text NOT NULL DEFAULT 'any',
    applies_to_steps    jsonb NOT NULL DEFAULT '[]'::jsonb,
    kind                text NOT NULL,
    title               text NOT NULL,
    description         text NULL,
    is_active           boolean NOT NULL DEFAULT true,
    sort_order          integer NOT NULL DEFAULT 100,
    created_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at          timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE llm_parsing_dictionary_entries (
    id                  bigserial PRIMARY KEY,
    dictionary_id       bigint NOT NULL REFERENCES llm_parsing_dictionaries(id) ON DELETE CASCADE,
    canonical_key       text NOT NULL,
    description         text NULL,
    aliases             jsonb NOT NULL DEFAULT '[]'::jsonb,
    match_mode          text NOT NULL DEFAULT 'semantic',
    is_active           boolean NOT NULL DEFAULT true,
    sort_order          integer NOT NULL DEFAULT 100,
    created_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (dictionary_id, canonical_key)
);

CREATE INDEX llm_parsing_dict_entries_active_idx
    ON llm_parsing_dictionary_entries (dictionary_id, is_active, sort_order, canonical_key);
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS llm_parsing_dictionary_entries;
DROP TABLE IF EXISTS llm_parsing_dictionaries;
SQL);
    }
};
