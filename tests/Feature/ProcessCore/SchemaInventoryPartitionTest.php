<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\ProcessCore\SchemaInventory;

/**
 * @return array<string, mixed>
 */
function readLiveCatalog(?PDO $pdo = null): array
{
    $sql = (string) file_get_contents(base_path('tests/Support/ProcessCore/catalog.sql'));

    if ($pdo !== null) {
        $raw = (string) $pdo->query($sql)->fetchColumn();
    } else {
        $row = DB::selectOne($sql);
        $raw = (string) ($row->json_build_object ?? '');
    }

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);

    return $decoded;
}

/**
 * @return array<string, mixed>
 */
function loadSchemaInventory(): array
{
    /** @var array<string, mixed> $inventory */
    $inventory = json_decode(
        (string) file_get_contents(base_path('tests/Support/ProcessCore/schema-inventory.json')),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    return $inventory;
}

function buildBaselineSchemaDdl(array $inventory): string
{
    $definitions = array_map(
        static fn (array $table): string => (string) $table['definition'],
        $inventory['baseline']['tables'],
    );

    return implode("\n", $definitions)."\n";
}

function openIsolatedPgsqlPdo(): PDO
{
    /** @var array<string, mixed> $cfg */
    $cfg = config('database.connections.pgsql');
    $dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        (string) ($cfg['host'] ?? 'core-postgres'),
        (string) ($cfg['port'] ?? '5432'),
        (string) ($cfg['database'] ?? 'agelto_test'),
    );

    return new PDO(
        $dsn,
        (string) ($cfg['username'] ?? 'core_test'),
        (string) ($cfg['password'] ?? ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

test('AC-1: catalog.sql исключает relispartition=true и partman.template_* во всех секциях, сохраняя родителей и обычные таблицы', function (): void {
    $suffix = bin2hex(random_bytes(4));
    $parent = "m11_parent_{$suffix}";
    $child = "m11_parent_{$suffix}_p202601";
    $defaultChild = "m11_parent_{$suffix}_default";
    $template = "template_public_{$parent}";
    $ordinary = "m11_ordinary_{$suffix}";

    DB::unprepared(<<<SQL
        CREATE TABLE public.{$parent} (
            id bigint NOT NULL,
            payload text,
            created_at timestamptz NOT NULL,
            CONSTRAINT {$parent}_pkey PRIMARY KEY (id, created_at),
            CONSTRAINT {$parent}_id_pos_chk CHECK (id > 0)
        ) PARTITION BY RANGE (created_at);

        CREATE INDEX {$parent}_created_idx ON public.{$parent} (created_at);

        CREATE TABLE public.{$child} PARTITION OF public.{$parent}
            FOR VALUES FROM ('2026-01-01 00:00:00+00') TO ('2026-02-01 00:00:00+00');

        ALTER TABLE public.{$child} ADD CONSTRAINT {$child}_local_chk CHECK (payload IS DISTINCT FROM 'forbidden');
        CREATE INDEX {$child}_local_idx ON public.{$child} (payload);

        CREATE TABLE public.{$defaultChild} PARTITION OF public.{$parent} DEFAULT;

        CREATE TABLE partman.{$template} (
            id bigint NOT NULL PRIMARY KEY,
            payload text,
            CONSTRAINT {$template}_id_chk CHECK (id > 0)
        );
        CREATE INDEX {$template}_payload_idx ON partman.{$template} (payload);

        CREATE TABLE public.{$ordinary} (
            id bigint NOT NULL PRIMARY KEY,
            code text NOT NULL,
            CONSTRAINT {$ordinary}_code_chk CHECK (code <> '')
        );
        CREATE INDEX {$ordinary}_code_idx ON public.{$ordinary} (code);
    SQL);

    $catalog = readLiveCatalog();

    $columnTables = array_values(array_unique(array_map(
        static fn (array $r): string => $r['table_schema'].'.'.$r['table_name'],
        $catalog['columns'],
    )));
    $constraintTables = array_values(array_unique(array_map(
        static fn (array $r): string => $r['schema'].'.'.$r['table_name'],
        $catalog['constraints'],
    )));
    $indexTables = array_values(array_unique(array_map(
        static fn (array $r): string => $r['schemaname'].'.'.$r['tablename'],
        $catalog['indexes'],
    )));
    $partitionChildren = array_map(
        static fn (array $p): string => preg_replace('/^public\./', '', (string) $p['child']),
        $catalog['partitions'],
    );

    // Родительская партиционированная таблица и обычная таблица сохранены во всех секциях.
    foreach ([$columnTables, $constraintTables, $indexTables] as $sectionTables) {
        expect($sectionTables)->toContain("public.{$parent}")
            ->toContain("public.{$ordinary}")
            ->not->toContain("public.{$child}")
            ->not->toContain("public.{$defaultChild}")
            ->not->toContain("partman.{$template}")
            ->not->toContain('partman.template_public_prc_events')
            ->not->toContain('partman.template_public_prc_revisions');
    }

    // Локальные ограничения и индексы дочерней партиции не протекают в catalog.sql.
    $constraintNames = array_column($catalog['constraints'], 'name');
    $indexNames = array_column($catalog['indexes'], 'indexname');
    expect($constraintNames)->toContain("{$parent}_id_pos_chk")
        ->not->toContain("{$child}_local_chk")
        ->not->toContain("{$template}_id_chk");
    expect($indexNames)->toContain("{$parent}_created_idx")
        ->not->toContain("{$child}_local_idx")
        ->not->toContain("{$template}_payload_idx");

    // В partitions присутствуют только relispartition = true, без partman.template_*.
    expect($partitionChildren)->toContain($child)
        ->toContain($defaultChild)
        ->not->toContain($ordinary)
        ->not->toContain("partman.{$template}")
        ->not->toContain($template);
});

test('AC-1 негатив: дочерняя партиция с локальными индексами/ограничениями и partman.template_* не дают ложного дрейфа, а незарегистрированная обычная таблица ловится', function (): void {
    $suffix = bin2hex(random_bytes(4));
    $childPartition = "prc_events_m11_{$suffix}";
    $templateTable = "template_public_m11_{$suffix}";
    $unregisteredOrdinary = "prc_m11_unregistered_{$suffix}";

    DB::unprepared(<<<SQL
        CREATE TABLE public.{$childPartition} PARTITION OF public.prc_events
            FOR VALUES FROM ('2099-01-01 00:00:00+00') TO ('2099-02-01 00:00:00+00');
        ALTER TABLE public.{$childPartition} ADD CONSTRAINT {$childPartition}_local_chk CHECK (id > 0);
        CREATE INDEX {$childPartition}_local_idx ON public.{$childPartition} (event_type);

        CREATE TABLE partman.{$templateTable} (
            id bigint NOT NULL PRIMARY KEY,
            note text,
            CONSTRAINT {$templateTable}_chk CHECK (id > 0)
        );
        CREATE INDEX {$templateTable}_note_idx ON partman.{$templateTable} (note);
    SQL);

    $inventory = loadSchemaInventory();
    $document = (string) file_get_contents(base_path('docs/dev/process-schema.md'));
    $baseSchema = buildBaselineSchemaDdl($inventory);

    $catalogWithPartitionAndTemplate = readLiveCatalog();
    $actualClean = [
        'catalog' => $catalogWithPartitionAndTemplate,
        'schema' => $baseSchema
            ."CREATE TABLE public.{$childPartition} (\n    id bigint NOT NULL\n);\n"
            ."CREATE TABLE partman.{$templateTable} (\n    id bigint NOT NULL\n);\n",
    ];

    expect(SchemaInventory::violations(
        root: base_path(),
        inventory: $inventory,
        document: $document,
        actual: $actualClean,
    ))->toBe([]);

    // Тот же снимок принимается штатным CLI verify-schema.php --catalog-stdin.
    $verify = new Process([PHP_BINARY, base_path('tests/Support/ProcessCore/verify-schema.php'), '--catalog-stdin']);
    $verify->setInput(json_encode($actualClean, JSON_THROW_ON_ERROR));
    $verify->run();

    expect($verify->getExitCode())->toBe(0, $verify->getErrorOutput().$verify->getOutput())
        ->and(json_decode($verify->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['schema_inventory_violations' => []]);

    // Негатив: незарегистрированная обычная таблица (relispartition=false) по-прежнему ловится.
    DB::unprepared(<<<SQL
        CREATE TABLE public.{$unregisteredOrdinary} (
            id bigint NOT NULL PRIMARY KEY
        );
    SQL);

    $catalogWithOrdinary = readLiveCatalog();
    $actualWithOrdinary = [
        'catalog' => $catalogWithOrdinary,
        'schema' => $baseSchema
            ."CREATE TABLE public.{$unregisteredOrdinary} (\n    id bigint NOT NULL\n);\n",
    ];

    $violations = SchemaInventory::violations(
        root: base_path(),
        inventory: $inventory,
        document: $document,
        actual: $actualWithOrdinary,
    );

    expect(array_values(array_filter(
        $violations,
        static fn (string $v): bool => str_contains($v, 'real catalog root table set differs from inventory')
            && str_contains($v, $unregisteredOrdinary),
    )))->toHaveCount(1);
});

test('AC-1 конкурентность: параллельное создание дочерних партиций во время чтения catalog.sql не ломает baseline проверку родителя', function (): void {
    $suffix = bin2hex(random_bytes(4));
    $parent = "m11_conc_parent_{$suffix}";
    $pdo = openIsolatedPgsqlPdo();

    try {
        $pdo->exec(<<<SQL
            CREATE TABLE public.{$parent} (
                id bigint NOT NULL,
                created_at timestamptz NOT NULL,
                CONSTRAINT {$parent}_pkey PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at);
            CREATE INDEX {$parent}_created_idx ON public.{$parent} (created_at);
        SQL);

        $before = readLiveCatalog($pdo);
        $extractParent = static function (array $catalog) use ($parent): array {
            return [
                'columns' => array_values(array_filter(
                    $catalog['columns'],
                    static fn (array $r): bool => $r['table_schema'] === 'public' && $r['table_name'] === $parent,
                )),
                'constraints' => array_values(array_filter(
                    $catalog['constraints'],
                    static fn (array $r): bool => $r['schema'] === 'public' && $r['table_name'] === $parent,
                )),
                'indexes' => array_values(array_filter(
                    $catalog['indexes'],
                    static fn (array $r): bool => $r['schemaname'] === 'public' && $r['tablename'] === $parent,
                )),
            ];
        };

        $expectedParent = $extractParent($before);
        expect($expectedParent['columns'])->toHaveCount(2)
            ->and($expectedParent['constraints'])->toHaveCount(1)
            ->and($expectedParent['indexes'])->toHaveCount(2);

        /** @var array<string, mixed> $cfg */
        $cfg = config('database.connections.pgsql');
        $childScript = <<<'PHP'
            $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $argv[1], $argv[2], $argv[3]);
            $pdo = new PDO($dsn, $argv[4], $argv[5], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $parent = $argv[6];
            for ($m = 1; $m <= 5; $m++) {
                $from = sprintf('2098-%02d-01 00:00:00+00', $m);
                $to = sprintf('2098-%02d-01 00:00:00+00', $m + 1);
                $child = sprintf('%s_p%02d', $parent, $m);
                $pdo->exec("CREATE TABLE public.{$child} PARTITION OF public.{$parent} FOR VALUES FROM ('{$from}') TO ('{$to}')");
                $pdo->exec("ALTER TABLE public.{$child} ADD CONSTRAINT {$child}_chk CHECK (id > 0)");
                $pdo->exec("CREATE INDEX {$child}_local_idx ON public.{$child} (id)");
                usleep(20_000);
            }
        PHP;

        $worker = new Process([
            PHP_BINARY,
            '-r',
            $childScript,
            (string) ($cfg['host'] ?? 'core-postgres'),
            (string) ($cfg['port'] ?? '5432'),
            (string) ($cfg['database'] ?? 'agelto_test'),
            (string) ($cfg['username'] ?? 'core_test'),
            (string) ($cfg['password'] ?? ''),
            $parent,
        ]);
        $worker->start();

        $snapshots = [];
        while ($worker->isRunning()) {
            $snapshots[] = readLiveCatalog($pdo);
            usleep(10_000);
        }
        $worker->wait();
        $snapshots[] = readLiveCatalog($pdo);

        expect($worker->getExitCode())->toBe(0, $worker->getErrorOutput().$worker->getOutput())
            ->and(count($snapshots))->toBeGreaterThanOrEqual(2);

        foreach ($snapshots as $snapshot) {
            expect($extractParent($snapshot))->toBe($expectedParent);

            foreach ($snapshot['columns'] as $col) {
                expect(str_starts_with((string) $col['table_name'], $parent.'_p'))->toBeFalse();
            }
            foreach ($snapshot['constraints'] as $con) {
                expect(str_starts_with((string) $con['table_name'], $parent.'_p'))->toBeFalse();
            }
            foreach ($snapshot['indexes'] as $idx) {
                expect(str_starts_with((string) $idx['tablename'], $parent.'_p'))->toBeFalse();
            }
        }

        $finalChildren = array_values(array_filter(
            $snapshots[array_key_last($snapshots)]['partitions'],
            static fn (array $p): bool => str_starts_with(preg_replace('/^public\./', '', (string) $p['child']), $parent.'_p'),
        ));
        expect($finalChildren)->toHaveCount(5);
    } finally {
        $pdo->exec("DROP TABLE IF EXISTS public.{$parent} CASCADE");
    }
});

test('AC-2 идемпотентность: projection_sha256, verify-schema.php --check и render() детерминированы и синхронизированы', function (): void {
    $inventory = loadSchemaInventory();
    $catalogSha = hash_file('sha256', base_path('tests/Support/ProcessCore/catalog.sql'));

    expect($inventory['provenance']['current']['projection_sha256'])->toBe($catalogSha)
        ->and(SchemaInventory::provenance($inventory)['projection_sha256'])->toBe($catalogSha);

    $renderA = SchemaInventory::render($inventory);
    $renderB = SchemaInventory::render($inventory);
    $document = (string) file_get_contents(base_path('docs/dev/process-schema.md'));

    expect($renderA)->toBe($renderB)
        ->and($document)->toContain($renderA);

    $runCheck = static function (): array {
        $process = new Process([PHP_BINARY, base_path('tests/Support/ProcessCore/verify-schema.php'), '--check']);
        $process->run();

        return [$process->getExitCode(), $process->getOutput(), $process->getErrorOutput()];
    };

    [$code1, $out1, $err1] = $runCheck();
    [$code2, $out2, $err2] = $runCheck();

    expect($code1)->toBe(0, $err1)
        ->and($code2)->toBe(0, $err2)
        ->and($out1)->toBe($out2)
        ->and(json_decode($out1, associative: true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['schema_inventory_violations' => []]);
});

test('домен discovery принимает только 64 строчные шестнадцатеричные цифры', function (): void {
    $digest = str_repeat('af', 32);
    expect(DB::scalar('SELECT ?::discovery.sha256', [$digest]))->toBe($digest);
    foreach ([strtoupper($digest), substr($digest, 1), $digest.'0', str_repeat('g', 64)] as $invalid) {
        expect(fn () => DB::transaction(static fn () => DB::scalar('SELECT ?::discovery.sha256', [$invalid])))
            ->toThrow(QueryException::class, '23514');
    }
});

test('пять флагов ЕИС допускают неизвестное значение без подстановки false', function (): void {
    $flags = ['anti_dumping_applied', 'bid_security_required', 'is_smp_only', 'performance_security_required', 'treasury_support'];
    expect(DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('table_name', 'prc_eis_details')
        ->where('data_type', 'boolean')
        ->whereIn('column_name', $flags)
        ->where('is_nullable', 'YES')
        ->whereNull('column_default')
        ->orderBy('column_name')
        ->pluck('column_name')->all())->toBe($flags);
});
