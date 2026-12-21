<?php

declare(strict_types=1);

use App\Repositories\Procurement\Intelligence\Storage\IntelCapabilitiesRepository;
use App\Services\Procurement\Intelligence\Storage\IntelCapabilities;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'intel';

    public function up(): void
    {
        $connectionName = $this->getConnection() ?? 'intel';
        $connection = DB::connection($connectionName);

        $connection->statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        $capabilities = new IntelCapabilities(new IntelCapabilitiesRepository($connectionName));
        $hasBm25 = $capabilities->hasBm25();

        // 1. Непартиционированный иерархический справочник таксономии (S11 §3 табл. 7, 04.2).
        $connection->statement(<<<'SQL'
            CREATE TABLE intel_taxonomy_terms (
                id SERIAL PRIMARY KEY,
                slug TEXT NOT NULL,
                axis_id SMALLINT NOT NULL,
                kind TEXT NOT NULL,
                code TEXT NOT NULL,
                parent_id INTEGER NULL,
                label TEXT NOT NULL,
                aliases TEXT[] NOT NULL DEFAULT '{}'::text[],
                external_codes JSONB NOT NULL DEFAULT '{}'::jsonb,
                status_id SMALLINT NOT NULL DEFAULT 2,
                merged_into_id INTEGER NULL,
                origin_id SMALLINT NOT NULL DEFAULT 1,
                attributes JSONB NOT NULL DEFAULT '{}'::jsonb,
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT intel_taxonomy_terms_slug_uniq UNIQUE (slug),
                CONSTRAINT intel_taxonomy_terms_axis_code_uniq UNIQUE (axis_id, code),
                CONSTRAINT intel_taxonomy_terms_parent_fk
                    FOREIGN KEY (parent_id)
                    REFERENCES intel_taxonomy_terms (id)
                    ON DELETE SET NULL,
                CONSTRAINT intel_taxonomy_terms_merged_fk
                    FOREIGN KEY (merged_into_id)
                    REFERENCES intel_taxonomy_terms (id)
                    ON DELETE SET NULL,
                CONSTRAINT intel_taxonomy_terms_axis_chk CHECK (axis_id BETWEEN 1 AND 8),
                CONSTRAINT intel_taxonomy_terms_status_chk CHECK (status_id IN (1, 2, 3, 4)),
                CONSTRAINT intel_taxonomy_terms_origin_chk CHECK (origin_id IN (1, 2, 3)),
                CONSTRAINT intel_taxonomy_terms_no_self_parent_chk CHECK (parent_id IS NULL OR parent_id <> id),
                CONSTRAINT intel_taxonomy_terms_no_self_merge_chk CHECK (merged_into_id IS NULL OR merged_into_id <> id)
            )
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_taxonomy_terms_aliases_gin_idx
                ON intel_taxonomy_terms USING GIN (aliases)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_taxonomy_terms_axis_parent_idx
                ON intel_taxonomy_terms (axis_id, parent_id)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_taxonomy_terms_axis_status_idx
                ON intel_taxonomy_terms (axis_id, status_id)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_taxonomy_terms_kind_idx
                ON intel_taxonomy_terms (kind)
            SQL);

        // 2. Внешний ключ intel_lot_profiles.primary_category_term_id -> intel_taxonomy_terms(id) (из H1b.2).
        $connection->statement(<<<'SQL'
            ALTER TABLE intel_lot_profiles
                ADD CONSTRAINT intel_lot_profiles_primary_category_fk
                FOREIGN KEY (primary_category_term_id)
                REFERENCES intel_taxonomy_terms (id)
                ON DELETE SET NULL
            SQL);

        // 3. Партиционированная поисковая витрина intel_searchable_facts (S04 §3, S11 §3 табл. 4).
        $searchTsvColumn = $hasBm25
            ? ''
            : ",\n                search_tsv TSVECTOR GENERATED ALWAYS AS (to_tsvector('russian', search_text)) STORED";

        $connection->statement(<<<SQL
            CREATE TABLE intel_searchable_facts (
                epoch_month DATE NOT NULL,
                id BIGSERIAL,
                source_result_id TEXT NOT NULL,
                fact_ordinal INTEGER NOT NULL,
                synthesis_id UUID NULL,
                section_id UUID NULL,
                subject_kind_id SMALLINT NOT NULL,
                subject_id BIGINT NOT NULL,
                procurement_id BIGINT NULL,
                lot_id BIGINT NULL,
                tenant_id INTEGER NULL,
                document_version_id BIGINT NULL,
                region_id SMALLINT NOT NULL DEFAULT 0,
                source_family_id SMALLINT NOT NULL,
                item_ref TEXT NOT NULL,
                parent_item_ref TEXT NULL,
                object_ref TEXT NULL,
                value_kind_id SMALLINT NOT NULL,
                role_id SMALLINT NOT NULL,
                actor_id SMALLINT NOT NULL,
                polarity_id SMALLINT NOT NULL,
                provenance_tier_id SMALLINT NOT NULL,
                null_reason_id SMALLINT NULL,
                parameter_code TEXT NULL,
                cat_term_id INTEGER NULL,
                effective_term_ids INTEGER[] NOT NULL DEFAULT '{}'::integer[],
                num_min_si NUMERIC(20, 6) NULL,
                num_max_si NUMERIC(20, 6) NULL,
                min_inclusive BOOLEAN NULL,
                max_inclusive BOOLEAN NULL,
                unit_id SMALLINT NOT NULL DEFAULT 0,
                unit_raw TEXT NULL,
                regime_flags JSONB NOT NULL DEFAULT '{}'::jsonb,
                evidence_locator JSONB NOT NULL,
                pii_state SMALLINT NOT NULL,
                redactor_version SMALLINT NOT NULL,
                redacted_at TIMESTAMPTZ NULL,
                snapshot_generation BIGINT NOT NULL,
                source_observed_at TIMESTAMPTZ NULL,
                search_text TEXT NOT NULL{$searchTsvColumn},
                PRIMARY KEY (epoch_month, id),
                CONSTRAINT intel_searchable_facts_source_ordinal_uniq
                    UNIQUE (epoch_month, source_result_id, fact_ordinal),
                CONSTRAINT intel_searchable_facts_pii_state_chk CHECK (pii_state IN (1, 2)),
                CONSTRAINT intel_searchable_facts_subject_kind_chk CHECK (subject_kind_id IN (1, 2, 3)),
                CONSTRAINT intel_searchable_facts_source_family_chk CHECK (source_family_id BETWEEN 1 AND 9),
                CONSTRAINT intel_searchable_facts_value_kind_chk CHECK (value_kind_id BETWEEN 1 AND 7),
                CONSTRAINT intel_searchable_facts_role_chk CHECK (role_id BETWEEN 1 AND 5),
                CONSTRAINT intel_searchable_facts_actor_chk CHECK (actor_id BETWEEN 1 AND 4),
                CONSTRAINT intel_searchable_facts_polarity_chk CHECK (polarity_id BETWEEN 1 AND 4),
                CONSTRAINT intel_searchable_facts_provenance_tier_chk CHECK (provenance_tier_id BETWEEN 1 AND 6),
                CONSTRAINT intel_searchable_facts_cat_term_fk
                    FOREIGN KEY (cat_term_id)
                    REFERENCES intel_taxonomy_terms (id)
                    ON DELETE SET NULL
            ) PARTITION BY RANGE (epoch_month)
            SQL);

        $connection->statement(<<<'SQL'
            ALTER TABLE intel_searchable_facts
                ALTER COLUMN regime_flags SET COMPRESSION lz4,
                ALTER COLUMN evidence_locator SET COMPRESSION lz4,
                ALTER COLUMN search_text SET COMPRESSION lz4
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_searchable_facts_proc_doc_ver_idx
                ON intel_searchable_facts (procurement_id, document_version_id)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_searchable_facts_lot_idx
                ON intel_searchable_facts (procurement_id, lot_id)
                WHERE redacted_at IS NULL AND tenant_id IS NULL
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_searchable_facts_numeric_range_idx
                ON intel_searchable_facts (tenant_id, unit_id, value_kind_id, num_min_si, num_max_si)
                INCLUDE (procurement_id, region_id)
                WHERE redacted_at IS NULL
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_searchable_facts_effective_terms_gin_idx
                ON intel_searchable_facts USING GIN (effective_term_ids)
                WITH (fastupdate = on, gin_pending_list_limit = 8192)
            SQL);

        if ($hasBm25) {
            $connection->statement(<<<'SQL'
                CREATE INDEX intel_searchable_facts_search_bm25_idx
                    ON intel_searchable_facts USING bm25 (search_text)
                    WITH (text_config = 'russian')
                SQL);
        } else {
            $connection->statement(<<<'SQL'
                CREATE INDEX intel_searchable_facts_search_tsv_gin_idx
                    ON intel_searchable_facts USING GIN (search_tsv)
                    WITH (fastupdate = on, gin_pending_list_limit = 8192)
                SQL);

            $connection->statement(<<<'SQL'
                CREATE INDEX intel_searchable_facts_search_text_trgm_gin_idx
                    ON intel_searchable_facts USING GIN (search_text gin_trgm_ops)
                    WITH (fastupdate = on, gin_pending_list_limit = 8192)
                SQL);
        }

        // 4. Партиционированная полиморфная таблица тегов intel_entity_tags (S11 §3 табл. 5, 04.2).
        $connection->statement(<<<'SQL'
            CREATE TABLE intel_entity_tags (
                epoch_month DATE NOT NULL,
                id BIGSERIAL,
                entity_kind_id SMALLINT NOT NULL,
                entity_id TEXT NOT NULL,
                procurement_id BIGINT NOT NULL,
                lot_id BIGINT NULL,
                tenant_id INTEGER NULL,
                term_id INTEGER NOT NULL,
                axis_id SMALLINT NOT NULL,
                relation_role_id SMALLINT NOT NULL DEFAULT 1,
                provenance_tier_id SMALLINT NOT NULL DEFAULT 5,
                source_ref TEXT NULL,
                is_active BOOLEAN NOT NULL DEFAULT true,
                PRIMARY KEY (epoch_month, id),
                CONSTRAINT intel_entity_tags_entity_term_uniq
                    UNIQUE (epoch_month, entity_kind_id, entity_id, term_id),
                CONSTRAINT intel_entity_tags_term_fk
                    FOREIGN KEY (term_id)
                    REFERENCES intel_taxonomy_terms (id)
                    ON DELETE CASCADE,
                CONSTRAINT intel_entity_tags_entity_kind_chk CHECK (entity_kind_id BETWEEN 1 AND 6),
                CONSTRAINT intel_entity_tags_axis_chk CHECK (axis_id BETWEEN 1 AND 8),
                CONSTRAINT intel_entity_tags_relation_role_chk CHECK (relation_role_id BETWEEN 1 AND 7),
                CONSTRAINT intel_entity_tags_provenance_tier_chk CHECK (provenance_tier_id BETWEEN 1 AND 6)
            ) PARTITION BY RANGE (epoch_month)
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_entity_tags_axis_term_proc_idx
                ON intel_entity_tags (axis_id, term_id, procurement_id)
                WHERE is_active = true AND tenant_id IS NULL
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_entity_tags_proc_entity_axis_idx
                ON intel_entity_tags (procurement_id, entity_kind_id, axis_id)
            SQL);

        // 5. Партиционированная таблица проверенных фраз обзора intel_review_sentences (S11 §3 табл. 6, 04.2).
        $connection->statement(<<<'SQL'
            CREATE TABLE intel_review_sentences (
                epoch_month DATE NOT NULL,
                id UUID NOT NULL,
                synthesis_id UUID NULL,
                package_review_id UUID NULL,
                procurement_id BIGINT NOT NULL,
                subject_id BIGINT NOT NULL,
                tenant_id INTEGER NULL,
                level_id SMALLINT NOT NULL,
                mode_id SMALLINT NOT NULL,
                sentence_ordinal SMALLINT NOT NULL,
                text TEXT NOT NULL,
                fact_refs JSONB NOT NULL DEFAULT '[]'::jsonb,
                issue_refs JSONB NOT NULL DEFAULT '[]'::jsonb,
                search_tsv TSVECTOR GENERATED ALWAYS AS (to_tsvector('russian', text)) STORED,
                pii_state SMALLINT NOT NULL,
                redacted_at TIMESTAMPTZ NULL,
                PRIMARY KEY (epoch_month, id),
                CONSTRAINT intel_review_sentences_subject_ordinal_uniq
                    UNIQUE (epoch_month, level_id, subject_id, sentence_ordinal),
                CONSTRAINT intel_review_sentences_pii_state_chk CHECK (pii_state IN (1, 2)),
                CONSTRAINT intel_review_sentences_level_chk CHECK (level_id IN (1, 2)),
                CONSTRAINT intel_review_sentences_mode_chk CHECK (mode_id IN (1, 2, 3, 4))
            ) PARTITION BY RANGE (epoch_month)
            SQL);

        $connection->statement(<<<'SQL'
            ALTER TABLE intel_review_sentences
                ALTER COLUMN text SET COMPRESSION lz4,
                ALTER COLUMN fact_refs SET COMPRESSION lz4,
                ALTER COLUMN issue_refs SET COMPRESSION lz4
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_review_sentences_proc_level_idx
                ON intel_review_sentences (procurement_id, level_id)
                WHERE redacted_at IS NULL AND tenant_id IS NULL
            SQL);

        $connection->statement(<<<'SQL'
            CREATE INDEX intel_review_sentences_search_tsv_gin_idx
                ON intel_review_sentences USING GIN (search_tsv)
                WITH (fastupdate = on, gin_pending_list_limit = 8192)
            SQL);

        // 6. Стартовые помесячные партиции [-1 .. +3] для всех 3 новых партиционированных таблиц.
        $baseMonth = CarbonImmutable::now('UTC')->startOfMonth();
        foreach (['intel_searchable_facts', 'intel_entity_tags', 'intel_review_sentences'] as $table) {
            for ($offset = -1; $offset <= 3; $offset++) {
                $from = $baseMonth->addMonthsNoOverflow($offset);
                $to = $from->addMonthsNoOverflow(1);
                $partition = sprintf('%s_%s', $table, $from->format('Y_m'));
                $fromLiteral = $from->format('Y-m-d');
                $toLiteral = $to->format('Y-m-d');

                $connection->statement(
                    "CREATE TABLE IF NOT EXISTS {$partition} PARTITION OF {$table} FOR VALUES FROM ('{$fromLiteral}') TO ('{$toLiteral}')"
                );
            }
        }
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection() ?? 'intel');

        // Сначала снимаем FK с intel_lot_profiles ДО удаления intel_taxonomy_terms!
        $connection->statement(<<<'SQL'
            ALTER TABLE IF EXISTS intel_lot_profiles
                DROP CONSTRAINT IF EXISTS intel_lot_profiles_primary_category_fk
            SQL);

        $connection->statement('DROP TABLE IF EXISTS intel_review_sentences');
        $connection->statement('DROP TABLE IF EXISTS intel_entity_tags');
        $connection->statement('DROP TABLE IF EXISTS intel_searchable_facts');
        $connection->statement('DROP TABLE IF EXISTS intel_taxonomy_terms');
    }
};
