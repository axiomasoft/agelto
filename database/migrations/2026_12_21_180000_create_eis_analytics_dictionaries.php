<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Справочники аналитики ЕИС (H1c): единицы измерения ОКЕИ, территории ОКТМО,
 * электронные торговые площадки, виды документов и требования ЕИС, виды работ
 * 615-ПП, уровни бюджета и ОКОПФ.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '1s'");

        DB::statement(<<<'SQL'
            CREATE TABLE ref_okei (
                code varchar(10) NOT NULL,
                national_code text NOT NULL,
                name text NOT NULL,
                base_unit_code varchar(10) NULL,
                si_factor numeric(18,6) NULL,
                CONSTRAINT ref_okei_pkey PRIMARY KEY (code)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE ref_oktmo (
                code varchar(11) NOT NULL,
                region_code char(2) NOT NULL,
                parent_code varchar(11) NULL,
                name text NOT NULL,
                level smallint NOT NULL,
                CONSTRAINT ref_oktmo_pkey PRIMARY KEY (code)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE ref_etp (
                code text NOT NULL,
                name text NOT NULL,
                url text NULL,
                aliases jsonb NOT NULL DEFAULT '[]'::jsonb,
                CONSTRAINT ref_etp_pkey PRIMARY KEY (code),
                CONSTRAINT ref_etp_aliases_array_check CHECK (jsonb_typeof(aliases) = 'array'::text)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE ref_eis_doc_kinds (
                code varchar(32) NOT NULL,
                name text NOT NULL,
                canonical_role text NOT NULL,
                CONSTRAINT ref_eis_doc_kinds_pkey PRIMARY KEY (code)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE ref_eis_requirements (
                code varchar(32) NOT NULL,
                law text NOT NULL,
                kind text NOT NULL,
                name text NOT NULL,
                normative_ref text NULL,
                CONSTRAINT ref_eis_requirements_pkey PRIMARY KEY (code)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE ref_pp615_work_types (
                code text NOT NULL,
                name text NOT NULL,
                CONSTRAINT ref_pp615_work_types_pkey PRIMARY KEY (code)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE ref_budget_levels (
                code varchar(10) NOT NULL,
                name text NOT NULL,
                group_code text NOT NULL,
                CONSTRAINT ref_budget_levels_pkey PRIMARY KEY (code)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE ref_okopf (
                code varchar(10) NOT NULL,
                name text NOT NULL,
                group_code text NOT NULL,
                CONSTRAINT ref_okopf_pkey PRIMARY KEY (code)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '1s'");

        DB::statement('DROP TABLE IF EXISTS ref_okopf');
        DB::statement('DROP TABLE IF EXISTS ref_budget_levels');
        DB::statement('DROP TABLE IF EXISTS ref_pp615_work_types');
        DB::statement('DROP TABLE IF EXISTS ref_eis_requirements');
        DB::statement('DROP TABLE IF EXISTS ref_eis_doc_kinds');
        DB::statement('DROP TABLE IF EXISTS ref_etp');
        DB::statement('DROP TABLE IF EXISTS ref_oktmo');
        DB::statement('DROP TABLE IF EXISTS ref_okei');
    }
};
