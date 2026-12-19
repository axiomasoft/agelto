<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Process\ProxySlotUnavailable;
use App\Repositories\Procurement\Document\PrepareStorageRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Document\AutomaticDownloadPolicy;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\ProxymaBridge\Proof\ProxymaDispatchProofVerifier;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Assert;
use Proxyma\Application\Admission\TransactionCoordinator;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\DocumentFeederFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\ProcessCore\ProviderSendFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('pipeline-liveness', 'admission-fairness');

test('просроченный proxy_wait detail сохраняет возраст, но уступает единственный слот до нового claim', function (): void {
    config(['process.proxy_pool.slots' => 1, 'process.proxy_pool.aging_seconds' => 15]);
    $stages = [StageCode::Download, StageCode::Screening, StageCode::Extraction];
    FinalizeFixtures::authority([StageCode::Detail, ...$stages]);
    $pool = app(ProxyPool::class);
    $finalizer = app(WorkFinalizer::class);
    $holder = FinalizeFixtures::running(ExecutionFixtures::detailWork());
    $pool->acquire($holder);
    $detail = ExecutionFixtures::detailWork();
    $lease = FinalizeFixtures::running($detail);
    expect(fn () => $pool->acquire($lease))->toThrow(ProxySlotUnavailable::class);
    $row = DB::table('prc_process_work')->where('id', $detail->value->value);
    $row->update(['proxy_wait_since' => DB::raw("clock_timestamp() - interval '1 hour'")]);
    $since = (clone $row)->soleValue('proxy_wait_since');
    $finalizer->finish($lease, new StageDeferred(DeferralReason::ProxyWait, new RetryAt(new DateTimeImmutable('+1 minute'))));
    $finalizer->finish($holder, FinalizeFixtures::succeeded(StageCode::Detail, 'holder'));

    $row->update(['due_at' => DB::raw("clock_timestamp() - interval '1 minute'")]);
    $deferred = (clone $row)->sole();
    expect($deferred->state)->toBe('deferred')
        ->and($deferred->reason_code)->toBe('proxy_wait')
        ->and($deferred->lease_until)->toBeNull();
    foreach ($stages as $stage) {
        $active = FinalizeFixtures::running(DocumentFeederFixtures::work($stage));
        $pool->acquire($active);
        $status = collect($pool->status());
        $waiting = $status->sole(fn ($entry) => $entry->string('stage') === 'detail');
        $running = $status->sole(fn ($entry) => $entry->string('stage') === $stage->value);
        expect($waiting->int('waiting'))->toBe(1)
            ->and($waiting->int('oldest_seconds'))->toBeGreaterThanOrEqual(3600)
            ->and($running->int('running_attempt'))->toBe(1);
        $finalizer->finish($active, FinalizeFixtures::succeeded($stage, $stage->value));
    }

    // Между admission и claim возраст виден, но права на слот ещё нет.
    app(WorkFeeder::class)->tick('acquisition');
    $admitted = (clone $row)->sole();
    expect($admitted->state)->toBe('admitted')
        ->and($admitted->proxy_wait_since)->toBe($since);
    $next = FinalizeFixtures::running(DocumentFeederFixtures::work(StageCode::Download));
    $pool->acquire($next);
    $finalizer->finish($next, FinalizeFixtures::succeeded(StageCode::Download, 'next'));

    $again = FinalizeFixtures::running($detail);
    $fresh = FinalizeFixtures::running(DocumentFeederFixtures::work(StageCode::Download));
    expect(fn () => $pool->acquire($fresh))->toThrow(ProxySlotUnavailable::class);
    $pool->acquire($again);
    $owner = $row->sole();
    expect($owner->proxy_owner_generation)->toBe($again->generation)
        ->and($owner->proxy_wait_since)->toBeNull();
});

test('при свободном буфере prepare и screening освобождают по одному месту для загрузки без превышения параллелизма', function (): void {
    config(['documents.backpressure.initial_source_buffer' => 3]);
    DetailFixtures::bind();
    FinalizeFixtures::authority([StageCode::Download, StageCode::Prepare, StageCode::Screening]);
    $producer = DocumentFeederFixtures::sourceProducer();
    $limit = app(AutomaticDownloadPolicy::class)->initialDemandLimit();
    $documents = array_map(fn (int $i) => DocumentFeederFixtures::reference("refill-$i"), range(1, 7));
    $start = static function (int $document): ExecutionLease {
        $id = DB::table('prc_process_work')->where('stage', 'download')->where('document_id', $document)->soleValue('id');
        Assert::assertIsString($id);

        return FinalizeFixtures::running(new WorkId(new ProcessUuid($id)));
    };
    expect($limit)->toBe(7)->and($producer->reconcile())->toBe(4);
    $downloads = array_map($start, array_slice($documents, 0, 4));
    expect(ExecutionFixtures::laneCounts('download')['running'])->toBe(4)
        ->and($producer->reconcile())->toBe(0);

    foreach ([StageCode::Prepare, StageCode::Screening] as $i => $stage) {
        $download = $downloads[$i];
        app(WorkFinalizer::class)->finish($download, FinalizeFixtures::succeeded(StageCode::Download, "download-$i"));
        // Фикстурный финализатор не публикует версию документа.
        DB::table('prc_documents')->where('id', $documents[$i])->increment('head_generation');
        FinalizeFixtures::running(DocumentFeederFixtures::work($stage, $documents[$i]));
        expect($producer->reconcile())->toBe(1);
        $start($documents[4 + $i]);
        expect(ExecutionFixtures::laneCounts('download')['running'])->toBe(4)
            ->and($producer->reconcile())->toBe(0);
    }
    $snapshot = app(DocumentBackpressure::class)->snapshot($limit);
    expect($snapshot->initialDownloads)->toBe(4)
        ->and($snapshot->initialPreparing)->toBe(1)
        ->and($snapshot->initialScreening)->toBe(1);
});

test('отказ Proxyma до отправки освобождает резервы и откладывает работу без handler_fault', function (string $permitState, bool $extraction): void {
    $server = new WireFixture;
    try {
        $fixture = new ProviderSendFixtures($server, extraction: $extraction);
        $pool = app(ProxyPool::class);
        $pool->acquire($fixture->lease);
        if ($extraction && $permitState === 'reserved') {
            DB::listen(static function (QueryExecuted $query): void {
                if (str_contains($query->sql, "SET state='authorized', authorized_at=")) {
                    throw new AdmissionRejected('final_send_cas_denied');
                }
            });
        }
        // Сдвигаем монотонные часы на границе prepare или после commit финансового claim.
        app()->instance(TransactionCoordinator::class, new TransactionCoordinator(
            app(ConnectionScope::class),
            static fn (): int => (! $extraction || $permitState !== 'reserved') && DB::transactionLevel() === 0 && DB::table('pxm_permits')->where('state', $permitState)->exists()
                ? PHP_INT_MAX : (int) hrtime(true),
        ));
        $claim = $fixture->gate()->claimSend($fixture->operation, $fixture->wire);
        expect($claim->denial)->toBe(ProviderSendDenial::Dependency)
            ->and($claim->transport)->toBeNull()
            ->and($server->receipts())->toBeEmpty();
        if ($permitState === 'reserved') {
            expect(DB::table('pxm_permits')->soleValue('state'))->toBe('cancelled_before_send')
                ->and(DB::table('llm_provider_calls')->soleValue('send_claimed_at'))->toBeNull();
        } else {
            expect(DB::table('pxm_attempts')->soleValue('dispatch_outcome'))->toBe('not_dispatched')
                ->and(DB::table('llm_provider_calls')->soleValue('send_claimed_at'))->not->toBeNull();
        }

        if ($permitState === 'authorized') {
            $proof = app(ProxymaDispatchProofVerifier::class);
            $id = new Uuid($fixture->operation->physicalCallId);
            expect($proof->isDispatchRefusedNotSent(TenantKey::system(), $id, $id))->toBeTrue()
                ->and($proof->isDispatchRefusedNotSent(new TenantKey('other'), $id, $id))->toBeFalse()
                ->and($proof->isDispatchRefusedNotSent(TenantKey::system(), Uuid::random(), $id))->toBeFalse()
                ->and($proof->isDispatchRefusedNotSent(TenantKey::system(), $id, Uuid::random()))->toBeFalse();
        }
        $outcome = app(AnalysisSendPolicy::class)->outcome(new AnalysisSendDenied($claim), $extraction ? new ExtractionProgress : new ScreeningProgress);
        if ($extraction) {
            $body = sprintf('\Tests\Support\ProcessCore\ProviderSendFixtures::bindExtraction(); [$lease,$outcome]=unserialize(base64_decode("%s"));
                $result=app(\App\Services\Procurement\Process\Execution\WorkFinalizer::class)->finish($lease,$outcome);
                return ["status"=>$result->status->name];', base64_encode(serialize([$fixture->lease, $outcome])));
            $results = ConcurrentTransactions::concurrently(['first' => $body, 'second' => $body]);
            expect(array_column($results, 'status'))->toEqualCanonicalizing(['Applied', 'LostOwnership']);
        } else {
            app(WorkFinalizer::class)->finish($fixture->lease, $outcome);
        }
        $work = DB::table('prc_process_work')->where('id', $fixture->work->value->value)->sole();
        $attempt = DB::table('prc_process_attempts')->where('id', $fixture->lease->attemptId->value)->sole();
        $reservation = DB::table('llm_budget_reservations')->sole();
        expect($work->state)->toBe('deferred')
            ->and($work->reason_code)->toBe('provider_unavailable')
            ->and($work->due_at)->not->toBeNull()
            ->and($attempt->terminal_kind)->toBe('deferred')
            ->and($attempt->fault_signature)->toBeNull()
            ->and(DB::table('prc_process_handler_holds')->where('stage', $extraction ? 'extraction' : 'screening')->soleValue('state'))->toBe('healthy')
            ->and(ExecutionFixtures::laneCounts('analysis')['outstanding'])->toBe(0)
            ->and($pool->status())->toBeEmpty()
            ->and(DB::table('pxm_budgets')->sum('inflight'))->toBe(0)
            ->and(DB::table('llm_provider_calls')->soleValue('outcome'))->toBe('not_sent')
            ->and($reservation->state)->toBe('settled')
            ->and($reservation->settled_amount)->toBe('0.00000000');
    } finally {
        $server->stop();
    }
})->with(['до claim' => 'reserved', 'истекло окно активации' => 'authorized'])->with(['screening' => false, 'extraction' => true]);

test('после потери prepare очистка ждёт подтверждения остановки инструмента и освобождает пустой каталог один раз', function (): void {
    StoredDocumentFixtures::reset();
    $fixture = new PrepareFixtures;
    $reservations = app(PrepareStorageRepository::class)->reserve($fixture->context()->lease());
    Assert::assertInstanceOf(PrepareReservations::class, $reservations);
    $workspace = $reservations->workspace;
    $capacity = app(StorageCapacityRepository::class);
    $capacity->beginWrite($workspace);
    $disk = Storage::disk($workspace->disk);
    $marker = $workspace->objectKey().'/tool-fixture.active';
    $disk->put($marker, 'unconfirmed');
    $recovery = app(RecoveryReconciler::class);
    FinalizeFixtures::expire($fixture->work);
    expect($recovery->recoverExpiredRunning())->toBe(1)
        ->and($recovery->recoverPrepareWrites())->toBe(0)
        ->and($capacity->reservation($workspace)->string('status'))->toBe('writing')
        ->and($disk->get($marker))->toBe('unconfirmed');

    // После завершения инструмента и частичной очистки остался только пустой каталог.
    $disk->delete($marker);
    expect($disk->directoryExists($workspace->objectKey()))->toBeTrue()
        ->and($recovery->recoverPrepareWrites())->toBe(1)
        ->and($capacity->reservation($workspace)->string('status'))->toBe('cleaned')
        ->and($disk->directoryExists($workspace->objectKey()))->toBeFalse()
        ->and($recovery->recoverPrepareWrites())->toBe(0);
});

test('отказ дневного лога не тратит бюджет ошибок обработчика', function (string $channel): void {
    $path = config()->string('testing.log_root').'/'.$channel.'-'.bin2hex(random_bytes(6));
    $blocked = $path.'-'.date('Y-m-d').'.log';
    $server = new WireFixture;
    mkdir($blocked);
    $original = config("logging.channels.$channel");
    try {
        config(["logging.channels.$channel.path" => $path.'.log', "logging.channels.$channel.level" => 'warning']);
        Log::forgetChannel($channel);
        $fixture = new ProviderSendFixtures($server, extraction: true);
        $work = $fixture->work;
        app()->instance(TransactionCoordinator::class, new TransactionCoordinator(app(ConnectionScope::class),
            static fn (): int => DB::transactionLevel() === 0 && DB::table('pxm_attempts')->where('status', 'authorized')->exists()
                ? PHP_INT_MAX : (int) hrtime(true)));
        $finalizer = app(WorkFinalizer::class);
        $calls = app(AnalysisCallCoordinator::class);
        $threshold = config()->integer('process.max_handler_faults_per_work_version');
        for ($i = 0; $i < $threshold; $i++) {
            $claim = $fixture->gate()->claimSend($fixture->operation, $fixture->wire);
            expect($claim->denial)->toBe(ProviderSendDenial::Dependency);
            $calls->pinKnownRetry($fixture->lease, $fixture->operation);
            Log::channel($channel)->warning('provider temporarily unavailable');
            $outcome = app(AnalysisSendPolicy::class)->outcome(new AnalysisSendDenied($claim), new ExtractionProgress);
            $finalizer->finish($fixture->lease, $outcome);
            expect(ExecutionFixtures::work($work)->reason_code)->toBe('provider_unavailable');
            $fixture->lease = FinalizeFixtures::rerun($work);
            if ($i + 1 < $threshold) {
                $stale = new Uuid($fixture->operation->physicalCallId);
                $fixture->operation = $calls->authorize($fixture->lease, $fixture->run, $fixture->plan, $fixture->period, $fixture->wire);
                $current = new Uuid($fixture->operation->physicalCallId);
                expect(app(ProxymaDispatchProofVerifier::class)->isDispatchRefusedNotSent(TenantKey::system(), $current, $stale))->toBeFalse();
            }
        }
        expect($server->receipts())->toBeEmpty()
            ->and(DB::table('llm_budget_reservations')->where('state', 'settled')->where('settled_amount', 0)->count())->toBe($threshold);
        $attempts = DB::table('prc_process_attempts')->where('work_id', $work->value->value)->whereNotNull('fault_signature');
        expect($attempts->count())->toBe(0)
            ->and(DB::table('prc_process_handler_holds')->where('stage', 'extraction')->soleValue('state'))->toBe('healthy');
        $finalizer->finishHandlerFault($fixture->lease, FinalizeFixtures::fault('actual'));
        expect($attempts->count())->toBe(1)->and(ExecutionFixtures::work($work)->reason_code)->toBe('handler_fault');
    } finally {
        Log::forgetChannel($channel);
        config(["logging.channels.$channel" => $original]);
        $server->stop();
        rmdir($blocked);
    }
})->with(['network', 'alerts']);
