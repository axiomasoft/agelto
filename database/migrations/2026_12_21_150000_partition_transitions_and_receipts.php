<?php

declare(strict_types=1);

use App\Services\PartitionCoverage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Перевод prc_process_transitions на месячное партиционирование PARTITION BY RANGE (occurred_at)
 * (PK (occurred_at, event_id), удаление дублирующего occurred_idx, добавление occurred_at в 4 *_seq_unique)
 * и перевод prc_process_projection_receipts на дневное партиционирование PARTITION BY RANGE (event_occurred_at)
 * (PK (projector_key, event_occurred_at, event_id), applied_generation, снятие FK ON DELETE RESTRICT)
 * по ADR 0012 и S13 §3 (M3.2).
 */
return new class extends Migration
{
    private const string TRANSITIONS_STORAGE_OPTIONS = 'fillfactor = 90, autovacuum_vacuum_scale_factor = 0.01, autovacuum_vacuum_threshold = 200, autovacuum_vacuum_cost_limit = 2000, autovacuum_vacuum_cost_delay = 2';

    private const string RECEIPTS_STORAGE_OPTIONS = 'fillfactor = 90, autovacuum_vacuum_scale_factor = 0.01, autovacuum_vacuum_threshold = 200, autovacuum_vacuum_cost_limit = 2000, autovacuum_vacuum_cost_delay = 2';

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        // 1. Освобождаем имена исходных таблиц, ограничений и индексов для cutover.
        DB::statement('ALTER TABLE prc_process_projection_receipts DROP CONSTRAINT IF EXISTS prc_process_projection_receipts_event_id_fkey');
        DB::statement('ALTER TABLE prc_process_projection_receipts RENAME TO prc_process_projection_receipts_legacy');
        DB::statement('ALTER TABLE prc_process_projection_receipts_legacy RENAME CONSTRAINT prc_process_projection_receipts_pkey TO prc_process_projection_receipts_legacy_pkey');
        DB::statement('ALTER TABLE prc_process_projection_receipts_legacy RENAME CONSTRAINT prc_process_projection_receipts_projector_key_fkey TO prc_process_projection_receipts_legacy_projector_key_fkey');
        DB::statement('ALTER INDEX IF EXISTS prc_process_projection_receipts_event_idx RENAME TO prc_process_projection_receipts_legacy_event_idx');

        DB::statement('ALTER TABLE prc_process_transitions RENAME TO prc_process_transitions_legacy');
        DB::statement('ALTER TABLE prc_process_transitions_legacy RENAME CONSTRAINT prc_process_transitions_pkey TO prc_process_transitions_legacy_pkey');
        DB::statement('ALTER TABLE prc_process_transitions_legacy RENAME CONSTRAINT prc_process_transitions_work_id_fkey TO prc_process_transitions_legacy_work_id_fkey');
        DB::statement('ALTER TABLE prc_process_transitions_legacy RENAME CONSTRAINT prc_process_transitions_run_id_fkey TO prc_process_transitions_legacy_run_id_fkey');
        DB::statement('ALTER TABLE prc_process_transitions_legacy RENAME CONSTRAINT prc_process_transitions_control_id_fkey TO prc_process_transitions_legacy_control_id_fkey');
        DB::statement('ALTER TABLE prc_process_transitions_legacy RENAME CONSTRAINT prc_process_transitions_incident_id_fkey TO prc_process_transitions_legacy_incident_id_fkey');
        DB::statement('ALTER TABLE prc_process_transitions_legacy RENAME CONSTRAINT prc_process_transitions_details_schema_check TO prc_process_transitions_legacy_details_schema_check');
        DB::statement('ALTER TABLE prc_process_transitions_legacy RENAME CONSTRAINT prc_process_transitions_entity_check TO prc_process_transitions_legacy_entity_check');
        DB::statement('ALTER TABLE prc_process_transitions_legacy RENAME CONSTRAINT prc_process_transitions_entity_seq_check TO prc_process_transitions_legacy_entity_seq_check');
        DB::statement('ALTER TABLE prc_process_transitions_legacy RENAME CONSTRAINT prc_process_transitions_details_schema_version_check TO prc_process_transitions_legacy_details_schema_version_check');
        DB::statement('ALTER TABLE prc_process_transitions_legacy RENAME CONSTRAINT prc_process_transitions_schema_version_check TO prc_process_transitions_legacy_schema_version_check');
        DB::statement('ALTER INDEX IF EXISTS prc_process_transitions_work_state_time_idx RENAME TO prc_process_transitions_legacy_work_state_time_idx');
        DB::statement('ALTER INDEX IF EXISTS prc_process_transitions_occurred_idx RENAME TO prc_process_transitions_legacy_occurred_idx');
        DB::statement('ALTER INDEX IF EXISTS prc_process_transitions_work_seq_unique RENAME TO prc_process_transitions_legacy_work_seq_unique');
        DB::statement('ALTER INDEX IF EXISTS prc_process_transitions_run_seq_unique RENAME TO prc_process_transitions_legacy_run_seq_unique');
        DB::statement('ALTER INDEX IF EXISTS prc_process_transitions_control_seq_unique RENAME TO prc_process_transitions_legacy_control_seq_unique');
        DB::statement('ALTER INDEX IF EXISTS prc_process_transitions_incident_seq_unique RENAME TO prc_process_transitions_legacy_incident_seq_unique');
        DB::statement('ALTER INDEX IF EXISTS prc_process_transitions_work_time_idx RENAME TO prc_process_transitions_legacy_work_time_idx');
        DB::statement('ALTER INDEX IF EXISTS prc_process_transitions_run_time_idx RENAME TO prc_process_transitions_legacy_run_time_idx');

        // 2. Создаём партиционированную prc_process_transitions (месячные партиции по occurred_at).
        // Дублирующий prc_process_transitions_occurred_idx удалён: PK (occurred_at, event_id) покрывает тот же ключ.
        DB::statement(<<<'SQL'
            CREATE TABLE prc_process_transitions (
              event_id uuid NOT NULL,
              entity_kind text NOT NULL,
              work_id uuid NULL REFERENCES prc_process_work(id),
              run_id uuid NULL REFERENCES prc_process_runs(id),
              control_id uuid NULL REFERENCES prc_control_scopes(id),
              incident_id uuid NULL REFERENCES prc_process_incidents(id),
              entity_seq bigint NOT NULL,
              previous_state text NULL,
              new_state text NOT NULL,
              reason_code text NULL,
              actor_kind text NOT NULL,
              actor_id bigint NULL,
              generation bigint NULL,
              details jsonb NULL,
              details_schema_version smallint NULL,
              occurred_at timestamptz NOT NULL DEFAULT clock_timestamp(),
              schema_version smallint NOT NULL,
              CONSTRAINT prc_process_transitions_pkey PRIMARY KEY (occurred_at, event_id),
              CONSTRAINT prc_process_transitions_entity_seq_check CHECK (entity_seq >= 1),
              CONSTRAINT prc_process_transitions_details_schema_check CHECK ((details IS NULL) = (details_schema_version IS NULL)),
              CONSTRAINT prc_process_transitions_entity_check CHECK (
                num_nonnulls(work_id, run_id, control_id, incident_id) = 1 AND
                ((entity_kind='work' AND work_id IS NOT NULL) OR (entity_kind='run' AND run_id IS NOT NULL) OR
                 (entity_kind='control' AND control_id IS NOT NULL) OR (entity_kind='incident' AND incident_id IS NOT NULL))
              ),
              CONSTRAINT prc_process_transitions_details_schema_version_check CHECK (details_schema_version > 0),
              CONSTRAINT prc_process_transitions_schema_version_check CHECK (schema_version > 0)
            ) PARTITION BY RANGE (occurred_at)
            SQL);

        DB::statement("CREATE INDEX prc_process_transitions_work_state_time_idx ON prc_process_transitions (entity_kind, new_state, occurred_at) WHERE entity_kind = 'work'");
        DB::statement('CREATE UNIQUE INDEX prc_process_transitions_work_seq_unique ON prc_process_transitions (work_id, entity_seq, occurred_at) WHERE work_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX prc_process_transitions_run_seq_unique ON prc_process_transitions (run_id, entity_seq, occurred_at) WHERE run_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX prc_process_transitions_control_seq_unique ON prc_process_transitions (control_id, entity_seq, occurred_at) WHERE control_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX prc_process_transitions_incident_seq_unique ON prc_process_transitions (incident_id, entity_seq, occurred_at) WHERE incident_id IS NOT NULL');
        DB::statement('CREATE INDEX prc_process_transitions_work_time_idx ON prc_process_transitions (work_id, occurred_at, event_id) WHERE work_id IS NOT NULL');
        DB::statement('CREATE INDEX prc_process_transitions_run_time_idx ON prc_process_transitions (run_id, occurred_at, event_id) WHERE run_id IS NOT NULL');

        // 3. Создаём партиционированную prc_process_projection_receipts (дневные партиции по event_occurred_at, без FK ON DELETE RESTRICT).
        DB::statement(<<<'SQL'
            CREATE TABLE prc_process_projection_receipts (
              projector_key text NOT NULL REFERENCES prc_process_projection_states(projector_key),
              event_occurred_at timestamptz NOT NULL,
              event_id uuid NOT NULL,
              applied_generation bigint NOT NULL DEFAULT 1,
              applied_at timestamptz NOT NULL,
              CONSTRAINT prc_process_projection_receipts_pkey PRIMARY KEY (projector_key, event_occurred_at, event_id),
              CONSTRAINT prc_process_projection_receipts_applied_generation_check CHECK (applied_generation > 0)
            ) PARTITION BY RANGE (event_occurred_at)
            SQL);

        DB::statement('CREATE INDEX prc_process_projection_receipts_event_idx ON prc_process_projection_receipts (event_occurred_at, event_id)');

        // 4. Регистрируем таблицы в pg_partman (p_default_table := false для совместимости с DETACH CONCURRENTLY)
        // и создаём стартовые партиции: transitions [month-3 .. month+3], receipts [day-7 .. day+4].
        $monthStart = Carbon::now('UTC')->startOfMonth();
        $transFrom = $monthStart->copy()->subMonthsNoOverflow(3);
        $transTo = $monthStart->copy()->addMonthsNoOverflow(4);

        $dayStart = Carbon::now('UTC')->startOfDay();
        $rcptFrom = $dayStart->copy()->subDays(7);
        $rcptTo = $dayStart->copy()->addDays(5);

        $hasPartman = (bool) DB::selectOne("SELECT 1 AS installed FROM pg_extension WHERE extname = 'pg_partman'");
        if ($hasPartman) {
            $this->registerPartmanParent(
                parentTable: 'public.prc_process_transitions',
                templateTable: 'partman.template_public_prc_process_transitions',
                controlColumn: 'occurred_at',
                interval: '1 month',
                premake: 3,
                startPartition: $transFrom->toDateTimeString(),
                storageOptions: self::TRANSITIONS_STORAGE_OPTIONS,
            );
            $this->registerPartmanParent(
                parentTable: 'public.prc_process_projection_receipts',
                templateTable: 'partman.template_public_prc_process_projection_receipts',
                controlColumn: 'event_occurred_at',
                interval: '1 day',
                premake: 4,
                startPartition: $rcptFrom->toDateTimeString(),
                storageOptions: self::RECEIPTS_STORAGE_OPTIONS,
            );
        }

        $coverage = app(PartitionCoverage::class);

        // Обеспечиваем партиции для горячих legacy-строк старше стартового окна (если они есть в cutover).
        $legacyMonths = DB::select(<<<'SQL'
            SELECT DISTINCT date_trunc('month', occurred_at AT TIME ZONE 'UTC')::date AS month_utc
            FROM prc_process_transitions_legacy
            WHERE occurred_at >= clock_timestamp() - interval '90 days'
            ORDER BY 1
            SQL);
        foreach ($legacyMonths as $row) {
            if (! is_string($row->month_utc ?? null)) {
                continue;
            }
            $month = Carbon::parse($row->month_utc, 'UTC')->startOfMonth();
            if ($month->lt($transFrom)) {
                $coverage->ensure('prc_process_transitions', $month, $month->copy()->addMonthNoOverflow(), PartitionCoverage::INTERVAL_MONTHLY);
            }
        }
        $coverage->ensure('prc_process_transitions', $transFrom, $transTo, PartitionCoverage::INTERVAL_MONTHLY);

        $legacyDays = DB::select(<<<'SQL'
            SELECT DISTINCT date_trunc('day', t.occurred_at AT TIME ZONE 'UTC')::date AS day_utc
            FROM prc_process_projection_receipts_legacy r
            JOIN prc_process_transitions_legacy t ON t.event_id = r.event_id
            WHERE t.occurred_at >= clock_timestamp() - interval '7 days'
            ORDER BY 1
            SQL);
        foreach ($legacyDays as $row) {
            if (! is_string($row->day_utc ?? null)) {
                continue;
            }
            $day = Carbon::parse($row->day_utc, 'UTC')->startOfDay();
            if ($day->lt($rcptFrom)) {
                $coverage->ensure('prc_process_projection_receipts', $day, $day->copy()->addDay(), PartitionCoverage::INTERVAL_DAILY);
            }
        }
        $coverage->ensure('prc_process_projection_receipts', $rcptFrom, $rcptTo, PartitionCoverage::INTERVAL_DAILY);

        $this->applyStorageOptionsToChildPartitions('public.prc_process_transitions', self::TRANSITIONS_STORAGE_OPTIONS);
        $this->applyStorageOptionsToChildPartitions('public.prc_process_projection_receipts', self::RECEIPTS_STORAGE_OPTIONS);

        // 5. Переносим горячее окно (transitions: 90д, receipts: 7д) и удаляем legacy-таблицы.
        DB::statement(<<<'SQL'
            INSERT INTO prc_process_transitions (
              event_id, entity_kind, work_id, run_id, control_id, incident_id,
              entity_seq, previous_state, new_state, reason_code, actor_kind,
              actor_id, generation, details, details_schema_version, occurred_at, schema_version
            )
            SELECT
              event_id, entity_kind, work_id, run_id, control_id, incident_id,
              entity_seq, previous_state, new_state, reason_code, actor_kind,
              actor_id, generation, details, details_schema_version, occurred_at, schema_version
            FROM prc_process_transitions_legacy
            WHERE occurred_at >= clock_timestamp() - interval '90 days'
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO prc_process_projection_receipts (
              projector_key, event_occurred_at, event_id, applied_generation, applied_at
            )
            SELECT
              r.projector_key, t.occurred_at, r.event_id, COALESCE(s.active_generation, 1), r.applied_at
            FROM prc_process_projection_receipts_legacy r
            JOIN prc_process_transitions_legacy t ON t.event_id = r.event_id
            LEFT JOIN prc_process_projection_states s ON s.projector_key = r.projector_key
            WHERE t.occurred_at >= clock_timestamp() - interval '7 days'
            ON CONFLICT (projector_key, event_occurred_at, event_id) DO NOTHING
            SQL);

        DB::statement('DROP TABLE prc_process_projection_receipts_legacy');
        DB::statement('DROP TABLE prc_process_transitions_legacy');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");

        $hasPartman = (bool) DB::selectOne("SELECT 1 AS installed FROM pg_extension WHERE extname = 'pg_partman'");
        if ($hasPartman) {
            DB::table('partman.part_config')
                ->whereIn('parent_table', ['public.prc_process_transitions', 'public.prc_process_projection_receipts'])
                ->delete();
            DB::statement('DROP TABLE IF EXISTS partman.template_public_prc_process_projection_receipts');
            DB::statement('DROP TABLE IF EXISTS partman.template_public_prc_process_transitions');
        }

        DB::statement(<<<'SQL'
            CREATE TABLE prc_process_transitions_unpartitioned (
              event_id uuid NOT NULL,
              entity_kind text NOT NULL,
              work_id uuid NULL,
              run_id uuid NULL,
              control_id uuid NULL,
              incident_id uuid NULL,
              entity_seq bigint NOT NULL,
              previous_state text NULL,
              new_state text NOT NULL,
              reason_code text NULL,
              actor_kind text NOT NULL,
              actor_id bigint NULL,
              generation bigint NULL,
              details jsonb NULL,
              details_schema_version smallint NULL,
              occurred_at timestamptz NOT NULL DEFAULT clock_timestamp(),
              schema_version smallint NOT NULL,
              CONSTRAINT prc_process_transitions_unp_pkey PRIMARY KEY (event_id),
              CONSTRAINT prc_process_transitions_unp_work_id_fkey FOREIGN KEY (work_id) REFERENCES prc_process_work(id),
              CONSTRAINT prc_process_transitions_unp_run_id_fkey FOREIGN KEY (run_id) REFERENCES prc_process_runs(id),
              CONSTRAINT prc_process_transitions_unp_control_id_fkey FOREIGN KEY (control_id) REFERENCES prc_control_scopes(id),
              CONSTRAINT prc_process_transitions_unp_incident_id_fkey FOREIGN KEY (incident_id) REFERENCES prc_process_incidents(id),
              CONSTRAINT prc_process_transitions_unp_entity_seq_check CHECK (entity_seq >= 1),
              CONSTRAINT prc_process_transitions_unp_details_schema_check CHECK ((details IS NULL) = (details_schema_version IS NULL)),
              CONSTRAINT prc_process_transitions_unp_entity_check CHECK (
                num_nonnulls(work_id, run_id, control_id, incident_id) = 1 AND
                ((entity_kind='work' AND work_id IS NOT NULL) OR (entity_kind='run' AND run_id IS NOT NULL) OR
                 (entity_kind='control' AND control_id IS NOT NULL) OR (entity_kind='incident' AND incident_id IS NOT NULL))
              ),
              CONSTRAINT prc_process_transitions_unp_details_schema_version_check CHECK (details_schema_version > 0),
              CONSTRAINT prc_process_transitions_unp_schema_version_check CHECK (schema_version > 0)
            )
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO prc_process_transitions_unpartitioned (
              event_id, entity_kind, work_id, run_id, control_id, incident_id,
              entity_seq, previous_state, new_state, reason_code, actor_kind,
              actor_id, generation, details, details_schema_version, occurred_at, schema_version
            )
            SELECT DISTINCT ON (event_id)
              event_id, entity_kind, work_id, run_id, control_id, incident_id,
              entity_seq, previous_state, new_state, reason_code, actor_kind,
              actor_id, generation, details, details_schema_version, occurred_at, schema_version
            FROM prc_process_transitions
            ORDER BY event_id, occurred_at DESC
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE prc_process_projection_receipts_unpartitioned (
              projector_key text NOT NULL,
              event_id uuid NOT NULL,
              applied_at timestamptz NOT NULL,
              CONSTRAINT prc_process_projection_receipts_unp_pkey PRIMARY KEY (projector_key, event_id),
              CONSTRAINT prc_process_projection_receipts_unp_projector_key_fkey FOREIGN KEY (projector_key) REFERENCES prc_process_projection_states(projector_key),
              CONSTRAINT prc_process_projection_receipts_unp_event_id_fkey FOREIGN KEY (event_id) REFERENCES prc_process_transitions_unpartitioned(event_id) ON DELETE RESTRICT
            )
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO prc_process_projection_receipts_unpartitioned (projector_key, event_id, applied_at)
            SELECT DISTINCT ON (r.projector_key, r.event_id)
              r.projector_key, r.event_id, r.applied_at
            FROM prc_process_projection_receipts r
            JOIN prc_process_transitions_unpartitioned t ON t.event_id = r.event_id
            ORDER BY r.projector_key, r.event_id, r.applied_at DESC
            SQL);

        DB::statement('DROP TABLE prc_process_projection_receipts CASCADE');
        DB::statement('DROP TABLE prc_process_transitions CASCADE');

        DB::statement('ALTER TABLE prc_process_transitions_unpartitioned RENAME TO prc_process_transitions');
        DB::statement('ALTER TABLE prc_process_transitions RENAME CONSTRAINT prc_process_transitions_unp_pkey TO prc_process_transitions_pkey');
        DB::statement('ALTER TABLE prc_process_transitions RENAME CONSTRAINT prc_process_transitions_unp_work_id_fkey TO prc_process_transitions_work_id_fkey');
        DB::statement('ALTER TABLE prc_process_transitions RENAME CONSTRAINT prc_process_transitions_unp_run_id_fkey TO prc_process_transitions_run_id_fkey');
        DB::statement('ALTER TABLE prc_process_transitions RENAME CONSTRAINT prc_process_transitions_unp_control_id_fkey TO prc_process_transitions_control_id_fkey');
        DB::statement('ALTER TABLE prc_process_transitions RENAME CONSTRAINT prc_process_transitions_unp_incident_id_fkey TO prc_process_transitions_incident_id_fkey');
        DB::statement('ALTER TABLE prc_process_transitions RENAME CONSTRAINT prc_process_transitions_unp_entity_seq_check TO prc_process_transitions_entity_seq_check');
        DB::statement('ALTER TABLE prc_process_transitions RENAME CONSTRAINT prc_process_transitions_unp_details_schema_check TO prc_process_transitions_details_schema_check');
        DB::statement('ALTER TABLE prc_process_transitions RENAME CONSTRAINT prc_process_transitions_unp_entity_check TO prc_process_transitions_entity_check');
        DB::statement('ALTER TABLE prc_process_transitions RENAME CONSTRAINT prc_process_transitions_unp_details_schema_version_check TO prc_process_transitions_details_schema_version_check');
        DB::statement('ALTER TABLE prc_process_transitions RENAME CONSTRAINT prc_process_transitions_unp_schema_version_check TO prc_process_transitions_schema_version_check');
        DB::statement("CREATE INDEX prc_process_transitions_work_state_time_idx ON prc_process_transitions (entity_kind, new_state, occurred_at) WHERE entity_kind = 'work'");
        DB::statement('CREATE INDEX prc_process_transitions_occurred_idx ON prc_process_transitions (occurred_at, event_id)');
        DB::statement('CREATE UNIQUE INDEX prc_process_transitions_work_seq_unique ON prc_process_transitions (work_id, entity_seq) WHERE work_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX prc_process_transitions_run_seq_unique ON prc_process_transitions (run_id, entity_seq) WHERE run_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX prc_process_transitions_control_seq_unique ON prc_process_transitions (control_id, entity_seq) WHERE control_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX prc_process_transitions_incident_seq_unique ON prc_process_transitions (incident_id, entity_seq) WHERE incident_id IS NOT NULL');
        DB::statement('CREATE INDEX prc_process_transitions_work_time_idx ON prc_process_transitions (work_id, occurred_at, event_id) WHERE work_id IS NOT NULL');
        DB::statement('CREATE INDEX prc_process_transitions_run_time_idx ON prc_process_transitions (run_id, occurred_at, event_id) WHERE run_id IS NOT NULL');

        DB::statement('ALTER TABLE prc_process_projection_receipts_unpartitioned RENAME TO prc_process_projection_receipts');
        DB::statement('ALTER TABLE prc_process_projection_receipts RENAME CONSTRAINT prc_process_projection_receipts_unp_pkey TO prc_process_projection_receipts_pkey');
        DB::statement('ALTER TABLE prc_process_projection_receipts RENAME CONSTRAINT prc_process_projection_receipts_unp_projector_key_fkey TO prc_process_projection_receipts_projector_key_fkey');
        DB::statement('ALTER TABLE prc_process_projection_receipts RENAME CONSTRAINT prc_process_projection_receipts_unp_event_id_fkey TO prc_process_projection_receipts_event_id_fkey');
        DB::statement('CREATE INDEX prc_process_projection_receipts_event_idx ON prc_process_projection_receipts (event_id)');
    }

    private function registerPartmanParent(
        string $parentTable,
        string $templateTable,
        string $controlColumn,
        string $interval,
        int $premake,
        string $startPartition,
        string $storageOptions,
    ): void {
        DB::statement("DROP TABLE IF EXISTS {$templateTable}");
        DB::statement("CREATE TABLE {$templateTable} (LIKE {$parentTable} INCLUDING DEFAULTS INCLUDING CONSTRAINTS)");
        DB::statement("ALTER TABLE {$templateTable} SET ({$storageOptions})");

        DB::table('partman.part_config')->where('parent_table', $parentTable)->delete();
        DB::selectOne(
            'SELECT partman.create_parent('
            .'p_parent_table := ?, p_control := ?, p_type := ?, p_interval := ?, '
            .'p_premake := ?, p_start_partition := ?, p_default_table := ?, p_template_table := ?)',
            [
                $parentTable,
                $controlColumn,
                'range',
                $interval,
                $premake,
                $startPartition,
                false,
                $templateTable,
            ],
        );
        // Авто-retention в pg_partman выключен: снятие выполняет PartitionMaintenanceService + pre-DROP hook.
        DB::statement(
            'UPDATE partman.part_config SET retention = NULL, retention_keep_table = true WHERE parent_table = ?',
            [$parentTable],
        );
    }

    private function applyStorageOptionsToChildPartitions(string $parentRegclass, string $storageOptions): void
    {
        $children = DB::select(
            "SELECT n.nspname AS schema_name, c.relname AS table_name
             FROM pg_inherits i
             JOIN pg_class c ON c.oid = i.inhrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE i.inhparent = ?::regclass
               AND c.relkind = 'r'",
            [$parentRegclass],
        );

        foreach ($children as $child) {
            if (! is_string($child->schema_name ?? null) || ! is_string($child->table_name ?? null)) {
                continue;
            }
            $schema = str_replace('"', '""', $child->schema_name);
            $table = str_replace('"', '""', $child->table_name);
            DB::statement(sprintf('ALTER TABLE "%s"."%s" SET (%s)', $schema, $table, $storageOptions));
        }
    }
};
