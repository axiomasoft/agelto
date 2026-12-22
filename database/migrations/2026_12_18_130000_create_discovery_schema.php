<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A public-only test reset leaves this independent, transactionally installed schema intact.
        if (app()->environment('testing') && DB::scalar("SELECT to_regclass('discovery.purge_log') IS NOT NULL")) {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE SCHEMA discovery;
            REVOKE ALL ON SCHEMA discovery FROM PUBLIC;
            -- This new schema has no dependent columns to scan. Every digest must be lowercase hex.
            -- squawk-ignore ban-create-domain-with-constraint
            CREATE DOMAIN discovery.sha256 AS text CHECK (VALUE ~ '^[0-9a-f]{64}$');

            CREATE TABLE discovery.policy (
                id smallint PRIMARY KEY CHECK (id = 1),
                revision bigint NOT NULL DEFAULT 1 CHECK (revision > 0),
                blacklist_hash discovery.sha256 NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now()
            );
            INSERT INTO discovery.policy(id, blacklist_hash) VALUES (1, encode(sha256('[]'::bytea),'hex'));

            CREATE TABLE discovery.runs (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), command_id uuid UNIQUE NOT NULL,
                mode text NOT NULL CHECK (mode IN ('sample','more','manual')),
                goal text CHECK (goal IN ('types','documents')), target_count int CHECK (target_count > 0),
                year int CHECK (year IN (2025,2026)), seed bigint,
                selection jsonb NOT NULL, limits jsonb NOT NULL, progress jsonb NOT NULL,
                recipe_hash discovery.sha256 NOT NULL, actor_id bigint NOT NULL,
                status text NOT NULL CHECK (status IN ('planned','running','paused','completed','cancelled','failed')),
                stop_reason text, finished_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK ((mode = 'more') = (goal IS NOT NULL) AND (goal IS NULL) = (target_count IS NULL)),
                CHECK (mode = 'manual' OR (year IS NOT NULL AND seed IS NOT NULL))
            );
            CREATE INDEX runs_status ON discovery.runs(status, created_at);

            CREATE TABLE discovery.clusters (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                algorithm_version text NOT NULL, signature discovery.sha256 NOT NULL, family text NOT NULL,
                features jsonb NOT NULL, first_seen_at timestamptz NOT NULL DEFAULT now(),
                last_seen_at timestamptz NOT NULL DEFAULT now(),
                created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE(algorithm_version, signature)
            );
            CREATE INDEX cluster_family ON discovery.clusters(family);
            CREATE INDEX cluster_tokens ON discovery.clusters USING gin ((features->'tokens'));

            CREATE TABLE discovery.jobs (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), run_id uuid NOT NULL REFERENCES discovery.runs,
                document_version_id bigint NOT NULL, content_hash discovery.sha256 NOT NULL,
                size_bytes bigint NOT NULL CHECK (size_bytes >= 0),
                cluster_id uuid REFERENCES discovery.clusters, rank int, selection_reason text NOT NULL,
                scope jsonb NOT NULL, state text NOT NULL CHECK (state IN
                    ('queued','leased','awaiting_receipt','reconciling','retry_wait','validating','succeeded','partial','skipped','failed')),
                reason text, lease_token uuid, lease_until timestamptz, next_at timestamptz,
                checkpoint jsonb NOT NULL, input_hash discovery.sha256, policy_revision bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE(run_id,document_version_id), UNIQUE(id,document_version_id),
                CHECK ((lease_token IS NULL) = (lease_until IS NULL))
            );
            CREATE INDEX jobs_queue ON discovery.jobs(state,next_at,id);
            CREATE INDEX jobs_hash ON discovery.jobs(content_hash);
            CREATE INDEX jobs_cluster ON discovery.jobs(cluster_id);
            CREATE UNIQUE INDEX jobs_busy_version ON discovery.jobs(document_version_id)
                WHERE state NOT IN ('succeeded','partial','skipped','failed');
            CREATE UNIQUE INDEX jobs_busy_hash ON discovery.jobs(content_hash)
                WHERE state NOT IN ('succeeded','partial','skipped','failed');
            CREATE UNIQUE INDEX jobs_busy_cluster ON discovery.jobs(cluster_id)
                WHERE state NOT IN ('succeeded','partial','skipped','failed') AND selection_reason <> 'manual';

            CREATE TABLE discovery.calls (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), job_id uuid NOT NULL REFERENCES discovery.jobs,
                fragment_key text NOT NULL, attempt int NOT NULL CHECK (attempt BETWEEN 1 AND 2),
                request_key discovery.sha256 UNIQUE NOT NULL, payload_hash discovery.sha256 NOT NULL,
                target text NOT NULL, provider_ref text, receipt_ref text,
                outcome text NOT NULL CHECK (outcome IN ('reserved','submitted','accepted','invalid','refused','unknown','failed')),
                usage jsonb NOT NULL, raw_ref text, raw_hash discovery.sha256,
                masked_response jsonb CHECK (octet_length(masked_response::text) <= 131072),
                created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE(job_id,fragment_key,attempt)
            );
            CREATE UNIQUE INDEX single_active_call ON discovery.calls ((true))
                WHERE outcome IN ('reserved','submitted','unknown');

            CREATE TABLE discovery.analyses (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), job_id uuid UNIQUE NOT NULL,
                document_version_id bigint NOT NULL, input_hash discovery.sha256 NOT NULL,
                source_snapshot jsonb NOT NULL, schema_version text NOT NULL,
                clean_result jsonb NOT NULL, summary text NOT NULL, search_text text NOT NULL,
                coverage jsonb NOT NULL, review_state text NOT NULL DEFAULT 'pending'
                    CHECK (review_state IN ('pending','verified','disputed')),
                review_revision bigint NOT NULL DEFAULT 0, accepted_at timestamptz NOT NULL DEFAULT now(),
                superseded_at timestamptz, created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY(job_id,document_version_id) REFERENCES discovery.jobs(id,document_version_id),
                CHECK ((jsonb_typeof(clean_result->'nodes')='array' AND jsonb_typeof(clean_result->'edges')='array'
                    AND clean_result->>'outcome' IN ('found','excluded')) IS TRUE),
                CHECK (clean_result->>'outcome' <> 'excluded' OR
                    (length(clean_result->>'excluded_code')>0 AND length(clean_result#>>'{evidence,fragment}')>0
                    AND clean_result#>>'{evidence,quote}' ~ '[^[:space:]]') IS TRUE)
            );
            CREATE UNIQUE INDEX current_full_version ON discovery.analyses(document_version_id)
                WHERE superseded_at IS NULL AND coverage->'complete'='true'::jsonb;
            CREATE INDEX analyses_history ON discovery.analyses(document_version_id, accepted_at);
            CREATE INDEX analyses_search ON discovery.analyses USING gin (to_tsvector('russian', search_text));

            CREATE TABLE discovery.terms (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), kind text NOT NULL CHECK (kind IN ('type','tag')),
                code text NOT NULL CHECK (code ~ '^[a-z][a-z0-9_]{0,62}$'), label varchar(200) NOT NULL,
                definition text NOT NULL, status text NOT NULL DEFAULT 'candidate'
                    CHECK (status IN ('candidate','approved_for_pipeline','ignored_forever')),
                revision bigint NOT NULL DEFAULT 1, first_seen_at timestamptz NOT NULL DEFAULT now(),
                first_analysis_id uuid NOT NULL REFERENCES discovery.analyses, last_seen_at timestamptz NOT NULL DEFAULT now(),
                merged_into_id uuid, created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE(kind,code), UNIQUE(id,kind), CHECK (merged_into_id <> id),
                FOREIGN KEY(merged_into_id,kind) REFERENCES discovery.terms(id,kind)
            );
            CREATE INDEX terms_status ON discovery.terms(kind,status,first_seen_at,id);
            CREATE TABLE discovery.names (
                term_id uuid NOT NULL, kind text NOT NULL, normalized_name varchar(200) NOT NULL,
                original_name varchar(200) NOT NULL, is_primary boolean NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY(kind,normalized_name), FOREIGN KEY(term_id,kind) REFERENCES discovery.terms(id,kind)
            );
            CREATE UNIQUE INDEX names_primary ON discovery.names(term_id) WHERE is_primary;
            CREATE INDEX names_term ON discovery.names(term_id);
            CREATE VIEW discovery.blacklist AS
                SELECT t.id, t.kind, t.code, t.label, t.definition, n.normalized_name, n.original_name
                FROM discovery.terms t LEFT JOIN discovery.names n ON n.term_id=t.id
                WHERE t.merged_into_id IS NULL AND t.status='ignored_forever';

            CREATE TABLE discovery.mentions (
                analysis_id uuid NOT NULL REFERENCES discovery.analyses, term_id uuid NOT NULL REFERENCES discovery.terms,
                confidence numeric NOT NULL CHECK (confidence BETWEEN 0 AND 1),
                novelty text NOT NULL CHECK (novelty IN ('new','known','enriched','probable_alias')),
                evidence jsonb NOT NULL, proposed_label varchar(200) NOT NULL, rationale text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(), PRIMARY KEY(analysis_id,term_id)
            );
            CREATE INDEX mentions_term ON discovery.mentions(term_id,analysis_id);
            CREATE TABLE discovery.decisions (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), term_id uuid REFERENCES discovery.terms,
                analysis_id uuid REFERENCES discovery.analyses, command_id uuid UNIQUE NOT NULL,
                actor_id bigint NOT NULL, reason text NOT NULL, old_state jsonb NOT NULL, new_state jsonb NOT NULL,
                revision bigint NOT NULL, policy_revision bigint NOT NULL, created_at timestamptz NOT NULL DEFAULT now(),
                CHECK (num_nonnulls(term_id,analysis_id)=1), UNIQUE(term_id,revision), UNIQUE(analysis_id,revision)
            );
            CREATE TABLE discovery.purge_log (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), command_id uuid NOT NULL, actor_id bigint NOT NULL,
                reason text NOT NULL CHECK (btrim(reason)<>''), manifest_hash discovery.sha256 NOT NULL,
                target_ids jsonb NOT NULL, ordinal int NOT NULL CHECK (ordinal >= 0), outcome text NOT NULL,
                bytes bigint NOT NULL CHECK (bytes >= 0), created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE(command_id,ordinal)
            );
            REVOKE ALL ON ALL TABLES IN SCHEMA discovery FROM PUBLIC;

            -- Role provisioning and source privileges belong to the database owner.
            DO $roles$
            BEGIN
                IF to_regrole('discovery_runner') IS NOT NULL THEN
                    GRANT USAGE ON SCHEMA discovery TO discovery_runner;
                    GRANT SELECT ON ALL TABLES IN SCHEMA discovery TO discovery_runner;
                    GRANT INSERT, UPDATE ON discovery.runs, discovery.clusters, discovery.jobs, discovery.calls TO discovery_runner;
                    GRANT INSERT ON discovery.analyses, discovery.names, discovery.mentions TO discovery_runner;
                    GRANT INSERT (id,kind,code,label,definition,first_analysis_id), UPDATE (last_seen_at,updated_at)
                        ON discovery.terms TO discovery_runner;
                    GRANT UPDATE (superseded_at,updated_at) ON discovery.analyses TO discovery_runner;
                    GRANT UPDATE (revision) ON discovery.policy TO discovery_runner;
                END IF;
                IF to_regrole('discovery_purger') IS NOT NULL THEN
                    GRANT USAGE ON SCHEMA discovery TO discovery_purger;
                    GRANT SELECT, INSERT ON discovery.purge_log TO discovery_purger;
                END IF;
                IF to_regrole('discovery_reader') IS NOT NULL THEN
                    GRANT USAGE ON SCHEMA discovery TO discovery_reader;
                    GRANT SELECT ON discovery.runs, discovery.clusters, discovery.jobs, discovery.analyses,
                        discovery.terms, discovery.names, discovery.mentions, discovery.blacklist TO discovery_reader;
                END IF;
            END $roles$;
            SQL);
    }

    public function down(): void
    {
        throw new LogicException('Disable Discovery instead. Its history requires an audited manual purge.');
    }
};
