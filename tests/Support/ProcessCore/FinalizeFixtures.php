<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\HandlerFaultEvidence;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\LockedPrefix;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Barrier;

/**
 * Fixture finalize/lease.
 * revoke() — контролируемая generation revocation под тем же полным prefix, а не fake recovery
 * evidence. Raw SQL лишь моделирует ход времени (истёкший lease, наступивший due). Barriers
 * упорядочивают реальные PostgreSQL connections без sleep: holder держит locks своей операции до
 * тех пор, пока другой backend реально не ждёт lock.
 */
final class FinalizeFixtures
{
    // После партиционирования уникальность entity_seq зависит ещё и от occurred_at.
    // Отклоняем только новый переход этого work в deferred на уровне PostgreSQL.
    public static function expectJournalRollback(WorkId $work, callable $finish): void
    {
        $id = DB::connection()->getPdo()->quote($work->value->value);
        DB::statement("ALTER TABLE prc_process_transitions ADD CONSTRAINT fixture_reject_deferred
            CHECK (work_id <> {$id} OR new_state <> 'deferred') NOT VALID");
        try {
            expect($finish)->toThrow(QueryException::class, 'fixture_reject_deferred');
        } finally {
            DB::statement('ALTER TABLE prc_process_transitions DROP CONSTRAINT fixture_reject_deferred');
        }
    }

    /** Ключ session advisory lock, которым holder сигнализирует «мои locks взяты». */
    public const int SIGNAL = 818_001;

    /**
     * Authority rows, fixture handlers и finalization binding stages.
     *
     * @param  list<StageCode>  $stages
     * @param  array<string, array<string, int>>  $lanes
     * @return array<string, FixtureStageResultRepository>
     */
    public static function authority(array $stages, array $lanes = []): array
    {
        ExecutionFixtures::authority($stages, $lanes);
        $repositories = [];
        foreach ($stages as $stage) {
            $repositories[$stage->value] = self::bind($stage);
        }

        return $repositories;
    }

    /** In-memory registry binding stage этого PHP процесса (нужен и в workers). */
    public static function bind(StageCode $stage): FixtureStageResultRepository
    {
        ExecutionFixtures::registerHandler($stage);
        $repository = new FixtureStageResultRepository;
        app(StageRegistry::class)->bindFinalization($stage, new FixtureStagePayloadCodec($stage), $repository);

        return $repository;
    }

    /** Admission parent lane и claim текущей delivery: lease живого owner. */
    public static function running(WorkId $work): ExecutionLease
    {
        $stage = StageCode::from((string) DB::table('prc_process_work')->where('id', $work->value->value)->value('stage'));
        app(WorkFeeder::class)->tick(app(ProcessPolicy::class)->parentLane($stage));
        $result = app(WorkStoreRepository::class)->claim($work, ExecutionFixtures::delivery($work));

        return $result->lease ?? throw new \LogicException('Fixture work was not claimed: '.$result->status->value);
    }

    /** Deferred work, чей due наступил (ход времени), снова admitted и claimed. */
    public static function rerun(WorkId $work): ExecutionLease
    {
        DB::update("UPDATE prc_process_work SET due_at = clock_timestamp() - interval '1 second' WHERE id = ? AND state = 'deferred'", [$work->value->value]);

        return self::running($work);
    }

    /**
     * DB lease истёк (ход времени); recovery ещё не пришла. Запас 10 s перекрывает 2 s margin
     * candidate selector настоящего RecoveryReconciler (lease_until < now − 2 s).
     */
    public static function expire(WorkId $work, int $seconds = 10): void
    {
        DB::update("UPDATE prc_process_work SET lease_until = clock_timestamp() - make_interval(secs => ?) WHERE id = ? AND state = 'running'", [$seconds, $work->value->value]);
    }

    /** Содержимое hash immutable input work для provider plan fixtures. */
    public static function inputHash(WorkId $work): ContentHash
    {
        $row = LedgerRow::one("SELECT encode(input_hash, 'hex') AS hash FROM prc_process_work WHERE id = ?", [$work->value->value])
            ?? throw new \LogicException('Fixture work is missing.');

        return new ContentHash($row->string('hash'));
    }

    /**
     * Контролируемая generation revocation под полным prefix control → handler → capacity →
     * subject → work: recovery истёкшего lease (→ ready, attempt interrupted) либо hard cancel
     * (→ cancelled). Terminal work не переписывается; renewed lease recovery не трогает.
     */
    public static function revoke(WorkId $work, bool $cancel = false): bool
    {
        $authority = app(AuthorityRepository::class);
        $snapshot = $authority->readAuthoritySnapshot($work);
        if (! $snapshot instanceof AuthoritySnapshot) {
            throw new \LogicException('Fixture work has no authority snapshot.');
        }

        return app(ProcessTransaction::class)->run(static function () use ($authority, $snapshot, $work, $cancel): bool {
            $prefix = $authority->lockPrefix($snapshot, skipLockedWork: false);
            if (! $prefix instanceof LockedPrefix) {
                throw new \LogicException('Fixture revocation could not lock the full prefix.');
            }
            if ($prefix->work->string('state') !== 'running' || (! $cancel && ! $prefix->work->bool('lease_expired'))) {
                return false;
            }
            $state = $cancel ? 'cancelled' : 'ready';
            $row = LedgerRow::one(
                "UPDATE prc_process_work
                 SET state = ?, reason_code = ?, generation = generation + 1, owner_token = NULL, lease_until = NULL,
                     checkpoint = CASE WHEN ?::int = 1 THEN NULL ELSE checkpoint END,
                     checkpoint_schema_version = CASE WHEN ?::int = 1 THEN NULL ELSE checkpoint_schema_version END,
                     infrastructure_interruptions = infrastructure_interruptions + ?, transition_seq = transition_seq + 1,
                     updated_at = clock_timestamp()
                 WHERE id = ? AND generation = ? AND state = 'running'
                 RETURNING generation, transition_seq",
                [$state, $cancel ? 'cancelled' : null, (int) $cancel, (int) $cancel, $cancel ? 0 : 1, $work->value->value, $prefix->work->int('generation')],
            ) ?? throw new \LogicException('Fixture revocation fence did not match.');
            DB::update(
                'UPDATE prc_process_attempts SET finished_at = clock_timestamp(), terminal_kind = ? WHERE work_id = ? AND generation = ? AND finished_at IS NULL',
                [$cancel ? 'cancelled' : 'interrupted', $work->value->value, $prefix->work->int('generation')],
            );
            if ($prefix->group !== null) {
                app(WorkStoreRepository::class)->releaseGroupLocked($prefix->group, count($prefix->members), $cancel ? 'cancelled' : 'lease_recovery');
            }
            app(TransitionRepository::class)->recordWork(new TransitionData(
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
                entityId: $work->value,
                entitySeq: $row->int('transition_seq'),
                previousState: 'running',
                newState: $state,
                reasonCode: $cancel ? 'cancelled' : 'lease_recovery',
                actor: $cancel ? ActorKind::Operator : ActorKind::Reconciler,
                generation: $row->int('generation'),
            ));

            return true;
        });
    }

    public static function succeeded(StageCode $stage, string $key): StageSucceeded
    {
        return new StageSucceeded(new FixtureStageResult(new ArtifactRef('fixture', 'results/'.$key, LedgerFixtures::hash('result:'.$key)), $stage));
    }

    public static function fault(string $site): HandlerFaultEvidence
    {
        return new HandlerFaultEvidence(LedgerFixtures::hash('fault:'.$site), \LogicException::class);
    }

    /** Lease для передачи в worker process (scalar boundary тестов, не queue payload). */
    public static function export(ExecutionLease $lease): string
    {
        return base64_encode(serialize($lease));
    }

    public static function import(string $lease): ExecutionLease
    {
        $value = unserialize(base64_decode($lease, true) ?: '', ['allowed_classes' => true]);

        return $value instanceof ExecutionLease ? $value : throw new \LogicException('Invalid exported lease.');
    }

    /**
     * Barrier holder: операция внутри открытой tx держит свои locks; сигнал; commit только когда
     * нужный contender реально ждёт lock именно этой holder-сессии.
     *
     * @template T
     *
     * @param  \Closure(): T  $operation
     * @return T
     */
    public static function holdUntilWaiter(\Closure $operation, int $signal = self::SIGNAL, ?string $waiterApplicationName = null): mixed
    {
        DB::beginTransaction();
        try {
            $result = $operation();
            $holderPid = LedgerRow::one('SELECT pg_backend_pid() AS pid')?->int('pid')
                ?? throw new \LogicException('Could not resolve holder backend PID.');
            $expectedWaiter = $waiterApplicationName ?? self::waiterApplicationName($signal, $holderPid);
            DB::selectOne('SELECT pg_advisory_xact_lock(?)', [$signal]);
            self::await(static function () use ($holderPid, $expectedWaiter): bool {
                DB::selectOne('SELECT pg_stat_clear_snapshot()');

                return (LedgerRow::one(
                    'SELECT count(*) AS waiting FROM pg_stat_activity
                     WHERE datname = current_database()
                       AND pid <> ?
                       AND application_name = ?
                       AND ? = ANY(pg_blocking_pids(pid))',
                    [$holderPid, $expectedWaiter, $holderPid],
                )?->int('waiting') ?? 0) > 0;
            });
            DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        return $result;
    }

    /**
     * Barrier waiter: операция стартует только после сигнала holder и потому ждёт его locks.
     *
     * @template T
     *
     * @param  \Closure(): T  $operation
     * @return T
     */
    public static function afterHolder(\Closure $operation, int $signal = self::SIGNAL, ?string $applicationName = null): mixed
    {
        $holderPid = null;
        self::await(static function () use ($signal, &$holderPid): bool {
            $row = LedgerRow::one(
                "SELECT pid FROM pg_locks
                 WHERE locktype = 'advisory'
                   AND database = (SELECT oid FROM pg_database WHERE datname = current_database())
                   AND classid = 0
                   AND objid = ?
                   AND objsubid = 1
                   AND granted
                 LIMIT 1",
                [$signal],
            );
            if ($row === null) {
                return false;
            }
            $holderPid = $row->int('pid');

            return true;
        });

        $previousApplicationName = (string) (LedgerRow::one("SELECT current_setting('application_name') AS name")?->string('name') ?? '');
        $waiterApplicationName = $applicationName ?? self::waiterApplicationName($signal, $holderPid);
        LedgerRow::one("SELECT set_config('application_name', ?, false)", [$waiterApplicationName]);
        try {
            return $operation();
        } finally {
            if (DB::connection()->transactionLevel() === 0) {
                DB::selectOne("SELECT set_config('application_name', ?, false)", [$previousApplicationName]);
            }
        }
    }

    private static function waiterApplicationName(int $signal, int $holderPid): string
    {
        return sprintf('finalize-waiter:%d:%d', $signal, $holderPid);
    }

    /** @param \Closure(): bool $condition */
    private static function await(\Closure $condition): void
    {
        $deadline = hrtime(true) + Barrier::nanoseconds();
        while (! $condition()) {
            if (hrtime(true) > $deadline) {
                throw new \RuntimeException('Process barrier timed out.');
            }
            usleep(5_000);
        }
    }
}
