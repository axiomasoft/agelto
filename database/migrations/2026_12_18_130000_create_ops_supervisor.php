<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE prc_ops_checks (
                id uuid PRIMARY KEY,
                environment text NOT NULL,
                checker text NOT NULL,
                scheduled_for timestamptz NOT NULL,
                as_of timestamptz NOT NULL,
                policy_version char(64) NOT NULL,
                token uuid NOT NULL,
                lease_until timestamptz NOT NULL,
                status text NOT NULL CHECK (status IN ('running','completed')),
                gap boolean NOT NULL DEFAULT false,
                results jsonb,
                duration_ms integer,
                finished_at timestamptz,
                UNIQUE (environment, checker, scheduled_for)
            );
            CREATE INDEX prc_ops_checks_finished ON prc_ops_checks (finished_at);

            CREATE TABLE prc_ops_incidents (
                id uuid PRIMARY KEY,
                environment text NOT NULL,
                rule_id text NOT NULL,
                scope text NOT NULL,
                fingerprint char(64) NOT NULL,
                state text NOT NULL CHECK (state IN ('pending','open','recovering','resolved')),
                severity text NOT NULL CHECK (severity IN ('warning','critical')),
                version integer NOT NULL,
                observations integer NOT NULL,
                breaches integer NOT NULL,
                recoveries integer NOT NULL,
                first_seen timestamptz NOT NULL,
                last_seen timestamptz NOT NULL,
                opened_at timestamptz,
                resolved_at timestamptz,
                acknowledged_at timestamptz,
                CHECK ((state = 'resolved') = (resolved_at IS NOT NULL))
            );
            CREATE UNIQUE INDEX prc_ops_incidents_active ON prc_ops_incidents (fingerprint) WHERE resolved_at IS NULL;

            CREATE TABLE prc_ops_events (
                id uuid PRIMARY KEY,
                incident_id uuid NOT NULL REFERENCES prc_ops_incidents(id),
                incident_version integer NOT NULL,
                event_type text NOT NULL,
                schema_version text NOT NULL DEFAULT 'ops.event.v1',
                occurred_at timestamptz NOT NULL,
                snapshot jsonb NOT NULL,
                UNIQUE (incident_id, incident_version)
            );

            CREATE TABLE prc_ops_recipients (
                id uuid PRIMARY KEY,
                environment text NOT NULL,
                channel text NOT NULL CHECK (channel IN ('telegram','mail')),
                address text NOT NULL,
                mask text NOT NULL,
                verified_at timestamptz,
                revoked_at timestamptz,
                UNIQUE (id, environment, channel)
            );
            CREATE TABLE prc_ops_subscriptions (
                id uuid PRIMARY KEY,
                recipient_id uuid NOT NULL REFERENCES prc_ops_recipients(id),
                group_key text NOT NULL,
                rule_id text NOT NULL,
                severity text NOT NULL CHECK (severity IN ('warning','critical')),
                event_type text NOT NULL CHECK (event_type IN ('opened','escalated','resolved')),
                revoked_at timestamptz,
                UNIQUE (recipient_id, group_key, rule_id, severity, event_type)
            );
            CREATE INDEX prc_ops_routes ON prc_ops_subscriptions (rule_id, severity, event_type) WHERE revoked_at IS NULL;

            CREATE TABLE prc_ops_deliveries (
                id uuid PRIMARY KEY,
                event_id uuid NOT NULL REFERENCES prc_ops_events(id),
                environment text NOT NULL,
                recipient_id uuid NOT NULL,
                channel text NOT NULL,
                delivery_key char(64) NOT NULL UNIQUE,
                state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','sending','accepted','retry_wait','ambiguous','failed','cancelled')),
                attempts integer NOT NULL DEFAULT 0,
                next_attempt_at timestamptz NOT NULL,
                lease_until timestamptz,
                lease_token uuid,
                receipt jsonb,
                FOREIGN KEY (recipient_id, environment, channel) REFERENCES prc_ops_recipients(id, environment, channel),
                UNIQUE (event_id, channel, recipient_id)
            );
            CREATE INDEX prc_ops_deliveries_due ON prc_ops_deliveries (next_attempt_at) WHERE state IN ('pending','retry_wait');
            SQL);
    }

    public function down(): void
    {
        foreach (['deliveries', 'subscriptions', 'recipients', 'events', 'incidents', 'checks'] as $table) {
            DB::statement("DROP TABLE prc_ops_{$table}");
        }
    }
};
