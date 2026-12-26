<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Services\Procurement\Process\Diagnostics\StageQueueInspector;
use App\Services\Procurement\Process\Execution\StageQueueMap;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\DocumentFeederFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;

pest()->group('pipeline-liveness', 'admission-fairness');

test('10 000 ссылок не превращаются в скачивания при отказе Redis, паузе, потере потребителя и hold', function (): void {
    DetailFixtures::bind();
    FinalizeFixtures::authority([StageCode::Download, StageCode::Prepare, StageCode::Screening, StageCode::Extraction, StageCode::Publication]);
    $first = DocumentFeederFixtures::reference('reference-1');
    // Use real reference metadata and a distinct intent per link. No provider or object storage traffic.
    DB::statement(<<<'SQL'
        WITH links AS (
            INSERT INTO prc_documents (uuid, procurement_id, platform_id, source_document_key, source_key_version,
                access_descriptor, access_schema_version, access_descriptor_version, reference_observed_at,
                title, status, acquisition_cycle_seq, created_at, updated_at)
            SELECT gen_random_uuid(),procurement_id,platform_id,'fixture-'||n,source_key_version,access_descriptor,
                access_schema_version,access_descriptor_version,now(),title,status,acquisition_cycle_seq,now(),now()
            FROM prc_documents CROSS JOIN generate_series(2,10000) n WHERE id=?
            RETURNING id, procurement_id
        ), owners AS (
            INSERT INTO prc_procurement_documents(procurement_id,document_id,observed_at)
            SELECT procurement_id,id,now() FROM links RETURNING document_id
        )
        INSERT INTO prc_operation_intents(id,intent_key,stage,subject_kind,subject_id,semantic_policy_hash,
            access_policy_hash,cycle_seq,expected_head_generation,state,pending_reason,requested_at)
        SELECT gen_random_uuid(),sha256(convert_to('fixture-'||o.document_id,'UTF8')),i.stage,i.subject_kind,
            o.document_id::text,i.semantic_policy_hash,i.access_policy_hash,i.cycle_seq,i.expected_head_generation,
            i.state,i.pending_reason,now()
        FROM owners o CROSS JOIN prc_operation_intents i WHERE i.stage='download' AND i.subject_id=?
        SQL, [$first, (string) $first]);
    // Refresh planner statistics after bulk-inserting 10,000 rows inside the test transaction.
    DB::statement('ANALYZE prc_documents, prc_procurement_documents, prc_operation_intents, prc_process_runs');
    config(['documents.backpressure.require_consumers' => true, 'documents.backpressure.initial_source_buffer' => 0]);
    $map = app(StageQueueMap::class);
    $pools = [];
    foreach ([StageCode::Prepare, StageCode::Screening, StageCode::Extraction, StageCode::Publication] as $stage) {
        $route = $map->forStage($stage);
        $pools[$route->connection][] = $route->queue;
        foreach ($map->groupQueues($stage) as $queue) {
            $pools[$route->connection][] = $queue;
        }
    }
    $workers = [];
    foreach ($pools as $connection => $queues) {
        $workers[$connection] = (object) ['status' => 'running', 'processes' => [$connection.':'.implode(',', $queues) => 1]];
    }
    $redis = false;
    $mock = Mockery::mock(SupervisorRepository::class);
    $mock->allows('all')->andReturnUsing(static function () use (&$redis, $workers): array {
        return $redis ? array_values($workers) : throw new RuntimeException('redis unavailable');
    });
    app()->instance(SupervisorRepository::class, $mock);
    $producer = DocumentFeederFixtures::sourceProducer();
    $pressure = app(DocumentBackpressure::class);
    $demands = app(DocumentWorkRepository::class);
    $pending = DB::table('prc_operation_intents')->where('stage', 'download')->where('state', 'pending');
    expect($pending->count())->toBe(10000)
        ->and($producer->reconcile())->toBe(0)
        ->and($pressure->paused('download'))->toBeTrue();
    $redis = true;
    $ai = $workers[$map->forStage(StageCode::Extraction)->connection];
    $ai->status = 'paused';
    expect($producer->reconcile())->toBe(0);
    $ai->status = 'running';
    $irEnabled = config('intel.ir.enabled');
    config(['intel.ir.enabled' => true]);
    DB::connection('intel')->transaction(function () use ($pressure): void {
        DB::connection('intel')->statement('SET LOCAL transaction_read_only = on');
        expect($pressure->consumersReady())->toBeFalse();
    });
    expect($pressure->consumersReady())->toBeTrue();
    config(['intel.ir.enabled' => $irEnabled]);
    expect(app(StageQueueInspector::class)->documentConsumersReady())->toBeTrue()
        ->and($producer->reconcile())->toBe(4)
        ->and($pending->count())->toBe(9996);
    $downloads = DB::table('prc_process_work')->where('stage', 'download');
    $work = (clone $downloads)->where('document_id', $first)->soleValue('id');
    $canSend = fn () => app(DocumentAccessReadRepository::class)->permitsDownload($work, $first, true);
    expect($canSend())->toBeTrue();
    ExecutionFixtures::setMode('documents:stage:extraction', ControlMode::Paused);
    expect($canSend())->toBeFalse();
    ExecutionFixtures::setMode('documents:stage:extraction', ControlMode::Enabled);
    expect($canSend())->toBeTrue();
    $redis = false;
    expect($pressure->paused('download'))->toBeTrue();
    $redis = true;
    $head = array_map('intval', (clone $downloads)->pluck('document_id')->all());
    $downloads->update(['state' => 'succeeded']);
    DB::table('prc_documents')->whereIn('id', $head)->increment('head_generation');
    foreach ($head as $i => $document) {
        DocumentFeederFixtures::work([StageCode::Prepare, StageCode::Screening, StageCode::Extraction, StageCode::Publication][$i], $document);
    }
    expect($pressure->snapshot(4)->initialOccupied)->toBe(4)
        ->and($producer->reconcile())->toBe(0);
    DB::table('prc_process_work')->where('stage', 'publication')->update(['state' => 'failed_item', 'reason_code' => 'document_quality']);
    $ai->status = 'paused';
    expect($demands->grantInitialDownloads(4))->toBe(0);
    $ai->status = 'running';
    expect(DocumentFeederFixtures::sourceProducer()->reconcile())->toBe(1)
        ->and($pending->count())->toBe(9995)
        ->and((clone $downloads)->distinct()->count('document_id'))->toBe(5);
    ExecutionFixtures::holdHandler(StageCode::Screening);
    expect($pressure->snapshot(4)->downloadStop)->toBe('paused')
        ->and($pressure->paused('analysis'))->toBeFalse()
        ->and($pressure->paused('publication'))->toBeFalse()
        ->and(DB::table('llm_provider_calls')->count())->toBe(0);
});

test('пауза после claim останавливает HTTP до передачи и возвращает оба резерва', function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $wire = new WireFixture;
    try {
        $fixture = new DownloadFixtures($wire);
        [$input, $work, $context] = $fixture->running();
        ExecutionFixtures::ensureWorkScopes(StageCode::Screening, 'platform:eis');
        ExecutionFixtures::setMode('documents:stage:screening', ControlMode::Paused);
        $result = $fixture->handler()->execute($input, $context);
        $reservations = DB::table('prc_storage_reservations')->where('work_id', $work->value->value);
        expect($result->reason)->toBe(DeferralReason::DependencyUnavailable)
            ->and($wire->receipts())->toBeEmpty()
            ->and($reservations->count())->toBe(2)
            ->and($reservations->where('status', 'cleaned')->count())->toBe(2);
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});
