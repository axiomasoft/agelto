<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Network catalog & outbound owner tables: source targets, adapter health,
 * and bounded outbound operations/controls.
 *
 * Каталожные строки устанавливает явный `platform:sync-catalog`, а не migration/seed/boot.
 */
return new class extends Migration
{
    private const array TABLES = [
        'prc_source_targets', 'prc_adapter_health',
        'prc_outbound_operations', 'prc_outbound_operation_controls',
    ];

    public function up(): void
    {
        foreach ($this->statements() as $statement) {
            DB::statement($statement);
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE prc_process_attempts DROP COLUMN adapter_health_id, DROP COLUMN adapter_health_epoch');
        foreach (array_reverse(self::TABLES) as $table) {
            DB::statement('DROP TABLE IF EXISTS '.$table);
        }
    }

    /** @return list<string> */
    private function statements(): array
    {
        return [
            // Logical capability target; origin budget identity — canonical_origin, не target_key.
            <<<'SQL'
            CREATE TABLE prc_source_targets (
              id uuid PRIMARY KEY,
              platform_id bigint NULL REFERENCES prc_platforms(id),
              provider_key text NULL,
              target_key text NOT NULL,
              canonical_origin text NOT NULL,
              capability text NOT NULL,
              endpoint_policy jsonb NOT NULL,
              endpoint_policy_schema_version smallint NOT NULL,
              policy_version bigint NOT NULL CHECK(policy_version>=1),
              retired_at timestamptz NULL,
              UNIQUE(platform_id,target_key),
              UNIQUE(provider_key,target_key),
              CHECK ((platform_id IS NOT NULL AND provider_key IS NULL) OR (platform_id IS NULL AND provider_key IS NOT NULL AND provider_key ~ '^[a-z][a-z0-9_.:-]{0,95}$')),
              CHECK (endpoint_policy_schema_version > 0)
            )
            SQL,
            <<<'SQL'
            CREATE TABLE prc_adapter_health (
              id uuid PRIMARY KEY,
              platform_id bigint NOT NULL REFERENCES prc_platforms(id),
              capability text NOT NULL,
              adapter_version text NOT NULL,
              contract_version text NOT NULL,
              state prc_adapter_health_state NOT NULL,
              health_epoch bigint NOT NULL CHECK(health_epoch>=1),
              state_version bigint NOT NULL CHECK(state_version>=1),
              reason_code text NULL,
              last_success_at timestamptz NULL,
              last_failure_at timestamptz NULL,
              open_until timestamptz NULL,
              probe_token uuid NULL,
              probe_until timestamptz NULL,
              stable_since timestamptz NULL,
              recent_openings bigint NOT NULL CHECK(recent_openings>=0),
              UNIQUE(platform_id,capability,adapter_version,contract_version)
            )
            SQL,
            <<<'SQL'
            ALTER TABLE prc_process_attempts
              ADD COLUMN adapter_health_id uuid NULL REFERENCES prc_adapter_health(id),
              ADD COLUMN adapter_health_epoch bigint NULL CHECK(adapter_health_epoch IS NULL OR adapter_health_epoch >= 1),
              ADD CONSTRAINT prc_process_attempts_adapter_pair CHECK((adapter_health_id IS NULL) = (adapter_health_epoch IS NULL))
            SQL,
            'CREATE INDEX prc_process_attempts_adapter_live ON prc_process_attempts(adapter_health_id, adapter_health_epoch) WHERE finished_at IS NULL AND adapter_health_id IS NOT NULL',
            // Bounded OUTBOUND owner для standalone/diagnostic/probe — не второй process engine.
            <<<'SQL'
            CREATE TABLE prc_outbound_operations (
              id uuid PRIMARY KEY,
              operation_key uuid NOT NULL UNIQUE,
              kind prc_outbound_operations_kind NOT NULL,
              platform_id bigint NULL REFERENCES prc_platforms(id),
              provider_key text NULL CHECK(provider_key IS NULL OR provider_key ~ '^[a-z][a-z0-9_.:-]{0,95}$'),
              CHECK (platform_id IS NULL OR provider_key IS NULL),
              adapter_health_id uuid NULL REFERENCES prc_adapter_health(id),
              adapter_health_epoch bigint NULL CHECK(adapter_health_epoch IS NULL OR adapter_health_epoch >= 1),
              CHECK((adapter_health_id IS NULL) = (adapter_health_epoch IS NULL)),
              parent_attempt_id uuid NULL REFERENCES prc_process_attempts(id),
              CHECK(parent_attempt_id IS NULL OR kind='probe'),
              caller_code text NOT NULL,
              state prc_outbound_operations_state NOT NULL,
              owner_token uuid NOT NULL,
              generation bigint NOT NULL CHECK(generation>=1),
              lease_until timestamptz NOT NULL,
              deadline_at timestamptz NOT NULL,
              created_at timestamptz NOT NULL,
              finished_at timestamptz NULL,
              probe_token uuid NULL,
              policy_hash bytea NOT NULL CHECK(octet_length(policy_hash)=32),
              CHECK(lease_until<=deadline_at),
              CHECK((kind='probe') = (probe_token IS NOT NULL)),
              CHECK((state='open') = (finished_at IS NULL))
            )
            SQL,
            "CREATE INDEX prc_outbound_operations_reap ON prc_outbound_operations(lease_until) WHERE state='open'",
            "CREATE INDEX prc_outbound_operations_adapter_live ON prc_outbound_operations(adapter_health_id, adapter_health_epoch, lease_until) WHERE state='open' AND adapter_health_id IS NOT NULL",
            <<<'SQL'
            CREATE TABLE prc_outbound_operation_controls (
              operation_id uuid NOT NULL REFERENCES prc_outbound_operations(id),
              control_scope_id uuid NOT NULL REFERENCES prc_control_scopes(id),
              control_version bigint NOT NULL,
              PRIMARY KEY(operation_id,control_scope_id)
            )
            SQL,
        ];
    }
};
