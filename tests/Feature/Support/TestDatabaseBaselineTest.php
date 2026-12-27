<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\Postgres\TestDatabaseBaseline;

/** Leaves the RefreshDatabase wrapper like the committing process-core tests do. */
function commitOutsideTestTransaction(): void
{
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}

test('baseline возвращает committed данные, seeded строки и sequences к состоянию после миграций', function () {
    commitOutsideTestTransaction();
    // Earlier tests can advance a sequence without leaving rows (rolled-back inserts), so the
    // reference state is the baseline itself, not whatever this worker happened to have.
    expect(TestDatabaseBaseline::restore(DB::connection()))->toBeTrue();
    $positions = static fn (): array => DB::table('pg_sequences')->where('schemaname', 'public')
        ->orderBy('sequencename')->pluck('last_value', 'sequencename')->all();
    $before = $positions();
    expect(count($before))->toBeGreaterThan(1);
    DB::select("SELECT nextval(format('%I.%I', schemaname, sequencename)::regclass) FROM pg_sequences WHERE schemaname = 'public'");
    expect($positions())->not->toBe($before);

    $settings = DB::table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $sequence = $before['prc_settings_id_seq'];

    DB::table('cache')->insert(['key' => 'baseline-probe', 'value' => 'committed', 'expiration' => 1]);
    DB::table('prc_settings')->where('id', $settings[0]['id'])->delete();
    DB::table('prc_settings')->where('id', $settings[1]['id'])->update(['payload' => '"changed"']);
    DB::table('prc_settings')->insert(['group' => 'baseline', 'name' => 'probe', 'locked' => false, 'payload' => '1']);

    expect(TestDatabaseBaseline::restore(DB::connection()))->toBeTrue()
        ->and($positions())->toBe($before)
        ->and(DB::table('cache')->count())->toBe(0)
        ->and(DB::table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($settings)
        ->and(DB::table('pg_sequences')->where('schemaname', 'public')->where('sequencename', 'prc_settings_id_seq')->value('last_value'))->toBe($sequence);

    DB::beginTransaction();
});

test('baseline отказывается восстанавливать схему с committed DDL, и следующий тест получает migrate:fresh', function () {
    commitOutsideTestTransaction();
    DB::statement('CREATE TABLE baseline_drift_probe (id bigint PRIMARY KEY)');

    try {
        expect(TestDatabaseBaseline::restore(DB::connection()))->toBeFalse();
    } finally {
        DB::statement('DROP TABLE baseline_drift_probe');
    }
});

test('после отказа baseline следующий тест работает на свежей схеме без drift-таблицы', function () {
    expect(DB::getSchemaBuilder()->hasTable('baseline_drift_probe'))->toBeFalse()
        ->and(DB::table('prc_settings')->count())->toBeGreaterThan(0);
});

test('isPristine замечает строки, записанные без закрытия обёртки, и изменение seeded строк', function () {
    $row = DB::table('prc_settings')->orderBy('id')->first();
    expect(TestDatabaseBaseline::isPristine(DB::connection()))->toBeTrue();

    DB::table('cache')->insert(['key' => 'pristine-probe', 'value' => 'inside wrapper', 'expiration' => 1]);
    expect(TestDatabaseBaseline::isPristine(DB::connection()))->toBeFalse();

    DB::table('cache')->delete();
    expect(TestDatabaseBaseline::isPristine(DB::connection()))->toBeTrue();

    DB::table('prc_settings')->where('id', $row->id)->update(['payload' => '"changed"']);
    expect(TestDatabaseBaseline::isPristine(DB::connection()))->toBeFalse();
});

test('baseline замечает изменение ordinal_position при пересоздании последней колонки', function () {
    commitOutsideTestTransaction();
    DB::statement('ALTER TABLE llm_async_operations DROP COLUMN webhook_event_ids');
    DB::statement("ALTER TABLE llm_async_operations ADD COLUMN webhook_event_ids jsonb NOT NULL DEFAULT '[]'::jsonb");

    expect(TestDatabaseBaseline::restore(DB::connection()))->toBeFalse();
});

test('baseline замечает DDL без изменения состава таблиц и возвращается к исходной схеме после rollback', function (string $ddl) {
    $connection = DB::connection();
    expect(TestDatabaseBaseline::isPristine($connection))->toBeTrue();
    $connection->beginTransaction();
    try {
        $connection->statement($ddl);
        expect(TestDatabaseBaseline::isPristine($connection))->toBeFalse();
    } finally {
        $connection->rollBack();
    }
    expect(TestDatabaseBaseline::isPristine($connection))->toBeTrue();
})->with([
    'default' => 'ALTER TABLE cache ALTER COLUMN expiration SET DEFAULT 12345',
    'constraint' => 'ALTER TABLE cache ADD CONSTRAINT baseline_expiration CHECK (expiration >= 0)',
    'index predicate' => 'CREATE INDEX baseline_partial_idx ON cache (expiration) WHERE expiration > 0',
    'sequence definition' => 'ALTER SEQUENCE prc_settings_id_seq INCREMENT BY 7',
    'function' => 'CREATE FUNCTION baseline_probe() RETURNS int LANGUAGE sql AS $$ SELECT 1 $$',
]);

test('повторная проверка на том же соединении видит commit дочернего процесса', function () {
    $connection = DB::connection();
    expect(TestDatabaseBaseline::isPristine($connection))->toBeTrue();

    $child = ConcurrentTransactions::execute(<<<'WORKER'
        \Illuminate\Support\Facades\DB::table('cache')->insert(['key' => 'child-probe', 'value' => 'committed', 'expiration' => 1]);

        return ['database' => \Illuminate\Support\Facades\DB::connection()->getDatabaseName()];
        WORKER);
    expect($child['database'])->toBe($connection->getDatabaseName())
        ->and(TestDatabaseBaseline::isPristine($connection))->toBeFalse();

    commitOutsideTestTransaction();
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue()
        ->and($connection->table('cache')->where('key', 'child-probe')->exists())->toBeFalse()
        ->and(TestDatabaseBaseline::isPristine($connection))->toBeTrue();
    DB::beginTransaction();
});

test('baseline восстанавливает точное значение и is_called у ещё не вызванной последовательности', function () {
    commitOutsideTestTransaction();
    $connection = DB::connection();
    $initial = $connection->selectOne('SELECT last_value, is_called FROM prc_settings_id_seq');
    try {
        $connection->select("SELECT setval('prc_settings_id_seq', 987654, false)");
        TestDatabaseBaseline::capture($connection);
        $connection->select("SELECT nextval('prc_settings_id_seq')");

        expect(TestDatabaseBaseline::restore($connection))->toBeTrue()
            ->and((array) $connection->selectOne('SELECT last_value, is_called FROM prc_settings_id_seq'))
            ->toBe(['last_value' => 987654, 'is_called' => false]);
    } finally {
        $connection->select("SELECT setval('prc_settings_id_seq', ?, ?)", [$initial->last_value, $initial->is_called]);
        TestDatabaseBaseline::capture($connection);
        DB::beginTransaction();
    }
});

test('параметры запроса изолированного стенда передаются серверу без эмуляции', function () {
    $pdo = DB::connection()->getPdo();
    expect((bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES))->toBeFalse();

    $statement = $pdo->prepare('SELECT ?::text AS payload, ?::boolean AS flag, ?::int AS optional /* rig_params_probe */');
    $payload = "кавычка ' и ?::text";
    $statement->bindValue(1, $payload);
    $statement->bindValue(2, false, PDO::PARAM_BOOL);
    $statement->bindValue(3, null, PDO::PARAM_NULL);
    $statement->execute();
    expect($statement->fetch(PDO::FETCH_ASSOC))->toBe(['payload' => $payload, 'flag' => false, 'optional' => null]);

    if (getenv('PROCESS_CORE_TEST') === '1') {
        expect(DB::scalar("SELECT count(*) FROM pg_prepared_statements WHERE statement LIKE 'SELECT %/* rig_params_probe */'"))
            ->toBe(0);
    }
});

test('restore с seededPristine пропускает copy для нетронутых seed-таблиц и восстанавливает изменённые', function () {
    commitOutsideTestTransaction();
    $connection = DB::connection();
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue();
    $settings = $connection->table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

    $connection->table('cache')->insert(['key' => 'non-seeded-only', 'value' => 'v', 'expiration' => 1]);
    $fingerprint = null;
    $nonEmpty = null;
    $seededPristine = null;
    expect(TestDatabaseBaseline::isPristine($connection, $fingerprint, $nonEmpty, $seededPristine))->toBeFalse()
        ->and($seededPristine)->toBeTrue()
        ->and(TestDatabaseBaseline::restore($connection, $fingerprint, $nonEmpty, $seededPristine))->toBeTrue()
        ->and($connection->table('cache')->count())->toBe(0)
        ->and($connection->table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($settings);

    $connection->table('prc_settings')->where('id', $settings[0]['id'])->update(['payload' => '"mutated"']);
    $fingerprint = null;
    $nonEmpty = null;
    $seededPristine = null;
    expect(TestDatabaseBaseline::isPristine($connection, $fingerprint, $nonEmpty, $seededPristine))->toBeFalse()
        ->and($seededPristine)->toBeFalse()
        ->and(TestDatabaseBaseline::restore($connection, $fingerprint, $nonEmpty, $seededPristine))->toBeTrue()
        ->and($connection->table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($settings);

    DB::beginTransaction();
});

test('ANALYZE и TRUNCATE не инвалидируют isPristine и restore', function () {
    commitOutsideTestTransaction();
    $connection = DB::connection();
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue();

    $connection->statement('ANALYZE cache');
    $connection->statement('ANALYZE prc_settings');
    expect(TestDatabaseBaseline::isPristine($connection))->toBeTrue()
        ->and(TestDatabaseBaseline::restore($connection))->toBeTrue();

    $connection->table('cache')->insert(['key' => 'truncate-probe', 'value' => 'v', 'expiration' => 1]);
    $connection->statement('TRUNCATE cache');
    expect(TestDatabaseBaseline::isPristine($connection))->toBeTrue()
        ->and(TestDatabaseBaseline::restore($connection))->toBeTrue();

    DB::beginTransaction();
});

test('одноаргументный restore проверяет digests и не трогает неизменённые seed-таблицы', function () {
    commitOutsideTestTransaction();
    $connection = DB::connection();
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue();
    $settings = $connection->table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $relfilenodeBefore = $connection->scalar("SELECT relfilenode FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relname = 'prc_settings'");

    $connection->table('cache')->insert(['key' => 'one-arg-non-seeded', 'value' => 'v', 'expiration' => 1]);
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue()
        ->and($connection->table('cache')->count())->toBe(0)
        ->and($connection->table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($settings)
        ->and($connection->scalar("SELECT relfilenode FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relname = 'prc_settings'"))->toBe($relfilenodeBefore);

    $connection->table('prc_settings')->where('id', $settings[0]['id'])->update(['payload' => '"mutated-one-arg"']);
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue()
        ->and($connection->table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($settings);

    DB::beginTransaction();
});

test('гибридный DELETE очищает не-триггерные таблицы и сбрасывает только изменённые sequences', function () {
    commitOutsideTestTransaction();
    $connection = DB::connection();
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue();

    $initialSeq = $connection->selectOne('SELECT last_value, is_called FROM prc_settings_id_seq');
    $relfilenodeCache = $connection->scalar("SELECT relfilenode FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relname = 'cache'");

    $connection->table('cache')->insert(['key' => 'delete-fast-path', 'value' => 'v', 'expiration' => 1]);
    $connection->select("SELECT nextval('prc_settings_id_seq')");

    expect(TestDatabaseBaseline::restore($connection))->toBeTrue()
        ->and($connection->table('cache')->count())->toBe(0)
        ->and($connection->scalar("SELECT relfilenode FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relname = 'cache'"))->toBe($relfilenodeCache)
        ->and((array) $connection->selectOne('SELECT last_value, is_called FROM prc_settings_id_seq'))
        ->toBe(['last_value' => $initialSeq->last_value, 'is_called' => $initialSeq->is_called]);

    DB::beginTransaction();
});

test('event trigger watcher замечает DDL дочернего процесса и не срабатывает на ANALYZE и TRUNCATE', function () {
    commitOutsideTestTransaction();
    $connection = DB::connection();
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue();

    $triggers = (int) $connection->scalar(
        "SELECT count(*) FROM pg_event_trigger WHERE evtname IN ('_agelto_baseline_ddl_end', '_agelto_baseline_sql_drop') AND evtenabled = 'O'"
    );
    expect($triggers)->toBe(2);

    $epochBefore = (int) $connection->scalar('SELECT last_value FROM _agelto_baseline.ddl_epoch');
    $connection->statement('ANALYZE cache');
    $connection->table('cache')->insert(['key' => 'ddl-watcher-truncate', 'value' => 'v', 'expiration' => 1]);
    $connection->statement('TRUNCATE cache');
    expect((int) $connection->scalar('SELECT last_value FROM _agelto_baseline.ddl_epoch'))->toBe($epochBefore)
        ->and(TestDatabaseBaseline::isPristine($connection))->toBeTrue();

    try {
        ConcurrentTransactions::execute(<<<'WORKER'
            \Illuminate\Support\Facades\DB::statement('CREATE TABLE baseline_child_ddl_probe (id bigint PRIMARY KEY)');

            return ['ok' => true];
            WORKER);

        expect((int) $connection->scalar('SELECT last_value FROM _agelto_baseline.ddl_epoch'))->toBeGreaterThan($epochBefore)
            ->and(TestDatabaseBaseline::isPristine($connection))->toBeFalse()
            ->and(TestDatabaseBaseline::restore($connection))->toBeFalse();
    } finally {
        $connection->statement('DROP TABLE IF EXISTS baseline_child_ddl_probe');
    }
});

test('DDL в отдельной схеме вне public не инвалидирует baseline public', function () {
    commitOutsideTestTransaction();
    $connection = DB::connection();
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue();

    try {
        $connection->unprepared(<<<'SQL'
            CREATE SCHEMA baseline_other_schema_probe;
            CREATE TABLE baseline_other_schema_probe.items (id bigint PRIMARY KEY);
            SQL);
        expect(TestDatabaseBaseline::isPristine($connection))->toBeTrue()
            ->and(TestDatabaseBaseline::restore($connection))->toBeTrue();
    } finally {
        $connection->statement('DROP SCHEMA IF EXISTS baseline_other_schema_probe CASCADE');
    }

    expect(TestDatabaseBaseline::isPristine($connection))->toBeTrue();
    DB::beginTransaction();
});

test('RefreshTestDatabase активирует event trigger watcher и не вызывает fingerprint на неизменённой схеме', function () {
    $connection = DB::connection();
    $key = $connection->getName().'/'.$connection->getDatabaseName();
    $baselines = (new ReflectionProperty(TestDatabaseBaseline::class, 'baselines'))->getValue();
    $baseline = $baselines[$key] ?? null;
    expect($baseline)->not->toBeNull();
    $epoch = (new ReflectionProperty(TestDatabaseBaseline::class, 'ddlEpoch'))->getValue($baseline);
    expect($epoch)->toBeInt();

    $catalogQueries = 0;
    DB::listen(static function ($event) use (&$catalogQueries): void {
        if (str_contains($event->sql, 'pg_attribute')) {
            $catalogQueries++;
        }
    });
    expect(TestDatabaseBaseline::isPristine($connection))->toBeTrue()
        ->and($catalogQueries)->toBe(0);
});

test('replica DELETE восстанавливает без смены session_replication_role и COPY обновляет MVCC digests', function () {
    commitOutsideTestTransaction();
    $connection = DB::connection();
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue()
        ->and($connection->scalar('SHOW session_replication_role'))->toBe('origin');

    $settings = $connection->table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $relfilenodeCache = $connection->scalar("SELECT relfilenode FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relname = 'cache'");

    $connection->table('cache')->insert(['key' => 'replica-delete-probe', 'value' => 'v', 'expiration' => 1]);
    expect(TestDatabaseBaseline::restore($connection))->toBeTrue()
        ->and($connection->scalar('SHOW session_replication_role'))->toBe('origin')
        ->and($connection->table('cache')->count())->toBe(0)
        ->and($connection->scalar("SELECT relfilenode FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relname = 'cache'"))->toBe($relfilenodeCache)
        ->and(TestDatabaseBaseline::isPristine($connection))->toBeTrue();

    // Mutate a seeded row so COPY runs and refreshes MVCC (xmin, ctid) digests for the next isPristine().
    $connection->table('prc_settings')->where('id', $settings[0]['id'])->update(['payload' => '"mvcc-digest-probe"']);
    expect(TestDatabaseBaseline::isPristine($connection))->toBeFalse()
        ->and(TestDatabaseBaseline::restore($connection))->toBeTrue()
        ->and($connection->scalar('SHOW session_replication_role'))->toBe('origin')
        ->and($connection->table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($settings)
        ->and(TestDatabaseBaseline::isPristine($connection))->toBeTrue();

    DB::beginTransaction();
});
