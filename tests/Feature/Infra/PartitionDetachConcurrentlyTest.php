<?php

declare(strict_types=1);

use App\Enums\Health\ReadinessCheckCode;
use App\Repositories\Storage\PartitionRepository;
use App\Services\Health\ApplicationReadiness;
use App\Services\Storage\PartitionMaintenanceService;
use App\Services\Storage\PartitionPreDropHook;
use App\Services\Storage\PreDropVerdict;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

trait UnwrappedPartitionDetachDatabase
{
    /** @var list<string> */
    protected array $connectionsToTransact = [];
}

uses(UnwrappedPartitionDetachDatabase::class);

test('detachPartitionConcurrently внутри открытой DB::transaction() бросает DomainException ДО отправки SQL в PostgreSQL', function () {
    $repository = new PartitionRepository;
    $sqlExecuted = [];

    DB::beforeExecuting(function (string $query) use (&$sqlExecuted): void {
        if (str_contains($query, 'DETACH PARTITION')) {
            $sqlExecuted[] = $query;
        }
    });

    expect(DB::transactionLevel())->toBe(0);

    expect(fn () => DB::transaction(static function () use ($repository): void {
        $repository->detachPartitionConcurrently('public.prc_events', 'public.prc_events_2025_01');
    }))->toThrow(DomainException::class, 'must run outside database transactions.');

    expect($sqlExecuted)->toBe([]);
});

test('реальный DETACH CONCURRENTLY на PG19 выполняется вне транзакции, не блокирует горячие вставки в сегодняшнюю партицию и удаляет старую', function () {
    $today = Carbon::now('UTC')->startOfDay();
    $oldDay = $today->copy()->subDays(5);
    $oldPartition = 'test_detach_live_'.$oldDay->format('Y_m_d');
    $todayPartition = 'test_detach_live_'.$today->format('Y_m_d');

    config(['database.connections.partition_hot_writer' => DB::connection()->getConfig()]);

    try {
        expect(DB::transactionLevel())->toBe(0);

        DB::statement(<<<'SQL'
            CREATE TABLE test_detach_live (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                payload text NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        $repository = new PartitionRepository;
        $repository->createDailyPartition('test_detach_live', $oldDay->toDateTimeImmutable());
        $repository->createDailyPartition('test_detach_live', $today->toDateTimeImmutable());

        DB::table('test_detach_live')->insert([
            'created_at' => $oldDay->copy()->addHours(2)->toIso8601String(),
            'payload' => 'expired-row',
        ]);

        // Второе соединение держит горячую транзакцию с вставкой в сегодняшнюю партицию.
        // Проверим, что DETACH CONCURRENTLY выполняется вне TX и не держит ACCESS EXCLUSIVE на родителе
        // при параллельных горячих вставках в другую партицию.
        $writer = DB::connection('partition_hot_writer');
        $writer->statement("SET lock_timeout = '2s'");
        $writer->table('test_detach_live')->insert([
            'created_at' => $today->copy()->addHour()->toIso8601String(),
            'payload' => 'hot-before-detach',
        ]);

        $hookCalls = [];
        $allowHook = new class($hookCalls) implements PartitionPreDropHook
        {
            /** @param list<array{parent: string, partition: string, tx: int}> $calls */
            public function __construct(public array &$calls) {}

            public function verifyAndPrepareBeforeDetach(
                string $parentTable,
                string $partitionName,
                DateTimeImmutable $from,
                DateTimeImmutable $to,
            ): PreDropVerdict {
                $this->calls[] = [
                    'parent' => $parentTable,
                    'partition' => $partitionName,
                    'tx' => DB::transactionLevel(),
                ];

                return PreDropVerdict::allow('verified');
            }
        };

        Config::set('partitioning.tables', [
            'test_detach_live' => [
                'column' => 'created_at',
                'interval' => 'daily',
                'premake' => 4,
                'retention_days' => 3,
                'keep_table' => false,
                'pre_drop_hook' => $allowHook,
            ],
        ]);

        $detachQueries = [];
        $detachTxLevels = [];
        DB::beforeExecuting(function (string $query) use (&$detachQueries, &$detachTxLevels, $writer, $today): void {
            if (str_contains($query, 'DETACH PARTITION') && str_contains($query, 'CONCURRENTLY')) {
                $detachQueries[] = $query;
                $detachTxLevels[] = DB::transactionLevel();

                // В момент запуска DETACH CONCURRENTLY параллельная вставка в сегодняшнюю партицию
                // с другого соединения не встречает ACCESS EXCLUSIVE блокировки.
                $writer->table('test_detach_live')->insert([
                    'created_at' => $today->copy()->addHours(2)->toIso8601String(),
                    'payload' => 'hot-during-detach',
                ]);
            }
        });

        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and($detachQueries)->toBe(["ALTER TABLE \"public\".\"test_detach_live\" DETACH PARTITION \"public\".\"{$oldPartition}\" CONCURRENTLY"])
            ->and($detachTxLevels)->toBe([0])
            ->and($hookCalls)->toHaveCount(1)
            ->and($hookCalls[0]['tx'])->toBe(0)
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeFalse()
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$todayPartition])->exists)->toBeTrue()
            ->and(DB::table('test_detach_live')->pluck('payload')->all())->toEqualCanonicalizing([
                'hot-before-detach',
                'hot-during-detach',
            ]);

        // premake >= 4 (сегодня + 4 дня вперёд)
        for ($i = 0; $i <= 4; $i++) {
            $name = 'test_detach_live_'.$today->copy()->addDays($i)->format('Y_m_d');
            expect(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$name])->exists)->toBeTrue();
        }
    } finally {
        DB::purge('partition_hot_writer');
        DB::statement('DROP TABLE IF EXISTS test_detach_live CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
    }
});

test('PartitionPreDropHook с вердиктом Block предотвращает DETACH и DROP просроченной партиции', function () {
    $today = Carbon::now('UTC')->startOfDay();
    $oldDay = $today->copy()->subDays(6);
    $oldPartition = 'test_detach_block_'.$oldDay->format('Y_m_d');

    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_detach_block (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        (new PartitionRepository)->createDailyPartition('test_detach_block', $oldDay->toDateTimeImmutable());

        $blockingHook = new class implements PartitionPreDropHook
        {
            public function verifyAndPrepareBeforeDetach(
                string $parentTable,
                string $partitionName,
                DateTimeImmutable $from,
                DateTimeImmutable $to,
            ): PreDropVerdict {
                return PreDropVerdict::block('unpublished_rows_present');
            }
        };

        Config::set('partitioning.tables', [
            'test_detach_block' => [
                'column' => 'created_at',
                'interval' => 'daily',
                'premake' => 4,
                'retention_days' => 2,
                'keep_table' => false,
                'pre_drop_hook' => $blockingHook,
            ],
        ]);

        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeTrue()
            ->and((new PartitionRepository)->isPartitionAttached('test_detach_block', $oldPartition))->toBeTrue();
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_detach_block CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
    }
});

test('исключение в PartitionPreDropHook не отцепляет и не удаляет партицию и освобождает advisory lock', function () {
    $today = Carbon::now('UTC')->startOfDay();
    $oldDay = $today->copy()->subDays(6);
    $oldPartition = 'test_detach_throw_'.$oldDay->format('Y_m_d');

    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_detach_throw (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        (new PartitionRepository)->createDailyPartition('test_detach_throw', $oldDay->toDateTimeImmutable());

        $throwingHook = new class implements PartitionPreDropHook
        {
            public function verifyAndPrepareBeforeDetach(
                string $parentTable,
                string $partitionName,
                DateTimeImmutable $from,
                DateTimeImmutable $to,
            ): PreDropVerdict {
                throw new RuntimeException('pre_drop_check_failed');
            }
        };

        Config::set('partitioning.tables', [
            'test_detach_throw' => [
                'column' => 'created_at',
                'interval' => 'daily',
                'premake' => 4,
                'retention_days' => 2,
                'keep_table' => false,
                'pre_drop_hook' => $throwingHook,
            ],
        ]);

        expect(fn () => Artisan::call('partitions:maintain'))
            ->toThrow(RuntimeException::class, 'pre_drop_check_failed');

        expect(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeTrue()
            ->and((new PartitionRepository)->isPartitionAttached('test_detach_throw', $oldPartition))->toBeTrue();

        // Advisory lock должен быть освобождён в finally.
        $service = new PartitionMaintenanceService;
        expect($service->acquireAdvisoryLock())->toBeTrue();
        $service->releaseAdvisoryLock();
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_detach_throw CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
    }
});

test('повторный partitions:maintain идемпотентно подхватывает уже detached-партицию после прерванного прогона', function () {
    $today = Carbon::now('UTC')->startOfDay();
    $oldDay = $today->copy()->subDays(7);
    $oldPartition = 'test_detach_orphan_'.$oldDay->format('Y_m_d');

    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_detach_orphan (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        $repository = new PartitionRepository;
        $repository->createDailyPartition('test_detach_orphan', $oldDay->toDateTimeImmutable());

        // Имитируем падение процесса сразу после DETACH CONCURRENTLY и до DROP TABLE.
        $repository->detachPartitionConcurrently('public.test_detach_orphan', 'public.'.$oldPartition);

        expect($repository->isPartitionAttached('test_detach_orphan', $oldPartition))->toBeFalse()
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeTrue();

        $seenByHook = [];
        $allowHook = new class($seenByHook) implements PartitionPreDropHook
        {
            /** @param list<string> $seen */
            public function __construct(public array &$seen) {}

            public function verifyAndPrepareBeforeDetach(
                string $parentTable,
                string $partitionName,
                DateTimeImmutable $from,
                DateTimeImmutable $to,
            ): PreDropVerdict {
                $this->seen[] = $partitionName;

                return PreDropVerdict::allow();
            }
        };

        Config::set('partitioning.tables', [
            'test_detach_orphan' => [
                'column' => 'created_at',
                'interval' => 'daily',
                'premake' => 4,
                'retention_days' => 3,
                'keep_table' => false,
                'pre_drop_hook' => $allowHook,
            ],
        ]);

        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and($seenByHook)->toBe(['public.'.$oldPartition])
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeFalse();

        // Повторный запуск абсолютно идемпотентен.
        expect(Artisan::call('partitions:maintain'))->toBe(0);
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_detach_orphan CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
    }
});

test('два параллельных запуска partitions:maintain сериализуются session-level advisory lock без падения', function () {
    $today = Carbon::now('UTC')->startOfDay();
    $oldDay = $today->copy()->subDays(5);
    $oldPartition = 'test_detach_lock_'.$oldDay->format('Y_m_d');

    $cfg = config('database.connections.pgsql');
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $cfg['host'], $cfg['port'], $cfg['database']);
    $holderPdo = new PDO($dsn, (string) $cfg['username'], (string) $cfg['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_detach_lock (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        (new PartitionRepository)->createDailyPartition('test_detach_lock', $oldDay->toDateTimeImmutable());

        Config::set('partitioning.tables', [
            'test_detach_lock' => [
                'column' => 'created_at',
                'interval' => 'daily',
                'premake' => 4,
                'retention_days' => 2,
                'keep_table' => false,
            ],
        ]);

        $lockStmt = $holderPdo->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0))');
        $lockStmt->execute([PartitionMaintenanceService::ADVISORY_LOCK_KEY]);
        expect((bool) $lockStmt->fetchColumn())->toBeTrue();

        // Пока другой процесс держит lock, второй запуск штатно пропускает работу без падения.
        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeTrue();

        $unlockStmt = $holderPdo->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))');
        $unlockStmt->execute([PartitionMaintenanceService::ADVISORY_LOCK_KEY]);

        // После освобождения lock команда штатно снимает старую партицию.
        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeFalse();
    } finally {
        try {
            $unlock = $holderPdo->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))');
            $unlock->execute([PartitionMaintenanceService::ADVISORY_LOCK_KEY]);
        } catch (Throwable) {
        }
        DB::statement('DROP TABLE IF EXISTS test_detach_lock CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
    }
});

test('daily таблица после partitions:maintain на 1-м числе месяца возвращает READY в ApplicationReadiness', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-01 00:05:00 UTC'));

    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_detach_daily_ready (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        Config::set('partitioning.tables', [
            'test_detach_daily_ready' => [
                'column' => 'created_at',
                'interval' => 'daily',
                'premake' => 4,
            ],
        ]);

        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and(app(ApplicationReadiness::class)->check(only: [ReadinessCheckCode::Database])[0]->passed)->toBeTrue();
    } finally {
        Carbon::setTestNow();
        DB::statement('DROP TABLE IF EXISTS test_detach_daily_ready CASCADE');
    }
});
