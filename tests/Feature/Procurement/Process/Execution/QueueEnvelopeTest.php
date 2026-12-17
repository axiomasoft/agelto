<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Execution\WorkWake;
use App\Dto\Procurement\Process\Primitives\DeliveryGeneration;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Jobs\Procurement\Process\ExecuteWorkJob;
use App\Repositories\Procurement\Ai\Execution\ExtractionQueueGroup;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Procurement\Process\Contracts\WorkQueueGroup;
use App\Services\Procurement\Process\Contracts\WorkWakePublisher;
use App\Services\Procurement\Process\Daemons\DaemonLoop;
use App\Services\Procurement\Process\Daemons\DaemonPolicy;
use App\Services\Procurement\Process\Daemons\FeederDaemon;
use App\Services\Procurement\Process\Daemons\RelayDaemon;
use App\Services\Procurement\Process\Execution\QueueWorkWakePublisher;
use App\Services\Procurement\Process\Execution\StageQueueMap;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('delivery-and-daemon-lifecycle', 'daemon-reconciliation');

/** Маршруты очередей стадий: connection, queue, job timeout, Horizon timeout, retry_after, lease. */
const ENVELOPE_ROUTES = [
    'listing' => ['process_long', 'process-listing', 260, 280, 390, 420],
    'detail' => ['process_short', 'process-acquisition', 110, 120, 210, 240],
    'status_refresh' => ['process_short', 'process-acquisition', 110, 120, 210, 240],
    'download' => ['process_download', 'process-download', 360, 380, 420, 480],
    'prepare' => ['process_long', 'process-prepare', 260, 340, 390, 420],
    'screening' => ['process_ai', 'process-ai', 400, 420, 480, 540],
    'extraction' => ['process_ai', 'process-ai', 400, 420, 480, 540],
    'publication' => ['process_short', 'process-publication', 110, 180, 210, 240],
];

function envelopeMapFailure(): ?InvalidArgumentException
{
    try {
        new StageQueueMap(app(ProcessPolicy::class), app('config'));
    } catch (InvalidArgumentException $failure) {
        return $failure;
    }

    return null;
}

/** Publisher boundary: запоминает wake; опционально падает до publish (Redis недоступен). */
function envelopePublisher(?Throwable $failure = null, ?Closure $afterPublish = null): object
{
    $publisher = new class($failure, $afterPublish) implements WorkWakePublisher
    {
        /** @var list<WorkWake> */
        public array $published = [];

        public function __construct(public ?Throwable $failure, private readonly ?Closure $afterPublish) {}

        public function publish(WorkWake $wake): void
        {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->published[] = $wake;
            if ($this->afterPublish !== null) {
                ($this->afterPublish)($wake);
            }
        }
    };
    app()->instance(WorkWakePublisher::class, $publisher);

    return $publisher;
}

/** Реальный feeder tick: listing work admitted с work_wake outbox (dispatch generation 1). */
function envelopeAdmitted(): WorkId
{
    ExecutionFixtures::authority([StageCode::Listing]);
    $work = ExecutionFixtures::listingWork();
    app(WorkFeeder::class)->tick('acquisition');
    expect(ExecutionFixtures::work($work)->state)->toBe('admitted');

    return $work;
}

function envelopeWakeRow(WorkId $work): object
{
    return DB::table('prc_process_outbox')->where('dedup_key', 'wake:'.$work->value->value.':1')->sole();
}

/** Raw work_wake: моделирует сообщение иной версии кода (relay не умеет его исполнить). */
function envelopeRawWake(string $payload, int $schemaVersion = 1): string
{
    $id = LedgerFixtures::uuid()->value;
    DB::table('prc_process_outbox')->insert([
        'message_id' => $id, 'dedup_key' => 'wake:raw-'.$id, 'kind' => 'work_wake', 'payload' => $payload,
        'payload_schema_version' => $schemaVersion, 'available_at' => DB::raw('clock_timestamp()'),
    ]);

    return $id;
}

test('StageQueueMap проверяет маршруты очередей и цепочку slice < job < Horizon < retry_after < lease каждой stage', function (): void {
    $map = app(StageQueueMap::class);
    $values = array_map(static fn (StageCode $code): string => $code->value, StageCode::cases());
    sort($values);
    $tabled = array_keys(ENVELOPE_ROUTES);
    sort($tabled);

    expect($tabled)->toBe($values)->and($map->routes())->toHaveCount(count($values));
    foreach (StageCode::cases() as $code) {
        $route = $map->forStage($code);
        expect([$route->connection, $route->queue, $route->jobTimeout, $route->horizonTimeout, $route->retryAfter, $route->leaseSeconds])
            ->toBe(ENVELOPE_ROUTES[$code->value], $code->value)
            ->and($route->sliceSeconds)->toBeLessThan($route->jobTimeout);
    }
    // Default redis connection и supervisor-1 остаются для notifications/mail, Process их не занимает.
    foreach ($map->routes() as $route) {
        expect($route->connection)->not->toBe('redis')->and($route->queue)->not->toBe('default');
    }
});

test('StageQueueMap отвергает расхождение конфигурации с ключом config, а не подставляет default', function (): void {
    expect(envelopeMapFailure())->toBeNull();

    // retry_after не выше Horizon timeout: Redis вернул бы ещё работающий job второму воркеру.
    config()->set('queue.connections.process_short.retry_after', 180);
    expect(envelopeMapFailure()?->getMessage())->toContain('Invalid process queue map: process.queues.');
    config()->set('queue.connections.process_short.retry_after', 210);

    // lease короче retry_after.
    config()->set('process.stages.detail.lease', 200);
    expect(envelopeMapFailure()?->getMessage())->toBe('Invalid process queue map: process.queues.detail');
    config()->set('process.stages.detail.lease', 240);

    // stage без маршрута.
    $queues = config('process.queues');
    unset($queues['download']);
    config()->set('process.queues', $queues);
    expect(envelopeMapFailure()?->getMessage())->toBe('Invalid process queue map: process.queues.download');
});

test('StageQueueMap отвергает отсутствующий или неоднозначный Horizon supervisor connection+queue и нестрогий tries', function (): void {
    config()->set('horizon.defaults.supervisor-process-ai.queue', ['other-queue']);
    $missing = envelopeMapFailure();
    expect($missing?->getMessage())->toBe('Invalid process queue map: process.queues.screening')
        ->and($missing?->getPrevious()?->getMessage())->toContain('horizon.defaults supervisor of process_ai:process-ai');
    config()->set('horizon.defaults.supervisor-process-ai.queue', ['process-ai']);

    config()->set('horizon.defaults.supervisor-process-ai.tries', 3);
    expect(envelopeMapFailure()?->getPrevious()?->getMessage())->toContain('timeout/tries');
});

test('QueueWorkWakePublisher кладёт job на connection+queue карты и назначает public timeout до push', function (): void {
    foreach (StageCode::cases() as $code) {
        $route = app(StageQueueMap::class)->forStage($code);
        $captured = null;
        $queue = Mockery::mock(QueueContract::class);
        $queue->shouldReceive('pushOn')->once()->withArgs(function (string $name, ExecuteWorkJob $job) use ($route, &$captured): bool {
            $captured = $job;

            return $name === $route->queue;
        });
        $factory = Mockery::mock(QueueFactory::class);
        $factory->shouldReceive('connection')->once()->with($route->connection)->andReturn($queue);

        (new QueueWorkWakePublisher(app(StageQueueMap::class), $factory))->publish(
            new WorkWake(new WorkId(LedgerFixtures::uuid()), new DeliveryGeneration(4), LedgerFixtures::uuid(), 1, $code),
        );

        expect($captured)->toBeInstanceOf(ExecuteWorkJob::class)
            ->and($captured->timeout)->toBe($route->jobTimeout)
            ->and([$captured->dispatchGeneration, $captured->queueSchemaVersion])->toBe([4, 1]);
    }
});

test('actual serialized Laravel payload: public timeout, одна попытка, ни моделей ни credentials и ни retry middleware', function (): void {
    foreach (StageCode::cases() as $code) {
        $route = app(StageQueueMap::class)->forStage($code);
        $job = new ExecuteWorkJob(LedgerFixtures::uuid()->value, 7, LedgerFixtures::uuid()->value, 1);
        $job->timeout = $route->jobTimeout;
        $queue = app('queue')->connection($route->connection);
        $json = (new ReflectionMethod($queue, 'createPayload'))->invoke($queue, $job, $route->queue);
        $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $command = unserialize($payload['data']['command'], ['allowed_classes' => [ExecuteWorkJob::class]]);

        // Laravel читает public $timeout и кладёт в payload; метод timeout() не участвует.
        expect($payload['timeout'])->toBe($route->jobTimeout, $code->value)
            ->and([$payload['maxTries'], $payload['maxExceptions'], $payload['failOnTimeout']])->toBe([1, 1, true])
            ->and([$payload['backoff'], $payload['retryUntil'], $payload['delay'], $payload['deleteWhenMissingModels']])->toBe([null, null, null, false])
            ->and($payload['data']['commandName'])->toBe(ExecuteWorkJob::class)
            ->and($command)->toBeInstanceOf(ExecuteWorkJob::class)
            ->and([$command->workId, $command->dispatchGeneration, $command->timeout])->toBe([$job->workId, 7, $route->jobTimeout])
            ->and($payload['data']['command'])->not->toContain('App\\Models')->not->toContain('password')
            ->and(strlen($json))->toBeLessThan(2048)
            // Connection retry_after этой же карты покрывает Horizon timeout и job timeout.
            ->and((int) config('queue.connections.'.$route->connection.'.retry_after'))->toBe($route->retryAfter)
            ->and($route->retryAfter)->toBeGreaterThan($route->jobTimeout);
    }
});

test('ExecuteWorkJob — только delivery: нет методов retry/timeout, middleware и unique-семантики', function (): void {
    $forbidden = ['timeout', 'tries', 'backoff', 'retryUntil', 'middleware', 'uniqueId', 'uniqueFor'];

    expect(array_filter($forbidden, static fn (string $method): bool => method_exists(ExecuteWorkJob::class, $method)))->toBe([])
        ->and((new ReflectionProperty(ExecuteWorkJob::class, 'timeout'))->isPublic())->toBeTrue()
        ->and(array_intersect(array_values(class_implements(ExecuteWorkJob::class)), [
            ShouldBeUnique::class, ShouldBeUniqueUntilProcessing::class,
        ]))->toBe([])
        ->and((string) file_get_contents(app_path('Jobs/Procurement/Process/ExecuteWorkJob.php')))->not->toMatch('/->(release|delay|backoff|retryUntil|chain)\(/')
        ->and((new ExecuteWorkJob(LedgerFixtures::uuid()->value, 1, LedgerFixtures::uuid()->value))->middleware)->toBe([]);
});

test('relay claim-ит только work_wake, публикует wake и помечает его published тем же token', function (): void {
    $work = envelopeAdmitted();
    $feederWake = LedgerFixtures::uuid();
    app(OutboxRepository::class)->enqueueFeederWake($feederWake, 'acquisition');
    $publisher = envelopePublisher();

    $tick = app(RelayDaemon::class)->tick();
    $wake = envelopeWakeRow($work);

    expect($tick->processed)->toBe(1)->and($tick->errorCode)->toBeNull()
        ->and($publisher->published)->toHaveCount(1)
        ->and([$publisher->published[0]->workId->value->value, $publisher->published[0]->dispatchGeneration->value, $publisher->published[0]->stage])
        ->toBe([$work->value->value, 1, StageCode::Listing])
        ->and($publisher->published[0]->messageId->value)->toBe($wake->message_id)
        ->and([$wake->published_at !== null, $wake->claim_token, $wake->claim_until, $wake->attempts])->toBe([true, null, null, 1])
        // Чужие kind не затронуты: ни claim, ни attempts.
        ->and(DB::table('prc_process_outbox')->whereIn('kind', ['feeder_wake', 'projection'])->whereNotNull('published_at')->count())->toBe(0)
        ->and(DB::table('prc_process_outbox')->whereIn('kind', ['feeder_wake', 'projection'])->where(fn ($query) => $query->whereNotNull('claim_token')->orWhere('attempts', '>', 0))->count())->toBe(0);

    // Повторный tick ничего не публикует: published_at — единственный признак завершённой доставки.
    expect(app(RelayDaemon::class)->tick()->processed)->toBe(0)->and($publisher->published)->toHaveCount(1);
});

test('publish-before-mark: перехваченный claim даёт duplicate delivery, чужой mark невозможен, outbox остаётся одной строкой', function (): void {
    $work = envelopeAdmitted();
    $takeover = LedgerFixtures::uuid()->value;
    // Relay A опубликовал, но до mark его claim перехватил relay B (новый token, claim ещё жив).
    $first = envelopePublisher(afterPublish: function () use ($takeover): void {
        DB::update(
            "UPDATE prc_process_outbox SET claim_token = ?, claim_until = clock_timestamp() + interval '30 seconds' WHERE kind = 'work_wake'",
            [$takeover],
        );
    });
    $tickA = app(RelayDaemon::class)->tick();
    $afterA = envelopeWakeRow($work);

    expect($first->published)->toHaveCount(1)
        // Mark A отвергнут: token не совпал, сообщение осталось unpublished под claim B.
        ->and($tickA->processed)->toBe(0)
        ->and([$afterA->published_at, $afterA->claim_token])->toBe([null, $takeover]);

    // Claim B истёк до его publish: следующий consumer забирает сообщение заново и публикует duplicate.
    DB::update("UPDATE prc_process_outbox SET claim_until = clock_timestamp() - interval '1 second' WHERE kind = 'work_wake'");
    $second = envelopePublisher();
    $tickB = app(RelayDaemon::class)->tick();
    $afterB = envelopeWakeRow($work);

    expect($tickB->processed)->toBe(1)
        ->and($second->published)->toHaveCount(1)
        ->and([$second->published[0]->messageId->value, $second->published[0]->dispatchGeneration->value])
        ->toBe([$first->published[0]->messageId->value, $first->published[0]->dispatchGeneration->value])
        ->and([$afterB->published_at !== null, $afterB->claim_token, $afterB->attempts])->toBe([true, null, 2])
        ->and(DB::table('prc_process_outbox')->where('dedup_key', 'wake:'.$work->value->value.':1')->count())->toBe(1);
});

test('Redis publish недоступен: claim снят, код ошибки виден, сообщение не потеряно и публикуется после восстановления', function (): void {
    $work = envelopeAdmitted();
    $failing = envelopePublisher(new RuntimeException('redis password=secret refused'));

    $tick = app(RelayDaemon::class)->tick();
    $row = envelopeWakeRow($work);

    expect([$tick->processed, $tick->errorCode])->toBe([0, 'redis_publish_failed'])
        ->and($tick->degraded())->toBeTrue()
        ->and([$row->published_at, $row->claim_token, $row->claim_until, $row->last_error_code])->toBe([null, null, null, 'redis_publish_failed']);

    $recovered = envelopePublisher();
    $next = app(RelayDaemon::class)->tick();
    $row = envelopeWakeRow($work);

    expect([$next->processed, $next->errorCode])->toBe([1, null])
        ->and($recovered->published)->toHaveCount(1)
        ->and([$row->published_at !== null, $row->last_error_code])->toBe([true, null]);
});

test('relay при недоступном Redis: delayMs даёт backoff по подряд идущим отказам, а не idle-пулинг; успешный tick снимает backoff', function (): void {
    envelopeAdmitted();
    envelopePublisher(new RuntimeException('redis refused'));
    $relay = app(RelayDaemon::class);
    $policy = app(DaemonPolicy::class);

    // Loop читает паузу сразу после своего tick: счётчик отказов относится к последнему tick.
    $first = $relay->tick();
    $firstDelay = $relay->delayMs($first);
    $second = $relay->tick();
    $secondDelay = $relay->delayMs($second);

    $cap1 = $policy->backoffMs(1);
    $cap2 = $policy->backoffMs(2);
    expect([$first->errorCode, $second->errorCode])->toBe(['redis_publish_failed', 'redis_publish_failed'])
        ->and($firstDelay)->toBeGreaterThanOrEqual(max(1, intdiv($cap1, 2)))->toBeLessThanOrEqual($cap1)
        ->and($secondDelay)->toBeGreaterThanOrEqual(max(1, intdiv($cap2, 2)))->toBeLessThanOrEqual($cap2);

    envelopePublisher();
    $recovered = app(RelayDaemon::class)->tick();

    expect([$recovered->processed, $recovered->errorCode])->toBe([1, null])
        ->and(app(RelayDaemon::class)->delayMs($recovered))->toBe(0);
});

test('relay не публикует wake неподдерживаемой schema: quarantine с incident, persistent degraded и без потери сообщения', function (): void {
    $message = LedgerFixtures::uuid()->value;
    $unsupported = envelopeRawWake(json_encode([
        'work_id' => LedgerFixtures::uuid()->value, 'dispatch_generation' => 1, 'message_id' => $message, 'queue_schema_version' => 2, 'stage' => 'listing',
    ], JSON_THROW_ON_ERROR));
    $unreadable = envelopeRawWake('{"unexpected":true}');
    $publisher = envelopePublisher();

    $tick = app(RelayDaemon::class)->tick();
    $rows = DB::table('prc_process_outbox')->whereIn('message_id', [$unsupported, $unreadable])->get()->keyBy('message_id');
    $incident = DB::table('prc_process_incidents')->where('kind', 'outbox_quarantine')->get();

    expect($publisher->published)->toBe([])
        ->and([$tick->processed, $tick->errorCode])->toBe([0, 'outbox_quarantined'])
        ->and([$rows[$unsupported]->published_at, $rows[$unsupported]->last_error_code])->toBe([null, 'quarantined_schema_unsupported'])
        ->and([$rows[$unreadable]->published_at, $rows[$unreadable]->last_error_code])->toBe([null, 'quarantined_payload_invalid'])
        ->and([$rows[$unsupported]->claim_token, $rows[$unreadable]->claim_token])->toBe([null, null])
        ->and(DB::selectOne('SELECT available_at > clock_timestamp() + interval \'3000 seconds\' AS delayed FROM prc_process_outbox WHERE message_id = ?', [$unsupported])->delayed)->toBeTrue()
        ->and($incident)->toHaveCount(2)
        ->and($incident->every(fn (object $row): bool => $row->state === 'open'))->toBeTrue();

    // Quarantine не исчезает со следующим tick: degraded остаётся, пока сообщение не обработано кодом.
    $again = app(RelayDaemon::class)->tick();
    expect([$again->processed, $again->errorCode])->toBe([0, 'outbox_quarantined'])->and($publisher->published)->toBe([]);
});

test('feeder_wake coalescing: pending и уже published wake одного 5-секундного bucket остаются одной строкой без ошибки', function (): void {
    $outbox = app(OutboxRepository::class);
    $bucket = static fn (): int => (int) DB::selectOne('SELECT floor(extract(epoch FROM clock_timestamp()) / 5)::bigint AS bucket')->bucket;

    // Граница bucket может пройти между вызовами: тогда повторяем с чистой таблицей, а не ослабляем assertion.
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->delete();
        $before = $bucket();
        $first = LedgerFixtures::uuid();
        $outbox->enqueueFeederWake($first, 'acquisition');
        $outbox->enqueueFeederWake(LedgerFixtures::uuid(), 'acquisition');
        $pending = DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->get();

        $claimed = $outbox->claim(OutboxKind::FeederWake, LedgerFixtures::uuid(), 10, 30);
        $marked = $outbox->markPublished($claimed[0]);
        $outbox->enqueueFeederWake(LedgerFixtures::uuid(), 'acquisition');
        $published = DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->get();
        if ($bucket() !== $before) {
            continue;
        }

        expect($pending)->toHaveCount(1)
            ->and($pending[0]->message_id)->toBe($first->value)
            ->and($pending[0]->dedup_key)->toStartWith('feed:acquisition:')
            ->and($claimed)->toHaveCount(1)
            ->and($marked)->toBeTrue()
            // 0 inserted rows после published — успешное coalescing: ни дубля, ни ошибки, published_at сохранён.
            ->and($published)->toHaveCount(1)
            ->and([$published[0]->message_id, $published[0]->published_at !== null])->toBe([$first->value, true]);

        return;
    }

    throw new RuntimeException('Feeder wake bucket kept changing during the coalescing check.');
});

test('feeder daemon claim-ит только feeder_wake, запускает реальный admission и не трогает work_wake', function (): void {
    ExecutionFixtures::authority([StageCode::Listing]);
    $work = ExecutionFixtures::listingWork();
    app(OutboxRepository::class)->enqueueFeederWake(LedgerFixtures::uuid(), 'acquisition');
    $daemon = app(FeederDaemon::class);

    $tick = $daemon->tick();
    $wake = DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->sole();
    $workWake = DB::table('prc_process_outbox')->where('kind', 'work_wake')->get();

    expect(ExecutionFixtures::work($work)->state)->toBe('admitted')
        ->and($tick->processed)->toBeGreaterThanOrEqual(2)
        ->and($tick->errorCode)->toBeNull()
        ->and($wake->published_at)->not->toBeNull()
        ->and($workWake)->toHaveCount(1)
        ->and([$workWake[0]->claim_token, $workWake[0]->published_at, $workWake[0]->attempts])->toBe([null, null, 0]);

    // Без wake следующий tick до наступления periodic интервала ничего не делает (нет busy loop).
    expect($daemon->tick()->processed)->toBe(0)->and($daemon->delayMs($daemon->tick()))->toBe(500);
});

test('wake payload разбирается строго: чужие ключи, stage, generation и schema отвергаются codec', function (): void {
    $codec = new ProcessPayloadCodec;
    $valid = [
        'work_id' => LedgerFixtures::uuid()->value, 'dispatch_generation' => 3, 'message_id' => LedgerFixtures::uuid()->value,
        'queue_schema_version' => 1, 'stage' => 'detail',
    ];
    $decode = static fn (array $fields, int $schema = 1): WorkWake => $codec->decodeWorkWake(
        new VersionedPayload(json_encode($fields, JSON_THROW_ON_ERROR), $schema),
    );

    expect($decode($valid)->dispatchGeneration->value)->toBe(3)
        ->and($decode($valid)->stage)->toBe(StageCode::Detail)
        ->and($decode($valid)->envelope()->supported())->toBeTrue()
        ->and($decode([...$valid, 'queue_schema_version' => 2])->envelope()->supported())->toBeFalse()
        ->and(fn () => $decode([...$valid, 'extra' => 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $decode([...$valid, 'stage' => 'unknown']))->toThrow(InvalidArgumentException::class, 'Unknown stage code')
        ->and(fn () => $decode([...$valid, 'dispatch_generation' => 0]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $decode($valid, 2))->toThrow(InvalidArgumentException::class, 'Unsupported or absent process schema version');
});

test('Horizon partitions extraction by the screened prompt pack and checks every consumer', function (): void {
    [$work, , $window] = ExtractionRuntimeFixtures::work();
    $wake = new WorkWake($work, new DeliveryGeneration(1), LedgerFixtures::uuid(), 1, StageCode::Extraction);
    $class = ExtractionQueueGroup::class;
    config(['process.queue_groups' => ['extraction' => $class]]);
    expect(fn () => app(StageQueueMap::class))->toThrow(InvalidArgumentException::class);
    config(['horizon.defaults.supervisor-process-ai.queue' => [...$class::queues(), 'process-ai']]);
    $map = app(StageQueueMap::class);
    expect($map->queueFor($wake))->toBe(ExtractionQueueGroup::DEFAULT_QUEUE);
    DB::table('prc_analysis_runs')->where('id', $window->run->id->value)->update([
        'screening_result' => '{"document_type":"estimate","estimate_subtype":"ks3"}',
        'screening_result_schema_version' => 2,
        'screening_disposition' => 'extract',
    ]);
    expect($map->queueFor($wake))->toBe('process-ai-ks2_ks3')
        ->and($map->queueFor(new WorkWake($work, new DeliveryGeneration(1), LedgerFixtures::uuid(), 1, StageCode::Screening)))->toBe('process-ai');
});

test('relay завершает текущую доставку и возвращает остаток пачки сразу при остановке', function (): void {
    $outbox = app(OutboxRepository::class);
    foreach (range(1, 3) as $generation) {
        $outbox->enqueueWorkWake(LedgerFixtures::uuid(), new WorkId(LedgerFixtures::uuid()), new DeliveryGeneration($generation), StageCode::Listing);
    }
    $publisher = envelopePublisher();
    $level = DB::transactionLevel();
    $heartbeat = static function (bool $interruptible = false) use ($publisher, $level): void {
        if ($interruptible && count($publisher->published) === 1) {
            expect(DB::transactionLevel())->toBe($level);

            throw new DaemonStopRequested(DaemonLoop::STOP_SIGNAL);
        }
    };
    $relay = app(RelayDaemon::class);
    expect(fn () => $relay->tick($heartbeat))->toThrow(DaemonStopRequested::class)
        ->and($publisher->published)->toHaveCount(1)
        ->and(DB::table('prc_process_outbox')->where('kind', 'work_wake')->whereNull('published_at')
            ->whereNull('claim_token')->whereNull('claim_until')->where('last_error_code', 'relay_stopped')->count())->toBe(2)
        ->and($relay->tick()->processed)->toBe(2)
        ->and(array_unique(array_map(static fn (WorkWake $wake): string => $wake->messageId->value, $publisher->published)))->toHaveCount(3);
});

test('relay не выдаёт сбой чтения маршрута из БД за отказ Redis', function (): void {
    $work = envelopeAdmitted();
    $failure = new PDOException('fixture queue route lookup failed');
    $failure->errorInfo = ['08006'];
    envelopePublisher($failure);

    expect(fn () => app(RelayDaemon::class)->tick())->toThrow(PDOException::class, 'fixture queue route lookup failed');
    $row = envelopeWakeRow($work);
    expect([$row->published_at, $row->claim_token, $row->last_error_code])->toBe([null, null, 'relay_route_failed']);
});

test('feeder не подтверждает сообщение для отсутствующей полосы и обрабатывает соседнее', function (): void {
    ExecutionFixtures::authority([StageCode::Listing]);
    $outbox = app(OutboxRepository::class);
    $unknown = LedgerFixtures::uuid();
    $valid = LedgerFixtures::uuid();
    $outbox->enqueueFeederWake($unknown, 'missing.lane');
    $outbox->enqueueFeederWake($valid, 'acquisition');

    expect(app(FeederDaemon::class)->tick()->errorCode)->toBe('outbox_quarantined');
    $row = DB::table('prc_process_outbox')->where('message_id', $unknown->value)->sole();
    expect([$row->published_at, $row->claim_token, $row->last_error_code])->toBe([null, null, 'quarantined_lane_missing'])
        ->and(DB::table('prc_process_incidents')->where('scope_key', 'outbox:feeder_wake')->where('evidence->message_id', $unknown->value)->count())->toBe(1)
        ->and(DB::table('prc_process_outbox')->where('message_id', $valid->value)->value('published_at'))->not->toBeNull();
});

test('свободная полоса не ускоряет повтор карантинного пробуждения', function (): void {
    $work = envelopeAdmitted();
    $wake = envelopeWakeRow($work);
    DB::table('prc_process_outbox')->where('message_id', $wake->message_id)->update([
        'last_error_code' => 'quarantined_schema_unsupported',
        'available_at' => DB::raw("clock_timestamp() + interval '1 hour'"),
    ]);
    $lane = DB::table('prc_process_lanes')->where('lane_key', 'acquisition')->value('id');

    expect(app(OutboxRepository::class)->wakeAdmittedForLane($lane))->toBe(0)
        ->and(DB::table('prc_process_outbox')->where('message_id', $wake->message_id)
            ->whereRaw("available_at > clock_timestamp() + interval '50 minutes'")->exists())->toBeTrue();
});

test('relay не подтверждает сообщение с подменённым идентификатором в полезной нагрузке', function (): void {
    $work = envelopeAdmitted();
    DB::table('prc_process_outbox')->where('message_id', envelopeWakeRow($work)->message_id)
        ->update(['payload->message_id' => LedgerFixtures::uuid()->value]);
    $publisher = envelopePublisher();
    expect(app(RelayDaemon::class)->tick()->errorCode)->toBe('outbox_quarantined')
        ->and($publisher->published)->toBe([])
        ->and(envelopeWakeRow($work)->last_error_code)->toBe('quarantined_payload_invalid');
});

test('слишком большой конверт остаётся в outbox, воркер получает только его ключ и продолжает пачку', function (): void {
    $payload = json_encode(['unexpected' => str_repeat('x', 65_536)], JSON_THROW_ON_ERROR);
    $id = envelopeRawWake($payload);
    $outbox = app(OutboxRepository::class);
    $claimed = $outbox->claim(OutboxKind::WorkWake, LedgerFixtures::uuid(), 1, 30);
    expect($claimed)->toHaveCount(1)
        ->and($claimed[0]->messageId->value)->toBe($id)
        ->and($claimed[0]->payload->json)->toBeNull();
    $outbox->releaseClaims($claimed, 'fixture_release');

    $valid = LedgerFixtures::uuid();
    $outbox->enqueueWorkWake($valid, new WorkId(LedgerFixtures::uuid()), new DeliveryGeneration(1), StageCode::Listing);
    $publisher = envelopePublisher();
    $tick = app(RelayDaemon::class)->tick();
    $quarantined = DB::table('prc_process_outbox')->where('message_id', $id)->sole();
    expect([$tick->processed, $tick->errorCode])->toBe([1, 'outbox_quarantined'])
        ->and($publisher->published)->toHaveCount(1)
        ->and($publisher->published[0]->messageId)->toEqual($valid)
        ->and($quarantined->published_at)->toBeNull()
        ->and($quarantined->last_error_code)->toBe('quarantined_payload_too_large')
        ->and(json_decode($quarantined->payload, true))->toEqual(json_decode($payload, true));
});

test('маршрутизация и диагностика используют один проверенный список очередей до перезапуска воркера', function (): void {
    $group = new class implements WorkQueueGroup
    {
        public static function queues(): array
        {
            return config('test.queues');
        }

        public function forWork(WorkId $id): ?string
        {
            return config('test.selection');
        }
    };
    config(['process.queue_groups' => ['extraction' => $group::class],
        'horizon.defaults.supervisor-process-ai.queue' => ['process-ai', 'process-ai-a', 'process-ai-b']]);
    foreach ([[], [''], ['process-ai'], ['process-ai-a', 'process-ai-a']] as $invalid) {
        config(['test.queues' => $invalid]);
        expect(envelopeMapFailure()?->getMessage())->toContain('process.queue_groups');
    }

    config(['test.queues' => ['process-ai-a'], 'test.selection' => 'process-ai-a']);
    $map = app(StageQueueMap::class);
    $wake = new WorkWake(new WorkId(LedgerFixtures::uuid()), new DeliveryGeneration(1), LedgerFixtures::uuid(), 1, StageCode::Extraction);
    expect($map->queueFor($wake))->toBe('process-ai-a');

    config(['test.queues' => ['process-ai-b'], 'test.selection' => 'process-ai-b']);
    expect($map->groupQueues(StageCode::Extraction))->toBe(['process-ai-a'])
        ->and(fn () => $map->queueFor($wake))->toThrow(LogicException::class, 'Unregistered process delivery queue');
});
