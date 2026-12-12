<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE prc_process_attempts
                ADD COLUMN failure_class text,
                ADD COLUMN error_code text,
                ADD COLUMN error_summary varchar(512),
                ADD COLUMN peak_memory_bytes bigint CHECK (peak_memory_bytes >= 0),
                ADD COLUMN failure_context jsonb,
                ADD COLUMN failure_context_schema_version smallint,
                ADD CONSTRAINT prc_attempt_context_version CHECK (
                    (failure_context IS NULL) = (failure_context_schema_version IS NULL)
                    AND failure_context_schema_version = 1 AND jsonb_typeof(failure_context) = 'object')
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE prc_process_work
                ADD COLUMN last_error_code text,
                ADD COLUMN last_failure_attempt_id uuid REFERENCES prc_process_attempts(id),
                ADD COLUMN quarantine_tier text CHECK (quarantine_tier IN ('auto_retry_exhausted','structural','resource_limit')),
                ADD COLUMN quarantined_at timestamptz,
                ADD COLUMN consecutive_deferrals integer NOT NULL DEFAULT 0 CHECK (consecutive_deferrals >= 0),
                ADD COLUMN proxy_wait_since timestamptz,
                ADD COLUMN proxy_owner_generation bigint,
                ADD CONSTRAINT prc_quarantine_pair CHECK ((quarantined_at IS NULL) = (quarantine_tier IS NULL))
            SQL);
        DB::statement('CREATE INDEX prc_work_quarantine_idx ON prc_process_work (quarantined_at, id) WHERE quarantine_tier IS NOT NULL');
        DB::statement('CREATE INDEX prc_work_proxy_queue_idx ON prc_process_work (proxy_wait_since, id) WHERE proxy_wait_since IS NOT NULL OR proxy_owner_generation IS NOT NULL');
        DB::statement("CREATE INDEX pxm_active_budget_reservations_idx ON pxm_reservations (budget_id, permit_id) WHERE state IN ('reserved','spent')");
        // Совместимое расширение stage_deferred_total значением proxy_wait. Чужие версии не меняем.
        DB::update("UPDATE prc_process_projection_states SET catalog_hash = decode(?, 'hex')
            WHERE projector_key = 'work_transitions' AND catalog_hash = decode(?, 'hex')", [
            '29e0ff2579ea62fa9c361d60dda76bbf7802ec615894d4a2554273c78d4665dc',
            '466be80888ef05fc4c1fd326e44722aa4c692013f179d31e974848f5dea82c3c',
        ]);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prc_work_leave_queue() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.state <> 'running' THEN
                    NEW.proxy_owner_generation := NULL;
                END IF;
                IF NEW.state NOT IN ('running','admitted') AND
                    (NEW.state <> 'deferred' OR NEW.reason_code IS DISTINCT FROM 'proxy_wait') THEN
                    NEW.proxy_wait_since := NULL;
                END IF;
                IF NEW.state NOT IN ('blocked','failed_item') THEN
                    NEW.quarantined_at := NULL;
                    NEW.quarantine_tier := NULL;
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER prc_work_queue_cleanup BEFORE UPDATE OF state ON prc_process_work
            FOR EACH ROW WHEN (OLD.proxy_wait_since IS NOT NULL OR OLD.proxy_owner_generation IS NOT NULL OR OLD.quarantine_tier IS NOT NULL)
            EXECUTE FUNCTION prc_work_leave_queue()
            SQL);
    }

    public function down(): void
    {
        DB::update("UPDATE prc_process_projection_states SET catalog_hash = decode(?, 'hex')
            WHERE projector_key = 'work_transitions' AND catalog_hash = decode(?, 'hex')", [
            '466be80888ef05fc4c1fd326e44722aa4c692013f179d31e974848f5dea82c3c',
            '29e0ff2579ea62fa9c361d60dda76bbf7802ec615894d4a2554273c78d4665dc',
        ]);
        DB::statement('DROP TRIGGER prc_work_queue_cleanup ON prc_process_work');
        DB::statement('DROP FUNCTION prc_work_leave_queue()');
        DB::statement('DROP INDEX pxm_active_budget_reservations_idx');
        DB::statement('ALTER TABLE prc_process_work DROP COLUMN last_error_code, DROP COLUMN last_failure_attempt_id,
            DROP COLUMN quarantine_tier, DROP COLUMN quarantined_at, DROP COLUMN consecutive_deferrals,
            DROP COLUMN proxy_wait_since, DROP COLUMN proxy_owner_generation');
        DB::statement('ALTER TABLE prc_process_attempts DROP COLUMN failure_class, DROP COLUMN error_code,
            DROP COLUMN error_summary, DROP COLUMN peak_memory_bytes, DROP COLUMN failure_context, DROP COLUMN failure_context_schema_version');
    }
};
