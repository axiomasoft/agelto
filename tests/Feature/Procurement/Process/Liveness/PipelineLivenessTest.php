<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Execution\WorkWake;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\ClaimStatus;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Platform\Registry;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Procurement\Document\AutomaticDownloadPolicy;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Process\Contracts\WorkWakePublisher;
use App\Services\Procurement\Process\Daemons\DaemonPolicy;
use App\Services\Procurement\Process\Daemons\FeederDaemon;
use App\Services\Procurement\Process\Daemons\ReconcileDaemon;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Daemons\RelayDaemon;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use Database\Factories\Procurement\Document\CanonicalArtifactFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\DocumentFeederFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Webmozart\Assert\Assert;

pest()->group('pipeline-liveness', 'admission-fairness');

function livenessReference(string $key): int
{
    $detail = DetailFixtures::work(Registry::query()->where('code', 'fz44')->first(), value: $key);
    $reference = new DocumentReference($detail['request']->identity, $key, 'source.pdf',
        new SafeUrl('https://example.test/source.pdf'), new SourceDocumentKey('source:'.$key, 1));

    return DB::transaction(fn () => app(DocumentCatalogRepository::class)
        ->upsertReference($detail['p'], $reference, ContentHash::of('access'))->reference->value);
}

/** Real document/version/run owners. No file transfer or provider calls. */
function livenessWork(StageCode $stage, ?int $document = null): WorkId
{
    $document ??= Document::factory()->create()->id;
    if ($stage === StageCode::Download) {
        return LedgerFixtures::storeWork(LedgerFixtures::downloadInput($document, LedgerFixtures::uuid()));
    }

    $version = DocumentVersion::factory()->create(['document_id' => $document]);
    $head = DB::table('prc_documents')->where('id', $document);
    $revision = Assert::integer($head->soleValue('head_generation'));
    if ($stage === StageCode::Prepare) {
        $input = new PrepareInput($version->id, LedgerFixtures::hash('prepare'));
    } else {
        $head->update(['status' => 'prepared']);
        $representation = DocumentRepresentation::factory()->create(['document_version_id' => $version->id]);
        $run = AiFixtures::pinScreening($representation->id);
        $revision = $run->expectedAnalysisGeneration;
        $input = match ($stage) {
            StageCode::Screening => new ScreeningInput($version->id, $run->representationHash, $run->recipe->hash),
            StageCode::Extraction => new DocumentExtractionInput($run->id, $run->recipe->hash),
            StageCode::Publication => new PublicationInput($run->id, $run->recipe->hash, $run->generation),
            default => throw new LogicException('Expected a document stage.'),
        };
    }

    $id = new WorkId(LedgerFixtures::uuid());
    app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $id, input: $input, inputRevision: $revision, intentId: null, cohortKey: 'manual',
        platformId: null, originRunId: null, priority: 100,
        eventId: LedgerFixtures::uuid(), projectionMessageId: LedgerFixtures::uuid(),
    ));

    return $id;
}

function livenessComplete(WorkId $work): void
{
    expect(ExecutionFixtures::work($work)->state)->toBe('admitted');
    $lease = app(WorkStoreRepository::class)->claim($work, ExecutionFixtures::delivery($work))->lease;
    expect($lease)->not->toBeNull();
    Assert::notNull($lease);
    app(WorkFinalizer::class)->finish($lease, FinalizeFixtures::succeeded($lease->stage, $work->value->value));
    expect(ExecutionFixtures::work($work)->state)->toBe('succeeded');
}

test('массовые ошибки не занимают первичный спрос и не мешают следующему документу на той же стадии', function (StageCode $stage): void {
    DetailFixtures::bind();
    FinalizeFixtures::authority($stage === StageCode::Download ? [$stage] : [StageCode::Download, $stage]);
    $sources = app(DocumentWorkRepository::class);
    $limit = app(AutomaticDownloadPolicy::class)->initialDemandLimit();
    expect($limit)->toBeGreaterThan(0);

    // Every batch must free the actual analysis_demand grants, including a succeeded
    // download with a stopped prepare/screening on the same head.
    foreach (['blocked', 'failed_item', 'blocked', 'failed_item'] as $batch => $state) {
        $documents = array_map(fn (int $i) => livenessReference("batch-$batch-$i"), range(1, $limit));
        expect($sources->grantInitialDownloads($limit))->toBe($limit);
        if ($stage !== StageCode::Download) {
            DB::table('prc_process_work')->whereIn('document_id', $documents)->update(['state' => 'succeeded']);
            DB::table('prc_documents')->whereIn('id', $documents)->increment('head_generation');
            foreach ($documents as $document) {
                livenessWork($stage, $document);
            }
        }
        $ready = DB::table('prc_process_work')->where('stage', $stage->value)->where('state', 'ready');
        expect($ready->update(['state' => $state, 'reason_code' => 'document_quality']))->toBe($limit);
    }

    $next = livenessReference('next');
    expect($sources->hasInitialDemandCapacity($limit))->toBeTrue()
        ->and(DocumentFeederFixtures::sourceProducer()->reconcile())->toBe(1);
    $work = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('document_id', $next)->soleValue('id'))));
    $feeder = app(WorkFeeder::class);
    $feeder->tick('download');
    livenessComplete($work);
    if ($stage !== StageCode::Download) {
        $healthy = livenessWork($stage, $next);
        $feeder->tick(app(ProcessPolicy::class)->parentLane($stage));
        livenessComplete($healthy);
    }
    foreach (['blocked', 'failed_item'] as $state) {
        expect(DB::table('prc_process_work')->where('stage', $stage->value)->where('state', $state)->count())->toBe(2 * $limit);
    }
})->with([StageCode::Download, StageCode::Prepare, StageCode::Screening, StageCode::Extraction, StageCode::Publication]);

test('переполнение пропускает анализ, публикацию и очистку, после разгрузки вход возобновляется', function (): void {
    $stages = [StageCode::Download, StageCode::Prepare, StageCode::Screening, StageCode::Extraction, StageCode::Publication];
    FinalizeFixtures::authority($stages);
    foreach ($stages as $stage) {
        $works[$stage->value] = livenessWork($stage);
    }
    config(['documents.backpressure.max_prepared' => 3]);
    $feeder = app(WorkFeeder::class);
    foreach (['download', 'prepare'] as $lane) {
        expect($feeder->tick($lane))->toBe(0)
            ->and($feeder->admitTargeted($lane, [$works[$lane]]))->toBe(0)
            ->and(ExecutionFixtures::work($works[$lane])->state)->toBe('ready');
    }
    $message = DB::table('prc_process_outbox')->value('message_id');
    DB::table('prc_process_outbox')->where('message_id', $message)->update(['published_at' => now()->subDays(10)]);
    $cleanup = app(CleanupPipeline::class)->run(only: ['process.outbox'], dryRun: false);
    expect($cleanup['process.outbox']->deleted)->toBe(1)
        ->and(DB::table('prc_process_outbox')->where('message_id', $message)->exists())->toBeFalse();

    foreach (['analysis', 'publication'] as $lane) {
        $feeder->tick($lane);
    }
    foreach (['extraction', 'screening', 'publication'] as $stage) {
        livenessComplete($works[$stage]);
    }
    // Fixture finalization has no domain writes. Persist the screening decision
    // as the real handler would, without changing the configured limit.
    $version = DB::table('prc_process_work')->where('id', $works['screening']->value->value)->soleValue('document_version_id');
    DB::table('prc_analysis_runs')->where('document_version_id', $version)->update([
        'screening_disposition' => 'ignore', 'screening_result' => '{}', 'screening_result_schema_version' => 1,
    ]);
    foreach (['download', 'prepare'] as $lane) {
        expect($feeder->tick($lane))->toBe(1);
        livenessComplete($works[$lane]);
    }
});

test('чистый старт с настройками проекта выдаёт первую загрузку без wake и платного вызова', function (): void {
    DetailFixtures::bind();
    $downstream = [StageCode::Prepare, StageCode::Screening, StageCode::Extraction, StageCode::Publication];
    FinalizeFixtures::authority([StageCode::Download, ...$downstream]);
    $document = livenessReference('cold-start');
    $others = array_map(livenessWork(...), $downstream);
    app()->instance(AnalysisFeeder::class, DocumentFeederFixtures::sourceProducer());
    expect(app(DocumentBackpressure::class)->paused('download'))->toBeFalse()
        ->and(app(FeederDaemon::class)->tick()->errorCode)->toBeNull();
    $work = DB::table('prc_process_work')->where('document_id', $document)->sole();
    livenessComplete(new WorkId(new ProcessUuid(Assert::string($work->id))));
    foreach ($others as $other) {
        livenessComplete($other);
    }
    expect(DB::table('llm_provider_requests')->count())->toBe(0);
});

function livenessReconcile(): void
{
    // Exercise Process recovery under the test transaction. Network maintenance requires autocommit.
    $daemon = new ReconcileDaemon(app(DaemonPolicy::class));
    foreach (app(RecoveryReconciler::class)->categories() as $category) {
        $daemon->register($category);
    }
    $tick = $daemon->tick();
    expect($tick->errorCode)->toBeNull()
        ->and($tick->processed)->toBeGreaterThan(0);
}

test('после потери опубликованного wake новый relay доставляет восстановленную работу prepare', function (): void {
    FinalizeFixtures::authority([StageCode::Prepare]);
    $work = livenessWork(StageCode::Prepare);
    $publisher = new class implements WorkWakePublisher
    {
        /** @var list<WorkWake> */
        public array $messages = [];

        public function publish(WorkWake $wake): void
        {
            $this->messages[] = $wake;
        }
    };
    app()->instance(WorkWakePublisher::class, $publisher);
    expect(app(WorkFeeder::class)->tick('prepare'))->toBe(1)
        ->and(app(RelayDaemon::class)->tick()->processed)->toBe(1);
    DB::table('prc_process_work')->where('id', $work->value->value)->update([
        'dispatch_claim_until' => now()->subMinutes(10),
    ]);
    livenessReconcile();
    expect(app(RelayDaemon::class)->tick()->processed)->toBe(1)
        ->and($publisher->messages)->toHaveCount(2);
    [$lost, $retry] = $publisher->messages;
    expect($retry->workId)->toEqual($work)
        ->and($retry->dispatchGeneration->value)->toBe($lost->dispatchGeneration->value + 1)
        ->and($retry->dispatchGeneration)->toEqual(ExecutionFixtures::delivery($work))
        ->and(app(WorkStoreRepository::class)->claim($work, $lost->dispatchGeneration)->status)->toBe(ClaimStatus::StaleDelivery);
    livenessComplete($work);
});

test('после потери lease reconcile освобождает слоты, новый исполнитель завершает работу', function (StageCode $stage): void {
    FinalizeFixtures::authority([$stage]);
    $work = livenessWork($stage);
    $old = FinalizeFixtures::running($work);
    FinalizeFixtures::expire($work);
    livenessReconcile();
    expect(ExecutionFixtures::work($work)->state)->toBe('ready')
        ->and(DB::table('prc_process_reservations')->where('work_id', $work->value->value)->count())->toBe(0)
        ->and(DB::table('prc_process_attempts')->where('work_id', $work->value->value)->soleValue('terminal_kind'))->toBe('interrupted');
    app(WorkFeeder::class)->tick(app(ProcessPolicy::class)->parentLane($stage));
    livenessComplete($work);
    expect(app(WorkFinalizer::class)->finish($old, FinalizeFixtures::succeeded($stage, 'late'))->status)
        ->toBe(CompletionStatus::LostOwnership);
})->with([StageCode::Prepare, StageCode::Screening]);

test('очистка бесхозного блоба снимает оба порога байтов без изменения лимитов', function (): void {
    // Deletion and absence verification are intentionally outside a DB transaction.
    DB::commit();
    try {
        $disk = Storage::fake('local');
        $key = 'fixtures/orphan.pdf';
        $body = 'orphan';
        $disk->put($key, $body);
        $id = CanonicalArtifactFactory::blob([
            'disk' => 'local', 'storage_path' => $key, 'content_hash' => hash('sha256', $body), 'size_bytes' => strlen($body),
        ]);
        $blob = DB::table('prc_document_blobs')->where('id', $id);
        $blob->update(['verified_at' => now()->subDays(3)]);
        config([
            'documents.retention.enabled' => true,
            'documents.download.durable_domain' => 'fixture:'.Assert::string($blob->soleValue('storage_domain_id')),
            'documents.backpressure.download_bytes' => 4,
            'documents.backpressure.prepare_bytes' => 6,
        ]);
        $pressure = app(DocumentBackpressure::class);
        expect($pressure->paused('download'))->toBeTrue()
            ->and($pressure->paused('prepare'))->toBeTrue()
            ->and($pressure->paused('analysis'))->toBeFalse()
            ->and($pressure->paused('publication'))->toBeFalse();
        $result = app(CleanupPipeline::class)->run(only: ['documents.blobs'], dryRun: false);
        expect($result['documents.blobs']->deleted)->toBe(1)
            ->and($disk->exists($key))->toBeFalse()
            ->and($pressure->paused('download'))->toBeFalse()
            ->and($pressure->paused('prepare'))->toBeFalse();
    } finally {
        DB::beginTransaction();
    }
});

test('широкая полоса не выдаёт больше свободного буфера через tick и адресные wake', function (StageCode $stage, bool $targeted): void {
    $lane = $stage->value;
    FinalizeFixtures::authority([$stage], [$lane => ['max_running' => 10, 'max_outstanding' => 20, 'low_watermark' => 10, 'refill_max' => 10]]);
    config(['documents.backpressure.max_downloaded' => 2, 'documents.backpressure.max_prepared' => 2,
        'documents.backpressure.download_bytes' => 0, 'documents.backpressure.prepare_bytes' => 0]);
    $works = array_map(fn () => livenessWork($stage), range(1, 5));
    $feeder = app(WorkFeeder::class);
    expect($targeted ? $feeder->admitTargeted($lane, $works) : $feeder->tick($lane))->toBe(2)
        ->and($feeder->tick($lane))->toBe(0)
        ->and($feeder->admitTargeted($lane, $works))->toBe(0);
    $first = collect($works)->firstOrFail(fn (WorkId $id) => ExecutionFixtures::work($id)->state === 'admitted');
    livenessComplete($first);
    expect($feeder->tick($lane))->toBe(1);
})->with([StageCode::Download, StageCode::Prepare])->with([true, false]);

test('при одном слоте старый screening получает ход между двумя extraction', function (): void {
    $limits = ['max_running' => 1, 'max_outstanding' => 1, 'low_watermark' => 0, 'refill_max' => 1];
    FinalizeFixtures::authority([StageCode::Extraction, StageCode::Screening], ['analysis' => $limits]);
    $screening = livenessWork(StageCode::Screening);
    DB::table('prc_process_work')->where('id', $screening->value->value)->update(['created_at' => now()->subHour()]);
    $extractions = [livenessWork(StageCode::Extraction), livenessWork(StageCode::Extraction)];
    $feeder = app(WorkFeeder::class);
    expect($feeder->tick('analysis'))->toBe(1)
        ->and(ExecutionFixtures::work($screening)->state)->toBe('ready');
    livenessComplete(collect($extractions)->firstOrFail(fn (WorkId $id) => ExecutionFixtures::work($id)->state === 'admitted'));
    expect($feeder->tick('analysis'))->toBe(1);
    livenessComplete($screening);
    expect($feeder->tick('analysis'))->toBe(1);
});

test('первичная выдача продолжает загрузку при отложенном screening в пределах общего буфера', function (): void {
    DetailFixtures::bind();
    FinalizeFixtures::authority([StageCode::Download, StageCode::Screening]);
    $producer = DocumentFeederFixtures::sourceProducer();
    $documents = array_map(fn (int $i) => livenessReference("prefetch-$i"), range(1, 10));
    expect($producer->reconcile())->toBe(4);
    DB::table('prc_process_work')->whereIn('document_id', $documents)->update(['state' => 'succeeded']);
    DB::table('prc_documents')->whereIn('id', array_slice($documents, 0, 4))->increment('head_generation');
    foreach (array_slice($documents, 0, 4) as $document) {
        $work = livenessWork(StageCode::Screening, $document);
        DB::table('prc_process_work')->where('id', $work->value->value)->update([
            'state' => 'deferred', 'reason_code' => 'waiting_remote_job', 'due_at' => now()->addMinutes(10),
        ]);
    }

    expect($producer->reconcile())->toBe(0);
    config(['documents.backpressure.initial_source_buffer' => 3]);
    expect($producer->reconcile())->toBe(3)
        ->and($producer->reconcile())->toBe(0);
    config(['documents.backpressure.initial_source_buffer' => 12]);
    expect(app(AutomaticDownloadPolicy::class)->initialDemandLimit())->toBe(10)
        ->and($producer->reconcile())->toBe(1)
        ->and($producer->reconcile())->toBe(0)
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->where('state', 'deferred')->count())->toBe(4);
});
