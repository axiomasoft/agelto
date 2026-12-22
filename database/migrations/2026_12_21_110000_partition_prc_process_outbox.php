<?php

declare(strict_types=1);

use App\Services\PartitionCoverage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Перевод prc_process_outbox на дневное партиционирование PARTITION BY RANGE (created_at)
 * с PK (created_at, message_id), глобальной таблицей идемпотентности prc_process_outbox_dedup
 * и DLQ-таблицей prc_process_outbox_dead (S13 §3, M2.1).
 */
return new class extends Migration
{
    private const string CHILD_STORAGE_OPTIONS = 'fillfactor = 75, autovacuum_vacuum_scale_factor = 0.01, autovacuum_vacuum_threshold = 200, autovacuum_vacuum_cost_limit = 2000, autovacuum_vacuum_cost_delay = 2';

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        // 1. Освобождаем имена исходной таблицы и её индексов/ограничений для cutover.
        // ADR 0012: транзакция сохраняет публичные имена при замене на PARTITION BY.
        // FK и CHECK локальны для исходных таблиц и остаются на них до удаления.
        DB::statement("-- squawk-ignore renaming-table\nALTER TABLE prc_process_outbox RENAME TO prc_process_outbox_legacy");
        DB::statement("-- squawk-ignore renaming-object\nALTER TABLE prc_process_outbox_legacy RENAME CONSTRAINT prc_process_outbox_pkey TO prc_process_outbox_legacy_pkey");
        DB::statement("-- squawk-ignore renaming-object\nALTER INDEX IF EXISTS prc_process_outbox_pending_idx RENAME TO prc_process_outbox_legacy_pending_idx");
        DB::statement("-- squawk-ignore renaming-object\nALTER INDEX IF EXISTS prc_process_outbox_published_idx RENAME TO prc_process_outbox_legacy_published_idx");

        // 2. Создаём партиционированную prc_process_outbox (storage params задаются на template/дочерних партициях).
        DB::statement(<<<'SQL'
            CREATE TABLE prc_process_outbox (
              message_id uuid NOT NULL,
              dedup_key text NOT NULL,
              kind text NOT NULL,
              payload jsonb NOT NULL,
              payload_schema_version smallint NOT NULL,
              available_at timestamptz NOT NULL,
              claim_token uuid NULL,
              claim_until timestamptz NULL,
              published_at timestamptz NULL,
              attempts bigint NOT NULL DEFAULT 0 CHECK (attempts >= 0),
              last_error_code text NULL,
              apply_failures integer NOT NULL DEFAULT 0 CHECK (apply_failures >= 0),
              created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
              CONSTRAINT prc_process_outbox_pkey PRIMARY KEY (created_at, message_id),
              CONSTRAINT prc_process_outbox_payload_schema_version_check CHECK (payload_schema_version > 0)
            ) PARTITION BY RANGE (created_at)
            SQL);

        DB::statement('CREATE INDEX prc_process_outbox_pending_idx ON prc_process_outbox (kind, available_at, message_id) WHERE published_at IS NULL');
        DB::statement('CREATE INDEX prc_process_outbox_published_idx ON prc_process_outbox (published_at, message_id) WHERE published_at IS NOT NULL');
        DB::statement("CREATE INDEX prc_process_outbox_quarantined_idx ON prc_process_outbox (kind, available_at, message_id) WHERE published_at IS NULL AND starts_with(last_error_code, 'quarantined_')");
        DB::statement('CREATE INDEX prc_process_outbox_pending_dedup_idx ON prc_process_outbox (dedup_key) WHERE published_at IS NULL');

        // 3. Глобальная таблица идемпотентности dedup_key (работает через границу суток).
        DB::statement(sprintf(<<<'SQL'
            CREATE TABLE prc_process_outbox_dedup (
              dedup_key text NOT NULL,
              created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
              CONSTRAINT prc_process_outbox_dedup_pkey PRIMARY KEY (dedup_key)
            ) WITH (%s)
            SQL, self::CHILD_STORAGE_OPTIONS));
        DB::statement('CREATE INDEX prc_process_outbox_dedup_created_at_idx ON prc_process_outbox_dedup (created_at)');

        // 4. DLQ-таблица для недоставленных сообщений старше 72ч перед снятием партиции.
        DB::statement(<<<'SQL'
            CREATE TABLE prc_process_outbox_dead (
              message_id uuid NOT NULL,
              dedup_key text NOT NULL,
              kind text NOT NULL,
              payload jsonb NOT NULL,
              payload_schema_version smallint NOT NULL CHECK (payload_schema_version > 0),
              available_at timestamptz NOT NULL,
              created_at timestamptz NOT NULL,
              attempts bigint NOT NULL DEFAULT 0 CHECK (attempts >= 0),
              apply_failures integer NOT NULL DEFAULT 0 CHECK (apply_failures >= 0),
              last_error_code text NULL,
              source_partition text NOT NULL,
              dead_reason text NOT NULL,
              moved_at timestamptz NOT NULL DEFAULT clock_timestamp(),
              CONSTRAINT prc_process_outbox_dead_pkey PRIMARY KEY (message_id)
            )
            SQL);
        DB::statement('CREATE INDEX prc_process_outbox_dead_moved_at_idx ON prc_process_outbox_dead (moved_at DESC)');

        // 5. Создаём стартовые дневные партиции [today-1 .. today+4] и шаблон pg_partman.
        // Важно: p_default_table := false, т.к. ядро PostgreSQL запрещает DETACH PARTITION ... CONCURRENTLY
        // при наличии DEFAULT-партиции (SQLSTATE 55000). Покрытие гарантируется premake=4 и /ready (ApplicationReadiness).
        $today = Carbon::now('UTC')->startOfDay();
        $from = $today->copy()->subDay();
        $to = $today->copy()->addDays(5);

        $hasPartman = (bool) DB::selectOne("SELECT 1 AS installed FROM pg_extension WHERE extname = 'pg_partman'");
        if ($hasPartman) {
            DB::statement('DROP TABLE IF EXISTS partman.template_public_prc_process_outbox');
            DB::statement('CREATE TABLE partman.template_public_prc_process_outbox (LIKE public.prc_process_outbox INCLUDING DEFAULTS INCLUDING CONSTRAINTS)');
            DB::statement(sprintf('ALTER TABLE partman.template_public_prc_process_outbox SET (%s)', self::CHILD_STORAGE_OPTIONS));

            DB::table('partman.part_config')->where('parent_table', 'public.prc_process_outbox')->delete();
            DB::selectOne(
                'SELECT partman.create_parent('
                .'p_parent_table := ?, p_control := ?, p_type := ?, p_interval := ?, '
                .'p_premake := ?, p_start_partition := ?, p_default_table := ?, p_template_table := ?)',
                [
                    'public.prc_process_outbox',
                    'created_at',
                    'range',
                    '1 day',
                    4,
                    $from->toDateTimeString(),
                    false,
                    'partman.template_public_prc_process_outbox',
                ],
            );
            // Авто-retention в pg_partman выключен: снятие выполняет PartitionMaintenanceService + OutboxPartitionPreDropHook.
            DB::statement("UPDATE partman.part_config SET retention = NULL, retention_keep_table = true WHERE parent_table = 'public.prc_process_outbox'");
        }

        // Если в legacy-таблице есть горячие или недоставленные строки старше вчера, создаём партиции для их дат до переноса.
        $legacyDays = DB::select(<<<'SQL'
            SELECT DISTINCT date_trunc('day', LEAST(available_at, COALESCE(published_at, transaction_timestamp()), transaction_timestamp()) AT TIME ZONE 'UTC')::date AS day_utc
            FROM prc_process_outbox_legacy
            WHERE published_at IS NULL OR published_at >= transaction_timestamp() - interval '72 hours'
            ORDER BY 1
            SQL);
        $coverage = app(PartitionCoverage::class);
        foreach ($legacyDays as $dayRow) {
            if (! is_string($dayRow->day_utc ?? null)) {
                continue;
            }
            $legacyDay = Carbon::parse($dayRow->day_utc, 'UTC')->startOfDay();
            if ($legacyDay->lt($from)) {
                $coverage->ensure(
                    table: 'prc_process_outbox',
                    from: $legacyDay,
                    to: $legacyDay->copy()->addDay(),
                    interval: PartitionCoverage::INTERVAL_DAILY,
                );
            }
        }

        $coverage->ensure(
            table: 'prc_process_outbox',
            from: $from,
            to: $to,
            interval: PartitionCoverage::INTERVAL_DAILY,
        );

        $this->applyStorageOptionsToChildPartitions();

        // 6. Перенос горячих и недоставленных строк из legacy-таблицы + заполнение prc_process_outbox_dedup.
        DB::statement(<<<'SQL'
            WITH migrated AS (
              INSERT INTO prc_process_outbox (
                message_id, dedup_key, kind, payload, payload_schema_version,
                available_at, claim_token, claim_until, published_at,
                attempts, last_error_code, apply_failures, created_at
              )
              SELECT
                message_id, dedup_key, kind, payload, payload_schema_version,
                available_at, claim_token, claim_until, published_at,
                attempts, last_error_code, apply_failures,
                LEAST(available_at, COALESCE(published_at, transaction_timestamp()), transaction_timestamp())
              FROM prc_process_outbox_legacy
              WHERE published_at IS NULL OR published_at >= transaction_timestamp() - interval '72 hours'
              RETURNING dedup_key, created_at
            )
            INSERT INTO prc_process_outbox_dedup (dedup_key, created_at)
            SELECT dedup_key, created_at
            FROM migrated
            SQL);

        // Discard only expired publications. Any missing message or dedup key aborts the swap.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                expected bigint;
            BEGIN
                SELECT count(*) INTO expected FROM prc_process_outbox_legacy
                WHERE published_at IS NULL OR published_at >= transaction_timestamp() - interval '72 hours';
                IF expected <> (SELECT count(*) FROM prc_process_outbox)
                   OR expected <> (SELECT count(*) FROM prc_process_outbox_dedup) THEN
                    RAISE EXCEPTION 'Incomplete outbox migration';
                END IF;
            END $$;
            SQL);
        DB::statement("-- squawk-ignore ban-drop-table\nDROP TABLE prc_process_outbox_legacy");
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        $hasPartman = (bool) DB::selectOne("SELECT 1 AS installed FROM pg_extension WHERE extname = 'pg_partman'");
        if ($hasPartman) {
            DB::table('partman.part_config')->where('parent_table', 'public.prc_process_outbox')->delete();
            DB::statement('DROP TABLE IF EXISTS partman.template_public_prc_process_outbox');
        }

        DB::statement(sprintf(<<<'SQL'
            CREATE TABLE prc_process_outbox_unpartitioned (
              message_id uuid PRIMARY KEY,
              dedup_key text NOT NULL,
              kind text NOT NULL,
              payload jsonb NOT NULL,
              payload_schema_version smallint NOT NULL,
              available_at timestamptz NOT NULL,
              claim_token uuid NULL,
              claim_until timestamptz NULL,
              published_at timestamptz NULL,
              attempts bigint NOT NULL DEFAULT 0 CHECK (attempts >= 0),
              last_error_code text NULL,
              apply_failures integer NOT NULL DEFAULT 0 CHECK (apply_failures >= 0),
              CHECK (payload_schema_version > 0)
            ) WITH (%s)
            SQL, self::CHILD_STORAGE_OPTIONS));

        DB::statement(<<<'SQL'
            INSERT INTO prc_process_outbox_unpartitioned (
              message_id, dedup_key, kind, payload, payload_schema_version,
              available_at, claim_token, claim_until, published_at,
              attempts, last_error_code, apply_failures
            )
            SELECT DISTINCT ON (dedup_key)
              message_id, dedup_key, kind, payload, payload_schema_version,
              available_at, claim_token, claim_until, published_at,
              attempts, last_error_code, apply_failures
            FROM prc_process_outbox
            ORDER BY dedup_key, created_at DESC, message_id DESC
            SQL);

        DB::statement('DROP TABLE prc_process_outbox CASCADE');
        DB::statement('DROP TABLE IF EXISTS prc_process_outbox_dead');
        DB::statement('DROP TABLE IF EXISTS prc_process_outbox_dedup');

        DB::statement('ALTER TABLE prc_process_outbox_unpartitioned RENAME TO prc_process_outbox');
        DB::statement('ALTER TABLE prc_process_outbox RENAME CONSTRAINT prc_process_outbox_unpartitioned_pkey TO prc_process_outbox_pkey');
        DB::statement('ALTER TABLE prc_process_outbox RENAME CONSTRAINT prc_process_outbox_unpartitioned_attempts_check TO prc_process_outbox_attempts_check');
        DB::statement('ALTER TABLE prc_process_outbox RENAME CONSTRAINT prc_process_outbox_unpartitioned_apply_failures_check TO prc_process_outbox_apply_failures_check');
        DB::statement('ALTER TABLE prc_process_outbox RENAME CONSTRAINT prc_process_outbox_unpartitioned_payload_schema_version_check TO prc_process_outbox_payload_schema_version_check');
        DB::statement('ALTER TABLE prc_process_outbox ADD CONSTRAINT prc_process_outbox_dedup_key_unique UNIQUE (dedup_key)');
        DB::statement('CREATE INDEX prc_process_outbox_published_idx ON prc_process_outbox (published_at, message_id) WHERE published_at IS NOT NULL');
        DB::statement('CREATE INDEX prc_process_outbox_pending_idx ON prc_process_outbox (kind, available_at, message_id) WHERE published_at IS NULL');
    }

    private function applyStorageOptionsToChildPartitions(): void
    {
        $children = DB::select(
            "SELECT n.nspname AS schema_name, c.relname AS table_name
             FROM pg_inherits i
             JOIN pg_class c ON c.oid = i.inhrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE i.inhparent = 'public.prc_process_outbox'::regclass
               AND c.relkind = 'r'",
        );

        foreach ($children as $child) {
            if (! is_string($child->schema_name ?? null) || ! is_string($child->table_name ?? null)) {
                continue;
            }
            $schema = str_replace('"', '""', $child->schema_name);
            $table = str_replace('"', '""', $child->table_name);
            DB::statement(sprintf('ALTER TABLE "%s"."%s" SET (%s)', $schema, $table, self::CHILD_STORAGE_OPTIONS));
        }
    }
};
