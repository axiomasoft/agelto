<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Execution\DeliveryEnvelope;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\DeliveryOutcome;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkRunner;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('delivery-and-daemon-lifecycle', 'claim-recovery-and-invariants');

/*
 * Multi-step database failure scenarios around one delivery: the handler hits contention or a lost
 * connection, the work is released or recovered, and a later delivery finishes it without spending
 * the handler-fault budget on database trouble.
 */

function dbScenarioHandler(): object
{
    FinalizeFixtures::authority([StageCode::Listing]);
    $handler = new class implements StageHandler
    {
        public int $calls = 0;

        public ?Closure $behavior = null;

        public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
        {
            $this->calls++;

            return $this->behavior !== null
                ? ($this->behavior)($input, $execution)
                : FinalizeFixtures::succeeded(StageCode::Listing, 'delivered');
        }
    };
    app(StageRegistry::class)->bindHandler(StageCode::Listing, $handler);

    return $handler;
}

function dbScenarioAdmitted(): WorkId
{
    $work = ExecutionFixtures::listingWork();
    app(WorkFeeder::class)->tick('acquisition');

    return $work;
}

function dbScenarioEnvelope(WorkId $work): DeliveryEnvelope
{
    return DeliveryEnvelope::fromScalars($work->value->value, ExecutionFixtures::delivery($work)->value, LedgerFixtures::uuid()->value, 1);
}

function dbScenarioWork(WorkId $work): object
{
    return DB::table('prc_process_work')->where('id', $work->value->value)->first(['state', 'reason_code', 'item_failures']);
}

/** The next statement reading prc_process_work fails with the given SQLSTATE and driver message. */
function dbScenarioFailNextWorkRead(string $sqlState, string $message = 'simulated'): void
{
    $armed = true;
    DB::beforeExecuting(function (string $query, array $bindings) use (&$armed, $sqlState, $message): void {
        if (! $armed || ! str_contains($query, 'FROM prc_process_work')) {
            return;
        }
        $armed = false;
        $driver = new PDOException("SQLSTATE[{$sqlState}]: {$message}");
        $driver->errorInfo = [$sqlState, 7, $message];

        throw new QueryException('pgsql', $query, $bindings, $driver);
    });
}

/** Time passes: the deferral is due and the feeder admits the work again. */
function dbScenarioDue(WorkId $work): void
{
    DB::update("UPDATE prc_process_work SET due_at = clock_timestamp() - interval '1 second' WHERE id = ?", [$work->value->value]);
    app(WorkFeeder::class)->tick('acquisition');
}

test('сценарий: дедлоки в обработчике сверх бюджета ошибок откладывают работу без расхода бюджета, затем она завершается', function (): void {
    $handler = dbScenarioHandler();
    $deadlocks = 4; // больше max_handler_faults_per_work_version (3): бюджет бы исчерпался
    $handler->behavior = static function () use (&$deadlocks): StageOutcome {
        if ($deadlocks-- > 0) {
            dbScenarioFailNextWorkRead('40P01');
            DB::selectOne('SELECT id FROM prc_process_work LIMIT 1');
        }

        return FinalizeFixtures::succeeded(StageCode::Listing, 'after-deadlocks');
    };
    $work = dbScenarioAdmitted();

    for ($delivery = 1; $delivery <= 4; $delivery++) {
        expect(app(WorkRunner::class)->runDelivery(dbScenarioEnvelope($work)))->toBe(DeliveryOutcome::Executed)
            ->and([dbScenarioWork($work)->state, dbScenarioWork($work)->reason_code, dbScenarioWork($work)->item_failures])
            ->toBe(['deferred', 'dependency_unavailable', 0]);
        dbScenarioDue($work);
    }

    expect(app(WorkRunner::class)->runDelivery(dbScenarioEnvelope($work)))->toBe(DeliveryOutcome::Executed)
        ->and(dbScenarioWork($work)->state)->toBe('succeeded')
        ->and($handler->calls)->toBe(5)
        ->and(DB::table('prc_process_attempts')->where('work_id', $work->value->value)->whereNotNull('fault_signature')->count())->toBe(0);
});

test('сценарий: обрыв соединения в обработчике оставляет работу running, recovery возвращает её, повтор завершается', function (): void {
    $handler = dbScenarioHandler();
    $handler->behavior = static function (): never {
        dbScenarioFailNextWorkRead('HY000');
        DB::selectOne('SELECT id FROM prc_process_work LIMIT 1');
        throw new LogicException('Expected injected database failure.');
    };
    $work = dbScenarioAdmitted();

    // HY000 без текста о потере соединения — дефект, а не отказ БД: расходует бюджет.
    expect(app(WorkRunner::class)->runDelivery(dbScenarioEnvelope($work)))->toBe(DeliveryOutcome::Executed)
        ->and([dbScenarioWork($work)->state, dbScenarioWork($work)->reason_code])->toBe(['deferred', 'handler_fault']);

    dbScenarioDue($work);
    $handler->behavior = static function (): never {
        dbScenarioFailNextWorkRead('HY000', 'General error: 7 server closed the connection unexpectedly');
        DB::selectOne('SELECT id FROM prc_process_work LIMIT 1');
        throw new LogicException('Expected injected database failure.');
    };
    expect(app(WorkRunner::class)->runDelivery(dbScenarioEnvelope($work)))->toBe(DeliveryOutcome::DependencyUnavailable)
        ->and(dbScenarioWork($work)->state)->toBe('running');

    // Lease истёк, recovery возвращает работу в очередь со следующим поколением; повтор успешен.
    FinalizeFixtures::expire($work);
    expect(app(RecoveryReconciler::class)->recoverExpiredRunning())->toBe(1);
    $handler->behavior = null;
    app(WorkFeeder::class)->tick('acquisition');
    expect(app(WorkRunner::class)->runDelivery(dbScenarioEnvelope($work)))->toBe(DeliveryOutcome::Executed)
        ->and(dbScenarioWork($work)->state)->toBe('succeeded')
        ->and(DB::table('prc_process_attempts')->where('work_id', $work->value->value)->whereNotNull('fault_signature')->count())->toBe(1);
});
