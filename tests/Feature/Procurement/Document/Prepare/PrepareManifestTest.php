<?php

declare(strict_types=1);
use App\Dto\Procurement\Document\Prepare\PdfBatchText;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Process\Execution\CheckpointResult;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\LeaseRenewal;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\PreparePayloadLimitExceeded;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Repositories\Procurement\Document\PrepareStorageRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\DocumentStorageReconciler;
use App\Services\Procurement\Document\PrepareHandler;
use App\Services\Procurement\Document\PrepareStageCodec;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\ProcessCore\StubPdfTools;

pest()->group('pdf-preparation-coverage', 'document-processing');
beforeEach(function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

test('batch checkpoints переживают restart без повторения committed ranges и сохраняют native OCR anchors', function (): void {
    $f = new PrepareFixtures;
    $tools = new StubPdfTools;
    $deliveries = 0;
    do {
        $ctx = $f->context();
        $outcome = $f->handler($tools)->execute($f->input, $ctx);
        $deliveries++;
        expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
        // Each delivery reconstructs codec/handler and lease from durable rows.
    } while ($outcome instanceof StagePartial && $deliveries < 10);
    expect($deliveries)->toBeGreaterThanOrEqual(3)->and($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($tools->calls)->toBe([[0, 5], [5, 25], [25, 45], [45, 46]])
        ->and(DB::table('prc_process_work')->where('id', $f->work->value->value)->value('state'))->toBe('succeeded')
        ->and(DB::table('prc_document_representations')->where('range_key', 'complete')->count())->toBe(1);
    $rep = DB::table('prc_document_representations')->where('range_key', 'complete')->first();
    $expected = '';
    for ($p = 1; $p <= 46; $p++) {
        $expected .= '[page:'.$p."]\ncontent ".$p."\n";
    }
    expect(Storage::disk($rep->disk)->get($rep->storage_path))->toBe($expected)
        ->and(DB::table('prc_storage_reservations')->where('phase', 'prepare')->whereIn('status', ['writing', 'reserved', 'staged', 'cleaning'])->count())->toBe(0);
});

test('multi page failure split и singleton budget сохраняются между deliveries и не дают complete', function (int $failingPage): void {
    $f = new PrepareFixtures;
    $tools = new StubPdfTools(6, $failingPage);
    $deliveries = 0;
    $lastManifest = null;
    do {
        $ctx = $f->context();
        $outcome = $f->handler($tools)->execute($f->input, $ctx);
        $deliveries++;
        if ($outcome instanceof StagePartial) {
            $lastManifest = $outcome->checkpoint;
        }
        app(WorkFinalizer::class)->finish($ctx->lease(), $outcome);
    } while ($outcome instanceof StagePartial && $deliveries < 20);
    expect($outcome)->toBeInstanceOf(StageBlocked::class)->and($outcome->reason)->toBe(BlockedReason::DocumentQuality)
        ->and(array_count_values(array_map(fn ($r) => implode(':', $r), $tools->calls))[($failingPage - 1).':'.$failingPage])->toBe(2)
        ->and($lastManifest->failed[0]->evidence)->toBe('page_timeout')
        ->and($lastManifest->coverage()->complete())->toBeFalse()
        ->and(DB::table('prc_document_representations')->where('range_key', 'complete')->count())->toBe(0)
        ->and(DB::table('prc_process_work')->where('id', $f->work->value->value)->value('item_failures'))->toBe(0);
})->with([4, 6]);

test('сбой или изменение повторного чтения batch не публикует неполный текст с complete manifest', function (bool $missing): void {
    $f = new PrepareFixtures;
    $tools = new StubPdfTools(2);
    $ctx = $f->context();
    $partial = $f->handler($tools)->execute($f->input, $ctx);
    app(WorkFinalizer::class)->finish($ctx->lease(), $partial);
    $artifact = $partial->checkpoint->batches[0]->artifact;
    $disk = Storage::disk($artifact->reservation->disk);
    $mock = Mockery::mock($disk)->makePartial();
    $mock->shouldNotReceive('get');
    $mock->shouldReceive('readStream')->once()->with($artifact->reservation->objectKey())
        ->andReturnUsing(static function () use ($missing, $artifact) {
            if ($missing) {
                return false;
            }
            $corrupt = fopen('php://memory', 'w+b');
            assert(is_resource($corrupt));
            fwrite($corrupt, str_repeat('x', $artifact->sizeBytes));
            rewind($corrupt);

            return $corrupt;
        });
    Storage::set($artifact->reservation->disk, $mock);

    $ctx = $f->context();
    $outcome = $f->handler($tools)->execute($f->input, $ctx);
    expect($outcome)->toBeInstanceOf(StageDeferred::class)->and($outcome->reason)->toBe(DeferralReason::StorageUnavailable);
    app(WorkFinalizer::class)->finish($ctx->lease(), $outcome);
    expect(DB::table('prc_document_representations')->count())->toBe(0)
        ->and(DB::table('prc_process_work')->where('id', $f->work->value->value)->value('item_failures'))->toBe(0)
        ->and($disk->exists($artifact->reservation->objectKey()))->toBeTrue();
})->with([true, false]);

test('301 страниц со смешанным слоем проходят при 150 страницах OCR и сохраняют последнюю цифровую страницу', function (): void {
    $f = new PrepareFixtures;
    $tools = new StubPdfTools(301);
    $n = 0;
    do {
        $ctx = $f->context();
        $outcome = $f->handler($tools)->execute($f->input, $ctx);
        app(WorkFinalizer::class)->finish($ctx->lease(), $outcome);
    } while ($outcome instanceof StagePartial && ++$n < 30);
    expect($outcome)->toBeInstanceOf(StageSucceeded::class);
    $rep = DB::table('prc_document_representations')->where('range_key', 'complete')->sole();
    expect(Storage::disk($rep->disk)->get($rep->storage_path))->toContain('[page:301]');
});

test('прежний усечённый checkpoint не даёт полного покрытия', function (): void {
    $hash = ContentHash::of('legacy');
    $manifest = new PrepareOcrCheckpoint($hash, $hash, 301, 300, [], [], array_map(
        static fn (int $page) => new PreparePage($page, PageTextStatus::Failed),
        range(1, 300),
    ));
    $expanded = $manifest->withFullPageRange();
    expect($expanded->pageLimit)->toBe(301)
        ->and($expanded->pending[0]->start)->toBe(300)
        ->and($expanded->pending[0]->end)->toBe(301)
        ->and($expanded->failed)->toBe($manifest->failed)
        ->and($expanded->withFullPageRange())->toBe($expanded);
    expect($manifest->truncated())->toBeTrue()
        ->and($manifest->coverage()->complete())->toBeFalse()
        ->and($manifest->pages()[300]->status)->toBe(PageTextStatus::NotAttempted);
});

test('исчерпание OCR на странице 301 и exit0 unrecognized не превращаются в complete даже ниже 10 процентов', function (int $count, array $skip): void {
    $f = new PrepareFixtures;
    $tools = new StubPdfTools($count, null, $skip, scanned: $count === 301);
    $n = 0;
    do {
        $ctx = $f->context();
        $outcome = $f->handler($tools)->execute($f->input, $ctx);
        $n++;
        if ($outcome instanceof StagePartial) {
            $manifest = $outcome->checkpoint;
        }
        app(WorkFinalizer::class)->finish($ctx->lease(), $outcome);
    } while ($outcome instanceof StagePartial && $n < 30);
    expect($outcome)->toBeInstanceOf(StageBlocked::class)->and($outcome->reason)->toBe(BlockedReason::DocumentQuality)
        ->and($manifest->coverage()->complete())->toBeFalse()->and($manifest->truncated())->toBeFalse()
        ->and($manifest->pages()[$count - 1]->status)->toBe($count === 301 ? PageTextStatus::NotAttempted : PageTextStatus::Unrecognized)
        ->and($manifest->qualityLabel(.1))->toBe($skip === [] ? 'complete' : 'partial')
        ->and(DB::table('prc_document_representations')->where('range_key', 'complete')->count())->toBe(0);
})->with([[301, []], [20, [20]]]);

test('recipe mismatch блокирует до нового tool effect и checkpoint codec отвергает coercion extras unknown schema', function (): void {
    $f = new PrepareFixtures;
    $tools = new StubPdfTools;
    $ctx = $f->context();
    $out = $f->handler($tools)->execute($f->input, $ctx);
    app(WorkFinalizer::class)->finish($ctx->lease(), $out);
    config()->set('documents.prepare.languages', 'eng');
    $ctx = $f->context();
    $out = $f->handler($tools)->execute($f->input, $ctx);
    expect($out)->toBeInstanceOf(StageBlocked::class)->and($out->reason)->toBe(BlockedReason::PreparationRecipeMismatch)->and($tools->calls)->toHaveCount(1);
    $codec = new PrepareStageCodec;
    $good = $codec->encodeCheckpoint($ctx->lease()->checkpoint->stageProgress);
    expect($codec->decodeCheckpoint($good))->toEqual($ctx->lease()->checkpoint->stageProgress);
    $data = json_decode($good->json, true);
    $data['next'] = '5';
    expect(fn () => $codec->decodeCheckpoint(new VersionedPayload(json_encode($data), 1)))->toThrow(InvalidArgumentException::class);
    $data['next'] = 5;
    $data['extra'] = 1;
    expect(fn () => $codec->decodeCheckpoint(new VersionedPayload(json_encode($data), 1)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $codec->decodeCheckpoint(new VersionedPayload($good->json, 2)))->toThrow(InvalidArgumentException::class);
});

test('cancel после batch checkpoint запрещает старую финализацию и не создаёт representation', function (): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $tools = new StubPdfTools(3);
    $out = $f->handler($tools)->execute($f->input, $ctx);
    $batchReservation = $out->checkpoint->batches[0]->artifact->reservation;
    expect(app(ArtifactGarbageCollector::class)->cleanup($batchReservation))->toBeFalse();
    $stale = $ctx->lease();
    expect(FinalizeFixtures::revoke($f->work, cancel: true))->toBeTrue();
    expect(app(WorkFinalizer::class)->finish($stale, $out)->status)->toBe(CompletionStatus::LostOwnership)
        ->and(DB::table('prc_document_representations')->count())->toBe(0)
        ->and(app(ArtifactGarbageCollector::class)->cleanup($batchReservation))->toBeTrue();
});

test('tmp остаётся charged до подтверждённого stop и cleanup retry идемпотентен', function (): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $reservations = app(PrepareStorageRepository::class)->reserve($ctx->lease());
    $workspace = app(PrepareWorkspace::class);
    $r = $reservations->workspace;
    $dir = $workspace->open($r);
    file_put_contents($dir.'/tool-fixture.active', 'running');
    expect($workspace->finish($r))->toBeFalse()
        ->and(DB::table('prc_storage_reservations')->where('id', $r->id->value)->value('status'))->toBe('writing')
        ->and(DB::table('prc_storage_reservations')->where('id', $r->id->value)->value('cleanup_verified_at'))->toBeNull();
    file_put_contents($dir.'/tool-fixture', json_encode(['stopped' => true]));
    unlink($dir.'/tool-fixture.active');
    expect($workspace->cleanup($r))->toBeTrue()->and($workspace->cleanup($r))->toBeTrue()
        ->and(file_exists($dir))->toBeFalse()->and(file_exists($dir.'.cleanup'))->toBeFalse()
        ->and(DB::table('prc_storage_reservations')->where('id', $r->id->value)->value('status'))->toBe('cleaned')
        ->and(DB::table('prc_storage_reservations')->where('id', $r->id->value)->value('cleanup_verified_at'))->not->toBeNull();
    FinalizeFixtures::revoke($f->work, cancel: true);
    expect(fn () => app(PrepareStorageRepository::class)->reserve($ctx->lease()))
        ->toThrow(LeaseLost::class, 'Prepare storage reservation lost its execution fence.');
});

test('cleanup после crash удаляет stop proof до освобождения storage charge', function (): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $reservations = app(PrepareStorageRepository::class)->reserve($ctx->lease());
    expect($reservations->spool->byteUpperBound)->toBe($reservations->output->byteUpperBound + PrepareWorkspace::SPOOL_PROOF_BYTES);
    $workspace = app(PrepareWorkspace::class);
    $r = $reservations->workspace;
    $dir = $workspace->open($r);
    // Simulate a process stopping after directory deletion but before recording its DB acknowledgement.
    file_put_contents($dir.'.cleanup', $r->id->value);
    Storage::disk($r->disk)->deleteDirectory($r->objectKey());
    expect(DB::table('prc_storage_reservations')->where('id', $r->id->value)->value('status'))->toBe('writing')
        ->and($workspace->cleanup($r))->toBeTrue()->and($workspace->cleanup($r))->toBeTrue()
        ->and(file_exists($dir.'.cleanup'))->toBeFalse()
        ->and(DB::table('prc_storage_reservations')->where('id', $r->id->value)->value('status'))->toBe('cleaned');
});

test('исчезнувший workspace без stop proof не освобождает uncertain write', function (): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $r = app(PrepareStorageRepository::class)->reserve($ctx->lease())->workspace;
    $workspace = app(PrepareWorkspace::class);
    $workspace->open($r);
    Storage::disk($r->disk)->deleteDirectory($r->objectKey());
    expect($workspace->cleanup($r))->toBeFalse()
        ->and(DB::table('prc_storage_reservations')->where('id', $r->id->value)->value('status'))->toBe('writing');
});

test('finally освобождает оба временных резерва при исчезновении каталога во время prepare', function (string $exit): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $tools = new StubPdfTools(1, afterSetup: static function () use ($f, $exit): void {
        $row = DB::table('prc_storage_reservations')->where('work_id', $f->work->value->value)->where('status', 'writing')->sole();
        expect(Storage::disk($row->disk)->deleteDirectory($row->object_key))->toBeTrue();
        throw match ($exit) {
            'blocked' => new PreparePayloadLimitExceeded,
            'deferred' => new ToolUnavailable,
            default => new RuntimeException('unexpected prepare failure'),
        };
    });
    $run = fn () => $f->handler($tools)->execute($f->input, $ctx);
    if ($exit === 'error') {
        expect($run)->toThrow(RuntimeException::class, 'unexpected prepare failure');
    } else {
        expect($run())->toBeInstanceOf($exit === 'blocked' ? StageBlocked::class : StageDeferred::class);
    }

    $temporary = DB::table('prc_storage_reservations as s')->join('prc_storage_domains as d', 'd.id', '=', 's.domain_id')
        ->where('s.work_id', $f->work->value->value)->where('d.domain_key', config('documents.prepare.temporary_domain'));
    expect($temporary->count())->toBe(2)
        ->and($temporary->where('s.status', 'cleaned')->whereNotNull('s.cleanup_verified_at')->count())->toBe(2);
})->with(['blocked', 'deferred', 'error']);

test('reconcile возвращает ёмкость исчезнувшего каталога только после выхода из running', function (WorkState $state): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $finalizer = app(WorkFinalizer::class);
    if ($state === WorkState::Succeeded) {
        $tools = new StubPdfTools(1);
        $partial = $f->handler($tools)->execute($f->input, $ctx);
        expect($partial)->toBeInstanceOf(StagePartial::class);
        $finalizer->finish($ctx->lease(), $partial);
        $ctx = $f->context();
        $success = $f->handler($tools)->execute($f->input, $ctx);
        expect($success)->toBeInstanceOf(StageSucceeded::class);
    }
    $reservation = app(PrepareStorageRepository::class)->reserve($ctx->lease())->workspace;
    $capacity = app(StorageCapacityRepository::class);
    $workspace = app(PrepareWorkspace::class);
    $workspace->open($reservation);
    $disk = Storage::disk($reservation->disk);
    expect($disk->deleteDirectory($reservation->objectKey()))->toBeTrue();
    $recovery = app(RecoveryReconciler::class);
    expect($recovery->recoverPrepareWrites())->toBe(0);

    if ($state === WorkState::Cancelled) {
        expect(FinalizeFixtures::revoke($f->work, cancel: true))->toBeTrue();
    } else {
        $outcome = match ($state) {
            WorkState::Succeeded => $success,
            WorkState::Blocked => new StageBlocked(BlockedReason::DocumentQuality),
            WorkState::Deferred => new StageDeferred(DeferralReason::StorageUnavailable, new RetryAt(app(ProcessClock::class)->dbNow()->value->modify('+30 seconds'))),
        };
        expect($finalizer->finish($ctx->lease(), $outcome)->state)->toBe($state);
    }
    expect($recovery->recoverPrepareWrites())->toBe(0)
        ->and($capacity->reservationStatus($reservation))->toBe('writing');
    unset($workspace); // Worker exit releases the kernel lock.
    app(DocumentStorageReconciler::class)->reconcile();
    expect($capacity->reservationStatus($reservation))->toBe('writing')
        ->and($recovery->recoverPrepareWrites())->toBe(1)
        ->and($capacity->reservationStatus($reservation))->toBe('cleaned')
        ->and($disk->exists($reservation->objectKey().'.lock'))->toBeFalse()
        ->and($recovery->recoverPrepareWrites())->toBe(0);
})->with([WorkState::Blocked, WorkState::Deferred, WorkState::Cancelled, WorkState::Succeeded]);

test('reconcile сохраняет каталог остановленной работы до подтверждения остановки конвертера', function (): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $request = app(PrepareStorageRepository::class)->reserve($ctx->lease())->workspace;
    $workspace = app(PrepareWorkspace::class);
    $dir = $workspace->open($request);
    file_put_contents($dir.'/tool-test.active', 'supervised');
    expect($workspace->finish($request))->toBeFalse();
    expect(FinalizeFixtures::revoke($f->work, cancel: true))->toBeTrue();
    $recovery = app(RecoveryReconciler::class);
    expect($recovery->recoverPrepareWrites())->toBe(0)
        ->and(is_dir($dir))->toBeTrue();
    file_put_contents($dir.'/tool-test.stopped', '{"stopped":true}');
    expect($recovery->recoverPrepareWrites())->toBe(1)
        ->and(is_dir($dir))->toBeFalse();
});

test('смена document head между prepare result и finalize запрещает старую complete publication', function (): void {
    $f = new PrepareFixtures;
    $tools = new StubPdfTools(2);
    $ctx = $f->context();
    $partial = $f->handler($tools)->execute($f->input, $ctx);
    app(WorkFinalizer::class)->finish($ctx->lease(), $partial);
    $ctx = $f->context();
    $out = $f->handler($tools)->execute($f->input, $ctx);
    expect($out)->toBeInstanceOf(StageSucceeded::class);
    $head = $out->result->head;
    DocumentStorageFixtures::observe($head, DocumentStorageFixtures::upload('new source revision', DocumentStorageFixtures::domain()));
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $out)->state)->toBe(WorkState::Superseded)
        ->and(DB::table('prc_document_representations')->count())->toBe(0);
});

test('cancel между verified object put и checkpoint CAS оставляет orphan charged без accepted batch', function (): void {
    $f = new PrepareFixtures;
    $keeper = new class($f) implements LeaseKeeper
    {
        private int $checkpoints = 0;

        public function __construct(private PrepareFixtures $fixture) {}

        public function heartbeat(ExecutionLease $lease): LeaseRenewal
        {
            return app(WorkStoreRepository::class)->heartbeat($lease);
        }

        public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
        {
            if (++$this->checkpoints === 2) {
                FinalizeFixtures::revoke($this->fixture->work, cancel: true);
            }

            return app(WorkStoreRepository::class)->checkpoint($lease, $checkpoint, $expectedSeq);
        }
    };
    $ctx = $f->context($keeper);
    expect(fn () => $f->handler(new StubPdfTools(2))->execute($f->input, $ctx))->toThrow(LeaseLost::class);
    expect(DB::table('prc_process_work')->where('id', $f->work->value->value)->value('checkpoint'))->toBeNull()
        ->and(DB::table('prc_document_representations')->count())->toBe(0)
        ->and(DB::table('prc_storage_reservations')->where('phase', 'prepare')->where('status', 'staged')->count())->toBe(0)
        ->and(DB::table('prc_storage_reservations')->where('phase', 'prepare')->where('status', 'writing')->count())->toBe(0)
        ->and(DB::table('prc_storage_reservations')->where('phase', 'prepare')->where('status', 'cleaned')->count())->toBe(3);
});

test('израсходованный setup budget блокирует несовместимый converter profile без page failures и пустого Partial', function (): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $clock = new class(app(ProcessClock::class)) implements ProcessClock
    {
        public int $offset = 0;

        public function __construct(private ProcessClock $real) {}

        public function dbNow(): DbInstant
        {
            return $this->real->dbNow();
        }

        public function monotonicNs(): int
        {
            return hrtime(true) + $this->offset;
        }

        public function sleep(Duration $duration): void
        {
            $this->offset += $duration->nanos();
        }
    };
    $tools = new StubPdfTools(1, afterSetup: fn () => $clock->offset += 201_000_000_000);
    $handler = app()->makeWith(PrepareHandler::class, ['tools' => $tools, 'clock' => $clock]);
    $out = $handler->execute($f->input, $ctx);
    expect($out)->toBeInstanceOf(StageBlocked::class)->and($out->reason)->toBe(BlockedReason::ConverterPolicyIncompatible)
        ->and($tools->calls)->toBe([]);
    app(WorkFinalizer::class)->finish($ctx->lease(), $out);
    expect(DB::table('prc_process_work')->where('id', $f->work->value->value)->value('item_failures'))->toBe(0);
});

test('storage и converter interruptions имеют точный dependency reason и не тратят page или item budget', function (string $dependency): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $tools = new StubPdfTools(1, afterSetup: static function () use ($dependency): void {
        if ($dependency === 'storage') {
            throw new ArtifactUnavailable('fixture');
        }
        throw new ToolUnavailable('fixture');
    });
    $out = $f->handler($tools)->execute($f->input, $ctx);
    expect($out)->toBeInstanceOf(StageDeferred::class)
        ->and($out->reason)->toBe($dependency === 'storage' ? DeferralReason::StorageUnavailable : DeferralReason::ConverterUnavailable)
        ->and($tools->calls)->toBe([]);
    app(WorkFinalizer::class)->finish($ctx->lease(), $out);
    expect(DB::table('prc_process_work')->where('id', $f->work->value->value)->value('item_failures'))->toBe(0);
})->with(['storage', 'converter']);

test('finalizer отвергает чужой source hash до transfer publication и work transition', function (): void {
    $f = new PrepareFixtures;
    $tools = new StubPdfTools(2);
    $ctx = $f->context();
    $partial = $f->handler($tools)->execute($f->input, $ctx);
    app(WorkFinalizer::class)->finish($ctx->lease(), $partial);
    $ctx = $f->context();
    $out = $f->handler($tools)->execute($f->input, $ctx);
    $result = $out->result;
    $m = $result->manifest;
    $wrong = new PrepareOcrCheckpoint(LedgerFixtures::hash('foreign-source'), $m->recipeHash, $m->originalPages, $m->pageLimit, $m->pending, $m->batches, $m->failed, $m->nextBatchSize);
    $forged = new StageSucceeded(new PreparedDocument($result->head, $wrong, $result->text));
    expect(fn () => app(WorkFinalizer::class)->finish($ctx->lease(), $forged))->toThrow(InvalidArgumentException::class)
        ->and(DB::table('prc_document_representations')->count())->toBe(0)
        ->and(DB::table('prc_process_work')->where('id', $f->work->value->value)->value('state'))->toBe('running');
});

test('кодек подготовки проверяет размер списков до записи и принимает граничную длину', function (): void {
    $codec = new PrepareStageCodec;
    $hash = ContentHash::of('large-manifest');
    $ranges = array_map(static fn (int $i): PrepareRange => new PrepareRange($i, $i + 1), range(0, 9999));
    $boundary = new PrepareOcrCheckpoint($hash, $hash, 10000, 10000, $ranges);
    $encoded = $codec->encodeCheckpoint($boundary);
    expect($codec->decodeCheckpoint($encoded)->pending)->toHaveCount(10000);

    $ranges[] = new PrepareRange(10000, 10001);
    $excess = new PrepareOcrCheckpoint($hash, $hash, 10001, 10001, $ranges);
    expect(fn () => $codec->encodeCheckpoint($excess))->toThrow(PreparePayloadLimitExceeded::class);
});

test('превышение лимита при сохранении не затирает последний читаемый checkpoint и освобождает новый артефакт', function (): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $tools = Mockery::mock(PdfPreparationTools::class);
    $tools->shouldReceive('pageCount')->once()->andReturn(1);
    $tools->shouldReceive('batch')->once()->andReturn(new PdfBatchText("[page:1]\ncontent\n", [
        new PreparePage(1, PageTextStatus::NativeText, str_repeat('x', 2_097_152)),
    ], 1));

    $outcome = $f->handler($tools)->execute($f->input, $ctx);
    expect($outcome)->toBeInstanceOf(StageBlocked::class)
        ->and($outcome->reason)->toBe(BlockedReason::ConverterPolicyIncompatible)
        ->and($ctx->lease()->checkpointSeq)->toBe(1)
        ->and($ctx->lease()->checkpoint->stageProgress->pending)->toEqual([new PrepareRange(0, 1)])
        ->and(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->state)->toBe(WorkState::Blocked)
        ->and(DB::table('prc_process_work')->where('id', $f->work->value->value)->value('checkpoint_seq'))->toBe(1)
        ->and(DB::table('prc_storage_reservations')->where('phase', 'prepare')->whereIn('status', ['writing', 'reserved', 'staged', 'cleaning'])->count())->toBe(0);
});

test('третья подряд пустая попытка OCR блокирует работу без утечки резервов', function (): void {
    $fixture = new PrepareFixtures;
    $tools = new StubPdfTools(5, 1);
    foreach ([1, 2, 3] as $attempt) {
        $ctx = $fixture->context();
        $outcome = $fixture->handler($tools)->execute($fixture->input, $ctx);
        if ($attempt < 3) {
            expect($outcome)->toBeInstanceOf(StagePartial::class)
                ->and($outcome->checkpoint->consecutive)->toBe($attempt);
        } else {
            expect($outcome)->toEqual(new StageBlocked(BlockedReason::DocumentQuality));
        }
        expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    }
    expect($tools->calls)->toBe([[0, 5], [0, 2], [0, 1]])
        ->and(ExecutionFixtures::work($fixture->work)->state)->toBe('blocked')
        ->and(DB::table('prc_document_representations')->count())->toBe(0)
        ->and(DB::table('prc_storage_reservations')->where('phase', 'prepare')
            ->whereIn('status', ['reserved', 'writing', 'staged', 'cleaning'])->count())->toBe(0);
});
