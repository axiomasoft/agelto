<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Document\Storage\DocumentRevision;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\RetentionMode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\EvictedDocumentRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\PartitionCoverage;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Network\SourceCatalogSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('document-storage-and-references');

beforeEach(function (): void {
    StoredDocumentFixtures::reset();
    config()->set(['documents.disk' => 'local', 'documents.download.disk' => 'local']);
});

final readonly class BlobRetentionFixture
{
    public Document $document;

    public DocumentRevision $version;

    public AnalysisRunSnapshot $run;

    public string $original;

    public function __construct(string $scenario = 'ignore', ?string $body = null, ?Carbon $finished = null, string $summary = 'Протокол')
    {
        $procurement = Procurement::factory()->create();
        expect(DB::table('prc_platforms')->where('id', $procurement->platform_id)->value('code'))->toBe('eis');
        $profile = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null]);
        app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions('eis', [
            new SourceTargetDefinition('card', 'download', CanonicalOrigin::fromUrl('https://zakupki.gov.ru/'), [$profile], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        $this->document = Document::factory()->create([
            'procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id,
            'source_url' => null, 'source_document_key' => 'eis:document:'.$procurement->id,
            'source_key_version' => 1, 'access_schema_version' => 1, 'access_descriptor_version' => 1,
            'reference_observed_at' => now(), 'acquisition_cycle_seq' => 1,
            'access_descriptor' => json_encode([
                'url' => 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid='.$procurement->id,
                'expires_at' => null,
            ], JSON_THROW_ON_ERROR),
        ]);
        $id = $this->document->id;
        DB::table('prc_procurement_documents')->insert(['procurement_id' => $procurement->id, 'document_id' => $id, 'observed_at' => now()]);
        $key = ContentHash::of("document-acquisition:{$id}:1");
        DB::transaction(fn () => app(WorkStoreRepository::class)->storeIntent(
            ProcessUuid::derived('document-intent:'.$key->hex), $key, StageCode::Download,
            new SubjectKey(SubjectKind::Document, $id), ContentHash::of('document-reference:v1'), LedgerFixtures::hash('access'),
            1, 1, IntentState::Terminal,
        ));

        $domain = DocumentStorageFixtures::domain();
        $this->original = '%PDF-retention-'.$id;
        $this->version = DocumentStorageFixtures::observe(new DocumentHead($id, 1, null), DocumentStorageFixtures::upload($this->original, $domain));
        if (in_array($scenario, ['unprocessable', 'expanded'], true)) {
            DB::table('prc_documents')->where('id', $id)->update([
                'status' => $scenario, 'updated_at' => $finished ?? now(),
            ]);

            return;
        }
        $text = DocumentStorageFixtures::upload($body ?? "[page:1]\nПротокол {$id}", $domain);
        $representationId = DB::transaction(function () use ($domain, $text): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(DocumentRepresentationRepository::class)->storeLocked(
                $this->version->head, $text, LedgerFixtures::hash('prepare'), RepresentationKind::Text,
                'complete', 'fixture/1', 'text/plain', new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []),
            );
        });
        DB::table('prc_documents')->where('id', $id)->update(['status' => 'prepared']);
        $this->run = AiFixtures::pinScreening($representationId);
        $disposition = $scenario === 'published' ? 'extract' : (in_array($scenario, ['review', 'extract', 'retain'], true) ? $scenario : 'ignore');
        $decision = new ScreeningDecision(ScreeningDisposition::from($disposition), match ($disposition) {
            'retain' => ScreeningDecisionReason::KnownTypeNoAnalyzer,
            'extract' => ScreeningDecisionReason::AnalyzerAvailable,
            'review' => ScreeningDecisionReason::LowConfidence,
            default => ScreeningDecisionReason::IgnoreRule,
        }, $disposition === 'extract');
        $result = (new StoredScreeningResult(1.0, $summary, EstimateCardinality::None, [], null, 1, $decision))->toArray();
        DB::table('prc_analysis_runs')->where('id', $this->run->id->value)->update([
            'screening_result' => json_encode(match ($scenario) {
                'published' => ['document_type' => 'estimate', 'estimate_cardinality' => 'single', 'is_estimate_candidate' => true],
                'v1' => ['document_type' => 'protocol', 'estimate_cardinality' => 'none'],
                'candidate', 'canonical', 'conflict' => [
                    'document_type' => $scenario === 'conflict' ? 'tech_spec' : 'protocol',
                    'estimate_cardinality' => 'none', 'is_estimate_candidate' => $scenario === 'candidate',
                ],
                default => $result,
            }, JSON_THROW_ON_ERROR),
            'screening_result_schema_version' => $scenario === 'v1' ? 1 : 2, 'screening_disposition' => $disposition,
        ]);
        Analysis::factory()->create([
            'document_version_id' => $this->version->id, 'analysis_run_id' => $this->run->id->value,
            'document_type' => match ($scenario) {
                'estimate_type', 'published' => 'estimate',
                'unknown' => 'unknown',
                'null_type' => null,
                default => 'protocol',
            },
            'result' => $result, 'finished_at' => $scenario === 'unfinished' ? null : ($finished ?? now()),
            'superseded_at' => $scenario === 'superseded' ? now() : null,
        ]);
    }

    public function durable(): int
    {
        return (int) DB::table('prc_storage_domains')->where('id', $this->version->blob->domainId->value)->value('accounted_durable_bytes');
    }

    public function assertRetained(): void
    {
        $blob = $this->version->blob;
        expect(Storage::disk($blob->disk)->get($blob->objectKey))->toBe($this->original);
        $row = DB::table('prc_document_blobs')->where('id', $blob->id->value)->sole();
        expect($row->deletion_marked_at)->toBeNull()->and($row->evicted_at)->toBeNull();
    }

    public function event(string $status, Carbon $at, string $field = 'status'): void
    {
        app(PartitionCoverage::class)->ensureMonths('prc_events', [$at]);
        DB::table('prc_events')->insert([
            'procurement_id' => $this->document->procurement_id, 'event_type' => 'status_changed',
            'field' => $field, 'new_value' => $status, 'occurred_at' => $at->toIso8601String(),
        ]);
    }
}

test('исходники по умолчанию защищены, просмотр разрешён, переопределение политики при удалении запрещено', function (): void {
    expect(config('documents.retention.enabled'))->toBeFalse();
    $f = new BlobRetentionFixture;
    $before = $f->durable();
    expect(Artisan::call('documents:blobs:gc --policy=after_processing'))->toBe(0);
    expect(Artisan::output())->toContain('eligible=1', 'bytes='.strlen($f->original));
    $this->artisan('documents:blobs:gc --policy=after_closure')->expectsOutputToContain('eligible=0')->assertSuccessful();
    $this->artisan('documents:blobs:gc --apply')->assertExitCode(1);
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_closure']);
    $this->artisan('documents:blobs:gc --apply --policy=after_processing')->assertExitCode(1);
    $f->assertRetained();
    expect($f->durable())->toBe($before);
});

test('после финального скрининга удаляются только байты оригинала и ровно один раз', function (string $disposition): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $f = new BlobRetentionFixture($disposition);
    $before = $f->durable();
    $blob = $f->version->blob;
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    $f->assertRetained();
    expect(Artisan::call('documents:blobs:gc --apply --limit=100'))->toBe(0);
    expect(Artisan::output())->toContain('evicted=1', 'failed=0');
    Storage::disk($blob->disk)->assertMissing($blob->objectKey);
    $row = DB::table('prc_document_blobs')->where('id', $blob->id->value)->sole();
    expect($row->evicted_at)->not->toBeNull()->and($row->deletion_marked_at)->not->toBeNull()
        ->and($row->object_key)->toBe($blob->objectKey)->and($row->size_bytes)->toBe(strlen($f->original))
        ->and($f->durable())->toBe($before - strlen($f->original));
    $this->assertDatabaseHas('prc_document_versions', ['id' => $f->version->id, 'blob_id' => $row->id, 'current_analysis_run_id' => $f->run->id->value]);
    $this->assertDatabaseHas('prc_documents', ['id' => $f->document->id, 'current_version_id' => $f->version->id]);
    $rep = DB::table('prc_document_representations')->where('id', $f->run->representationId)->sole();
    Storage::disk($rep->disk)->assertExists($rep->storage_path);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    expect($f->durable())->toBe($before - strlen($f->original));
})->with(['ignore', 'retain']);

test('смета у текущей версии всегда запрещает удаление даже при финальном ignore', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $f = new BlobRetentionFixture;
    Estimate::factory()->create([
        'analysis_id' => null, 'analysis_run_id' => $f->run->id->value,
        'document_version_id' => $f->version->id, 'procurement_id' => $f->document->procurement_id,
        'platform_id' => $f->document->platform_id,
    ]);
    $before = $f->durable();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
    $f->assertRetained();
    expect($f->durable())->toBe($before);
});

test('оригинал остаётся защищённым при неполном подтверждении или других ссылках', function (string $reason): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $f = new BlobRetentionFixture($reason === 'published_review' ? 'review' : $reason);
    $document = DB::table('prc_documents')->where('id', $f->document->id);
    $links = DB::table('prc_procurement_documents')->where('document_id', $f->document->id);
    $intent = DB::table('prc_operation_intents')->where('subject_id', (string) $f->document->id);
    match ($reason) {
        'review', 'extract', 'unfinished', 'superseded', 'estimate_type' => null,
        'published_review' => DB::table('prc_analysis_runs')->where('id', $f->run->id->value)->update([
            'publication_status' => 'published', 'publication_digest' => DB::raw("decode(repeat('ab', 32), 'hex')"),
        ]),
        'fixture_hash' => Fixture::factory()->create(['sha256' => hash('sha256', $f->original), 'size_bytes' => strlen($f->original)]),
        'pinned' => $document->update(['retention_pinned_at' => now()]),
        'no_intent' => $intent->delete(),
        'active_intent' => DB::transaction(fn () => app(WorkStoreRepository::class)->storeIntent(
            LedgerFixtures::uuid(), LedgerFixtures::hash('next-cycle'), StageCode::Download,
            new SubjectKey(SubjectKind::Document, $f->document->id), LedgerFixtures::hash('semantic'), LedgerFixtures::hash('access'),
            2, $f->version->head->generation, IntentState::Active,
        )),
        'no_access' => $document->update([
            'source_document_key' => null, 'source_key_version' => null, 'access_descriptor' => null,
            'access_schema_version' => null, 'access_descriptor_version' => null, 'reference_observed_at' => null,
        ]),
        'missing_expiry' => $document->update(['access_descriptor' => '{"url":"https://zakupki.gov.ru/file.pdf"}']),
        'missing_url' => $document->update(['access_descriptor' => '{"expires_at":null}']),
        'expired_url' => $document->update(['access_descriptor' => '{"url":"https://zakupki.gov.ru/file.pdf","expires_at":"2000-01-01T00:00:00+00:00"}']),
        'wrong_host' => $document->update(['access_descriptor' => '{"url":"https://zakupki.gov.ru.invalid/file.pdf","expires_at":null}']),
        'other_platform' => $document->update(['platform_id' => Platform::factory()->create()->id]),
        'removed' => $links->update(['removed_at' => now()]),
        'shared_document' => DB::table('prc_procurement_documents')->insert([
            'document_id' => $f->document->id, 'procurement_id' => Procurement::factory()->create()->id, 'observed_at' => now(),
        ]),
        'nested_document' => $document->update(['parent_document_id' => Document::factory()->create()->id, 'archive_depth' => 1]),
        'child_version' => DocumentStorageFixtures::observe(
            new DocumentHead(Document::factory()->create()->id, 1, null),
            DocumentStorageFixtures::upload('child bytes', $f->version->blob->domainId),
            new SourceDocumentMetadata('child.pdf', 'application/pdf', parentVersionId: $f->version->id, normalizedEntryPath: 'child.pdf', childOrdinal: 1),
        ),
        'shared_blob' => DocumentStorageFixtures::observe(
            new DocumentHead(Document::factory()->create()->id, 1, null),
            DocumentStorageFixtures::upload($f->original, $f->version->blob->domainId),
        ),
    };
    $before = $f->durable();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
    $f->assertRetained();
    expect($f->durable())->toBe($before);
})->with([
    'review', 'published_review', 'extract', 'pinned', 'unfinished', 'fixture_hash', 'superseded', 'estimate_type', 'no_intent', 'active_intent',
    'no_access', 'missing_expiry', 'missing_url', 'expired_url', 'wrong_host', 'other_platform', 'removed', 'shared_document',
    'nested_document', 'child_version', 'shared_blob',
]);

test('активная задача скрининга защищает исходник до завершения работы', function (string $state): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $f = new BlobRetentionFixture;
    ScreeningRuntimeFixtures::bind();
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: new WorkId(LedgerFixtures::uuid()),
        input: new ScreeningInput($f->version->id, $f->run->representationHash, $f->run->recipe->hash),
        inputRevision: $f->run->expectedAnalysisGeneration, intentId: null, cohortKey: 'manual',
        platformId: null, originRunId: null, priority: 100,
        eventId: LedgerFixtures::uuid(), projectionMessageId: LedgerFixtures::uuid(),
    )));
    if ($state === 'deferred') {
        DB::table('prc_process_work')->where('document_version_id', $f->version->id)->update([
            'state' => $state, 'due_at' => now()->addHour(), 'reason_code' => 'retry',
        ]);
    } elseif ($state === 'running') {
        DB::table('prc_process_work')->where('document_version_id', $f->version->id)->update([
            'state' => $state, 'owner_token' => LedgerFixtures::uuid()->value, 'lease_until' => now()->addMinute(),
        ]);
    }
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
    $f->assertRetained();
})->with(['ready', 'running', 'deferred']);

test('после закрытия срок считается только от последнего канонического изменения статуса', function (string $status): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_closure']);
    $f = new BlobRetentionFixture;
    $now = Carbon::parse(DB::scalar('SELECT statement_timestamp()'))->utc();
    DB::table('prc_procurements')->where('id', $f->document->procurement_id)->update(['status' => $status]);
    $f->event($status, $now->copy()->subMonthsNoOverflow(2), 'source_stage');
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
    $f->event($status, $now->copy()->subMonthsNoOverflow(2));
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    $f->event('bidding', $now->copy()->subDays(15));
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
    $f->event($status, $now->copy()->subDays(10));
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
    $f->assertRetained();
})->with(['completed', 'cancelled']);

test('старое закрытие разрешает удаление только для всё ещё закрытой закупки', function (string $status): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_closure']);
    $f = new BlobRetentionFixture;
    $now = Carbon::parse(DB::scalar('SELECT statement_timestamp()'))->utc();
    $f->event($status, $now->copy()->subMonthNoOverflow()->subHour());
    $f->event('irrelevant', $now->copy()->subHour(), 'source_stage');
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
    $f->assertRetained();
    DB::table('prc_procurements')->where('id', $f->document->procurement_id)->update(['status' => $status]);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk($f->version->blob->disk)->assertMissing($f->version->blob->objectKey);
})->with(['completed', 'cancelled']);

test('лимит ограничивает размер одной партии', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $first = new BlobRetentionFixture;
    $second = new BlobRetentionFixture;
    $this->artisan('documents:blobs:gc --apply --limit=1')->expectsOutputToContain('evicted=1')->assertSuccessful();
    expect(DB::table('prc_document_blobs')->whereNotNull('evicted_at')->count())->toBe(1);
    $this->artisan('documents:blobs:gc --apply --limit=1')->expectsOutputToContain('evicted=1')->assertSuccessful();
    foreach ([$first, $second] as $f) {
        Storage::disk($f->version->blob->disk)->assertMissing($f->version->blob->objectKey);
    }
});

test('обход учитывает отсеянную политикой строку и возвращается к началу без повторов', function (): void {
    $rejected = new BlobRetentionFixture('conflict');
    $next = new BlobRetentionFixture;
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    expect(iterator_to_array($repo->scan($policy, 0, 1)))->toBe([$rejected->document->id => null]);
    $batch = iterator_to_array($repo->scan($policy, $rejected->document->id, 3));
    expect(array_keys($batch))->toBe([$next->document->id, $rejected->document->id])
        ->and($batch[$next->document->id]->versionId)->toBe($next->version->id)
        ->and($batch[$rejected->document->id])->toBeNull();
    $this->artisan('documents:blobs:gc --policy=after_processing --limit=1')->expectsOutputToContain('eligible=1')->assertSuccessful();
    $rejected->assertRetained();
    $next->assertRetained();
});

test('числовой курсор Redis продолжает обход с нужного документа и сохраняется при просмотре', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $first = new BlobRetentionFixture;
    $second = new BlobRetentionFixture;
    $key = 'documents.retention.cursor.eis.after_processing';
    Cache::put($key, (string) $first->document->id, now()->addDay());
    $this->artisan('documents:blobs:gc --limit=1')->expectsOutputToContain('eligible=2')->assertSuccessful();
    $this->artisan('documents:blobs:gc --apply --limit=1')->expectsOutputToContain('evicted=1')->assertSuccessful();
    $first->assertRetained();
    Storage::disk($second->version->blob->disk)->assertMissing($second->version->blob->objectKey);
    $this->artisan('documents:blobs:gc --apply --limit=1')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk($first->version->blob->disk)->assertMissing($first->version->blob->objectKey);
});

test('захват отклоняет старый снимок во время ремонта и после его завершения', function (bool $original): void {
    $f = new BlobRetentionFixture;
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    $candidate = collect($repo->scan($policy, 0))->filter()->sole();
    expect($candidate)->not->toBeNull();
    $repairs = app(ArtifactRepairRepository::class);
    $target = $original ? $candidate->blob : $candidate->representation ?? throw new LogicException('Missing representation.');
    $claim = $repairs->beginLocalRepair($target, takeoverStopped: false) ?? throw new LogicException('Missing repair claim.');
    expect($claim)->not->toBe('');
    expect($repo->claim($candidate, $policy))->toBeNull()->and(collect($repo->scan($policy, 0))->filter())->toBeEmpty();
    $repairs->finishVerifiedRepair($target, $claim);
    $fresh = collect($repo->scan($policy, 0))->filter()->sole();
    expect($fresh->blob)->toEqual($candidate->blob)
        ->and($fresh->representation)->toEqual($candidate->representation)
        ->and($fresh->snapshotHash)->not->toBe($candidate->snapshotHash)
        ->and($repo->claim($candidate, $policy))->toBeNull();
    $f->assertRetained();
})->with(['оригинал' => true, 'представление' => false]);

test('подмена исходника байтами того же размера не разрешает физическое удаление или списание', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $f = new BlobRetentionFixture;
    $before = $f->durable();
    $blob = $f->version->blob;
    $corrupt = str_repeat('x', $blob->sizeBytes);
    Storage::disk($blob->disk)->put($blob->objectKey, $corrupt);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('failed=1')->assertExitCode(1);
    expect(Storage::disk($blob->disk)->get($blob->objectKey))->toBe($corrupt)
        ->and($f->durable())->toBe($before);
    $this->assertDatabaseHas('prc_document_blobs', [
        'id' => $blob->id->value, 'evicted_at' => null, 'deletion_marked_at' => null, 'deletion_generation' => 0,
    ]);
});

test('закрепление после выборки повторно проверяется при захвате разрешения на удаление', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $f = new BlobRetentionFixture;
    $repository = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    $candidate = collect($repository->scan($policy, 0))->filter()->sole();
    expect($candidate)->not->toBeNull();
    DB::table('prc_documents')->where('id', $f->document->id)->update(['retention_pinned_at' => now()]);
    expect($repository->claim($candidate, $policy))->toBeNull();
    $f->assertRetained();
});

test('после остановки обработчика сверка не повторяет удаление и учитывает только подтверждённое отсутствие', function (bool $alreadyDeleted): void {
    $fixture = new BlobRetentionFixture;
    $before = $fixture->durable();
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    config()->set('documents.retention.enabled', true);
    $ticket = $repo->claim(collect($repo->scan($policy, 0))->filter()->sole(), $policy);
    $blob = $ticket->blob;
    if ($alreadyDeleted) {
        Storage::disk($blob->disk)->delete($blob->objectKey);
    }
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    expect($fixture->durable())->toBe($before);
    $prefix = 'documents:blobs:reconcile --id='.$blob->id->value;
    $confirm = $prefix.' --generation='.$ticket->generation.' --confirm-stopped';
    $this->artisan($prefix)->expectsOutputToContain('generation='.$ticket->generation)->assertSuccessful();
    $this->artisan($confirm)->assertFailed();
    config()->set('documents.retention.enabled', false);
    $this->artisan($prefix.' --generation=9 --confirm-stopped')->assertFailed();
    $this->artisan($confirm)->assertSuccessful();
    $this->artisan($confirm)->assertFailed();
    if ($alreadyDeleted) {
        expect($fixture->durable())->toBe($before - $blob->sizeBytes);
        Storage::disk($blob->disk)->assertMissing($blob->objectKey);
    } else {
        expect($fixture->durable())->toBe($before);
        $fixture->assertRetained();
    }
})->with([true, false]);

test('срок кандидата действует только в месячной политике, а неоднозначное заключение защищено', function (string $reason): void {
    $fixture = new BlobRetentionFixture($reason);
    DB::table('prc_procurements')->where('id', $fixture->document->procurement_id)->update(['status' => 'completed']);
    $fixture->event('completed', Carbon::parse(DB::scalar('SELECT statement_timestamp()'))->utc()->subMonthsNoOverflow(2));
    $repo = app(BlobRetentionRepository::class);
    foreach (RetentionMode::cases() as $mode) {
        $candidate = collect($repo->scan(new BlobRetentionPolicy($mode), 0))->filter()->first();
        if ($reason === 'candidate' && $mode !== RetentionMode::AfterProcessing) {
            expect($candidate?->versionId)->toBe($fixture->version->id);
        } else {
            expect($candidate)->toBeNull();
        }
    }
    $fixture->assertRetained();
})->with(['candidate', 'conflict', 'unknown', 'null_type']);

test('при захвате разрешения повторно проверяются другие запуски и доступный профиль загрузки', function (string $reason): void {
    $fixture = new BlobRetentionFixture('canonical');
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    $candidate = collect($repo->scan($policy, 0))->filter()->sole();
    expect($candidate)->not->toBeNull();
    $targets = DB::table('prc_source_targets')->where('platform_id', $fixture->document->platform_id)->where('capability', 'download');
    match ($reason) {
        'schema' => $targets->update(['endpoint_policy_schema_version' => 999]),
        'retired' => $targets->update(['retired_at' => now()]),
        'profile_limit' => $targets->update(['endpoint_policy' => DB::raw("jsonb_set(endpoint_policy,'{profiles,0,max_entity_bytes}','1')")]),
        'missing_profile' => $targets->update(['endpoint_policy' => DB::raw("jsonb_set(endpoint_policy,'{profiles}','[]')")]),
        'download_limit' => config()->set('documents.download.max_bytes', 65535),
        'other_run' => DB::insert("INSERT INTO prc_analysis_runs
            (id,document_version_id,representation_id,representation_hash,recipe_json,recipe_schema_version,
            recipe_hash,generation,expected_document_head_generation,expected_analysis_generation,requested_reason,
            publication_status,screening_result,screening_result_schema_version,screening_disposition)
            SELECT ?,document_version_id,representation_id,representation_hash,recipe_json,recipe_schema_version,
            recipe_hash,generation,expected_document_head_generation,expected_analysis_generation,requested_reason,
            publication_status,jsonb_build_object('document_type','unknown','is_estimate_candidate',true),2,'ignore'
            FROM prc_analysis_runs WHERE id=?", [LedgerFixtures::uuid()->value, $fixture->run->id->value]),
    };
    expect($repo->claim($candidate, $policy))->toBeNull()
        ->and(collect($repo->scan($policy, 0))->filter())->toBeEmpty();
    $fixture->assertRetained();
})->with(['other_run', 'retired', 'schema', 'missing_profile', 'profile_limit', 'download_limit']);

test('захват отклоняет изменения поколений, признаки сметы и вторую версию после выборки', function (string $reason): void {
    $fixture = new BlobRetentionFixture('canonical');
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    $candidate = collect($repo->scan($policy, 0))->filter()->sole();
    expect($candidate)->not->toBeNull();
    $document = DB::table('prc_documents')->where('id', $fixture->document->id);
    $intent = DB::table('prc_operation_intents')->where('stage', 'download')->where('subject_id', (string) $fixture->document->id);
    match ($reason) {
        'title' => $document->update(['title' => 'Приложение_ЛСР-02-01.xlsx']),
        'cycle' => $document->increment('acquisition_cycle_seq'),
        'intent_generation' => $intent->update(['expected_head_generation' => $fixture->version->head->generation + 1]),
        'head' => $document->increment('head_generation'),
        'analysis' => DB::table('prc_document_versions')->where('id', $fixture->version->id)->increment('analysis_generation'),
        'pending' => $intent->update(['state' => 'pending']),
        'review' => DB::table('prc_ai_analyses')->where('analysis_run_id', $fixture->run->id->value)->update(['review_status' => 'rejected']),
        'same_hash_other_domain' => DocumentStorageFixtures::observe(
            new DocumentHead(Document::factory()->create()->id, 1, null),
            DocumentStorageFixtures::upload($fixture->original, DocumentStorageFixtures::domain()),
        ),
        'failed_download' => DB::transaction(function () use ($fixture, $intent): void {
            $id = new ProcessUuid($intent->sole()->id);
            $work = LedgerFixtures::storeWork(LedgerFixtures::downloadInput($fixture->document->id, $id), $id);
            DB::table('prc_process_work')->where('id', $work->value->value)->update(['state' => 'cancelled', 'reason_code' => 'cancelled']);
        }),
    };
    expect($repo->claim($candidate, $policy))->toBeNull()
        ->and(collect($repo->scan($policy, 0))->filter())->toBeEmpty();
    $fixture->assertRetained();
})->with(['title', 'cycle', 'intent_generation', 'head', 'analysis', 'pending', 'review', 'same_hash_other_domain', 'failed_download']);

test('сумма представления проверяется до маркировки оригинала', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $fixture = new BlobRetentionFixture;
    $before = $fixture->durable();
    $rep = DB::table('prc_document_representations')->where('id', $fixture->run->representationId)->sole();
    Storage::disk($rep->disk)->put($rep->storage_path, str_repeat('x', $rep->size_bytes));
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('failed=1')->assertExitCode(1);
    $fixture->assertRetained();
    expect($fixture->durable())->toBe($before);
});

test('переиспользование представления и анализа защищает обе стороны', function (string $kind): void {
    $source = new BlobRetentionFixture('canonical');
    $target = new BlobRetentionFixture('canonical');
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    expect(collect($repo->scan($policy, 0))->filter())->toHaveCount(2);
    if ($kind === 'representation') {
        $domain = $target->version->blob->domainId;
        $extra = DocumentStorageFixtures::upload('copied representation', $domain);
        DB::transaction(function () use ($target, $source, $domain, $extra): void {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            app(DocumentRepresentationRepository::class)->storeLocked(
                $target->version->head, $extra, LedgerFixtures::hash('alternate'), RepresentationKind::Text,
                'complete', 'fixture/2', 'text/plain', new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []),
                meta: ['reused_from_representation_id' => $source->run->representationId],
            );
        });
    } else {
        $id = LedgerFixtures::uuid();
        DB::insert('INSERT INTO prc_analysis_runs
            (id,document_version_id,representation_id,representation_hash,recipe_json,recipe_schema_version,
            recipe_hash,generation,expected_document_head_generation,expected_analysis_generation,requested_reason,
            publication_status,screening_result,screening_result_schema_version,screening_disposition,reused_from_run_id)
            SELECT ?,document_version_id,representation_id,representation_hash,recipe_json,recipe_schema_version,
            recipe_hash,generation,expected_document_head_generation,expected_analysis_generation,requested_reason,
            publication_status,screening_result,screening_result_schema_version,screening_disposition,?
            FROM prc_analysis_runs WHERE id=?', [$id->value, $source->run->id->value, $target->run->id->value]);
        Analysis::factory()->create([
            'document_version_id' => $target->version->id, 'analysis_run_id' => $id->value,
            'document_type' => 'protocol', 'superseded_at' => now(), 'finished_at' => now(),
            'result' => (new StoredScreeningResult(1.0, 'Протокол', EstimateCardinality::None, [], null, 1,
                new ScreeningDecision(ScreeningDisposition::Ignore, ScreeningDecisionReason::IgnoreRule, false)))->toArray(),
        ]);
    }
    expect(collect($repo->scan($policy, 0))->filter())->toBeEmpty();
    $source->assertRetained();
    $target->assertRetained();
})->with(['representation', 'analysis']);

test('повторная загрузка тех же байтов и согласованный пересчёт V1 допускают новый захват', function (): void {
    $fixture = new BlobRetentionFixture('v1');
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    $first = collect($repo->scan($policy, 0))->filter()->sole();
    expect($first)->not->toBeNull();
    $revision = DocumentStorageFixtures::observe($fixture->version->head,
        DocumentStorageFixtures::upload($fixture->original, $fixture->version->blob->domainId));
    expect($revision->id)->toBe($fixture->version->id);
    DB::table('prc_documents')->where('id', $fixture->document->id)->increment('acquisition_cycle_seq');
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeIntent(
        LedgerFixtures::uuid(), LedgerFixtures::hash('again'), StageCode::Download,
        new SubjectKey(SubjectKind::Document, $fixture->document->id), LedgerFixtures::hash('semantic'), LedgerFixtures::hash('access'),
        2, $revision->head->generation, IntentState::Terminal,
    ));
    expect($repo->claim($first, $policy))->toBeNull()
        ->and(collect($repo->scan($policy, 0))->filter())->not->toBeEmpty();
    $next = AiFixtures::pinScreening($fixture->run->representationId);
    DB::table('prc_ai_analyses')->where('analysis_run_id', $fixture->run->id->value)->update(['superseded_at' => now()]);
    DB::table('prc_analysis_runs')->where('id', $next->id->value)->update([
        'screening_result' => '{"document_type":"protocol","estimate_cardinality":"none","is_estimate_candidate":false}',
        'screening_result_schema_version' => 2, 'screening_disposition' => 'ignore',
    ]);
    Analysis::factory()->create([
        'document_version_id' => $fixture->version->id, 'analysis_run_id' => $next->id->value,
        'document_type' => 'protocol', 'finished_at' => now(),
        'result' => (new StoredScreeningResult(1.0, 'Протокол', EstimateCardinality::None, [], null, 1,
            new ScreeningDecision(ScreeningDisposition::Ignore, ScreeningDecisionReason::IgnoreRule, false)))->toArray(),
    ]);
    $candidate = collect($repo->scan($policy, 0))->filter()->sole();
    expect($candidate->runId)->toBe($next->id->value);
    $fixture->assertRetained();
});

test('через месяц после закрытия combined освобождает кандидата, но сохраняет смету', function (string $status, string $kind): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $f = new BlobRetentionFixture($kind === 'estimate' ? 'extract' : 'candidate');
    if ($kind === 'estimate') {
        Estimate::factory()->create([
            'analysis_id' => null, 'analysis_run_id' => $f->run->id->value,
            'document_version_id' => $f->version->id, 'procurement_id' => $f->document->procurement_id,
            'platform_id' => $f->document->platform_id,
        ]);
    }
    $now = Carbon::parse(DB::scalar('SELECT statement_timestamp()'))->utc();
    DB::table('prc_procurements')->where('id', $f->document->procurement_id)->update(['status' => $status]);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    $f->assertRetained();
    $f->event($status, $now->copy()->subMonthNoOverflow()->subDays(2));
    app(DocumentBlobEviction::class)->afterScreening($f->version->id);
    $f->assertRetained();
    if ($kind === 'estimate') {
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
        $f->assertRetained();
        $this->assertDatabaseHas('prc_estimates', ['document_version_id' => $f->version->id]);
    } else {
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
        Storage::disk($f->version->blob->disk)->assertMissing($f->version->blob->objectKey);
    }
    $this->assertDatabaseHas('prc_analysis_runs', ['id' => $f->run->id->value]);
})->with(['completed', 'cancelled'])->with(['candidate', 'estimate']);

test('немедленная очистка затрагивает лишь обработанную версию, а плановый проход подбирает остаток', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $first = new BlobRetentionFixture('retain');
    $second = new BlobRetentionFixture('ignore');
    $eviction = app(DocumentBlobEviction::class);
    $eviction->afterScreening($first->version->id);
    $eviction->afterScreening($first->version->id);
    Storage::disk($first->version->blob->disk)->assertMissing($first->version->blob->objectKey);
    $this->assertDatabaseHas('prc_analysis_runs', ['id' => $first->run->id->value, 'screening_disposition' => 'retain']);
    $second->assertRetained();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk($second->version->blob->disk)->assertMissing($second->version->blob->objectKey);
});

test('сметный признак на границе блоков защищает файл до истечения месяца и пропускает следующий документ', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $f = new BlobRetentionFixture(body: str_repeat(' ', 8191)."Локальный\nсметный расчёт");
    $next = new BlobRetentionFixture;
    app(DocumentBlobEviction::class)->afterScreening($f->version->id);
    $this->artisan('documents:blobs:gc --apply --limit=1')->expectsOutputToContain('evicted=1 skipped=1')->assertSuccessful();
    $f->assertRetained();
    Storage::disk($next->version->blob->disk)->assertMissing($next->version->blob->objectKey);
    DB::table('prc_procurements')->where('id', $f->document->procurement_id)->update(['status' => 'completed']);
    $f->event('completed', now()->subMonthsNoOverflow(2));
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk($f->version->blob->disk)->assertMissing($f->version->blob->objectKey);
});

test('незавершённое извлечение и поврежденный текст сохраняются даже после срока', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $cases = [new BlobRetentionFixture('extract'), new BlobRetentionFixture(body: "текст\xD0")];
    foreach ($cases as $f) {
        DB::table('prc_procurements')->where('id', $f->document->procurement_id)->update(['status' => 'cancelled']);
        $f->event('cancelled', now()->subMonthsNoOverflow(2));
    }
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    foreach ($cases as $f) {
        $f->assertRetained();
    }
});

test('повреждённый первый объект не мешает очистить следующий', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $f = new BlobRetentionFixture;
    $next = new BlobRetentionFixture;
    $blob = $f->version->blob;
    Storage::disk($blob->disk)->put($blob->objectKey, 'corrupt');
    $this->artisan('documents:blobs:gc --apply --limit=1')->expectsOutputToContain('evicted=1 skipped=0 failed=1')->assertExitCode(1);
    Storage::disk($blob->disk)->assertExists($blob->objectKey);
    Storage::disk($next->version->blob->disk)->assertMissing($next->version->blob->objectKey);
});

test('after_analysis сохраняет опубликованную смету и незавершённое извлечение', function (): void {
    config(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_analysis',
        'documents.retention.after_analysis_hours' => 24]);
    $then = Carbon::parse(DB::scalar('SELECT statement_timestamp()'))->subHours(25);
    $negative = new BlobRetentionFixture('ignore', finished: $then);
    $published = new BlobRetentionFixture('published', "[page:1]\nЛокальная смета", $then);
    $pending = new BlobRetentionFixture('extract', finished: $then);
    $fresh = new BlobRetentionFixture;
    $estimate = Estimate::factory()->create([
        'analysis_id' => null, 'analysis_run_id' => $published->run->id->value,
        'document_version_id' => $published->version->id, 'procurement_id' => $published->document->procurement_id,
        'platform_id' => $published->document->platform_id, 'created_at' => $then,
    ]);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    DB::table('prc_analysis_runs')->where('id', $published->run->id->value)->update([
        'publication_status' => 'published', 'publication_digest' => DB::raw("decode(repeat('ab', 32), 'hex')"),
    ]);
    DB::table('prc_document_versions')->where('id', $published->version->id)->update(['published_analysis_run_id' => $published->run->id->value]);
    config(['documents.retention.after_analysis_hours' => 48]);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
    config(['documents.retention.after_analysis_hours' => 24]);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    $this->assertDatabaseHas('prc_estimates', ['id' => $estimate->id]);
    Storage::disk($negative->version->blob->disk)->assertMissing($negative->version->blob->objectKey);
    $published->assertRetained();
    $pending->assertRetained();
    $fresh->assertRetained();
});

test('GC применяет возраст unprocessable без анализа и не трогает пустой архив или закреплённый файл', function (): void {
    config(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined',
        'documents.retention.after_analysis_hours' => 6]);
    $then = Carbon::parse(DB::scalar('SELECT statement_timestamp()'))->subHours(7);
    $expired = new BlobRetentionFixture('unprocessable', finished: $then);
    $fresh = new BlobRetentionFixture('unprocessable', finished: $then->copy()->addHours(2));
    $pinned = new BlobRetentionFixture('unprocessable', finished: $then);
    $empty = new BlobRetentionFixture('expanded', finished: $then);
    DB::table('prc_documents')->where('id', $pinned->document->id)->update(['retention_pinned_at' => now()]);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    $expired->assertRetained();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    $blob = $expired->version->blob;
    Storage::disk($blob->disk)->assertMissing($blob->objectKey);
    $this->assertDatabaseHas('prc_document_versions', ['id' => $expired->version->id, 'blob_id' => $blob->id->value]);
    $fresh->assertRetained();
    $empty->assertRetained();
    $pinned->assertRetained();
});

test('смета, созданная после отбора, отменяет удаление при захвате во всех режимах', function (RetentionMode $mode): void {
    $then = Carbon::parse(DB::scalar('SELECT statement_timestamp()'))->subMonthsNoOverflow(2);
    $f = new BlobRetentionFixture(finished: $then);
    DB::table('prc_procurements')->where('id', $f->document->procurement_id)->update(['status' => 'completed']);
    $f->event('completed', $then);
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy($mode);
    $candidate = collect($repo->scan($policy, 0))->filter()->sole();
    expect($candidate)->not->toBeNull();
    Estimate::factory()->create([
        'analysis_id' => null, 'analysis_run_id' => $f->run->id->value, 'document_version_id' => $f->version->id,
        'procurement_id' => $f->document->procurement_id, 'platform_id' => $f->document->platform_id,
    ]);
    expect($repo->claim($candidate, $policy))->toBeNull()
        ->and(collect($repo->scan($policy, 0))->filter())->toBeEmpty();
    $f->assertRetained();
})->with(RetentionMode::cases());

test('сироты делят лимит с оригиналами, свежие блобы и ссылки на артефакты защищены', function (): void {
    config(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $original = new BlobRetentionFixture;
    $owner = new BlobRetentionFixture;
    $domain = DocumentStorageFixtures::domain();
    $blobs = [];
    foreach (['old', 'fresh', 'fixture', 'raw'] as $name) {
        $upload = DocumentStorageFixtures::upload($name, $domain);
        $blobs[$name] = DB::transaction(function () use ($domain, $upload) {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(ArtifactRepository::class)->acquireLocked($upload);
        });
    }
    DB::table('prc_document_blobs')->where('id', '<>', $blobs['fresh']->id->value)
        ->update(['verified_at' => DB::raw("clock_timestamp()-interval '61 minutes'")]);
    Fixture::factory()->create(['storage_path' => $blobs['fixture']->objectKey, 'disk' => null]);
    Estimate::factory()->create([
        'analysis_id' => null, 'analysis_run_id' => $owner->run->id->value, 'document_version_id' => $owner->version->id,
        'procurement_id' => $owner->document->procurement_id, 'platform_id' => $owner->document->platform_id,
        'raw_result_ref' => $blobs['raw']->objectKey, 'raw_result_disk' => $blobs['raw']->disk,
    ]);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=2')->expectsOutputToContain('orphans=1')->assertSuccessful();
    $this->artisan('documents:blobs:gc --apply --limit=1')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk('local')->assertMissing($original->version->blob->objectKey);
    Storage::disk('local')->assertExists($blobs['old']->objectKey);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk('local')->assertMissing($blobs['old']->objectKey);
    $this->assertDatabaseMissing('prc_document_blobs', ['id' => $blobs['old']->id->value]);
    $this->assertDatabaseHas('prc_storage_domains', ['id' => $domain->value, 'accounted_durable_bytes' => strlen('freshfixtureraw')]);
    foreach (['fresh', 'fixture', 'raw'] as $name) {
        Storage::disk('local')->assertExists($blobs[$name]->objectKey);
    }
    $owner->assertRetained();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
});

test('combined немедленно удаляет подтверждённый протокол с явным отрицанием', function (): void {
    config(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $f = new BlobRetentionFixture('canonical', 'Протокол. Смета отсутствует.', summary: 'Смета отсутствует');
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk($f->version->blob->disk)->assertMissing($f->version->blob->objectKey);
});

test('после подтверждения несметы освобождаются байты представления без потери истории', function (bool $immediate): void {
    config(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined',
        'documents.retention.representations_enabled' => $immediate]);
    $f = new BlobRetentionFixture('retain');
    $rep = DB::table('prc_document_representations')->where('id', $f->run->representationId)->sole();
    $before = $f->durable();
    app(DocumentBlobEviction::class)->afterScreening($f->version->id);
    if (! $immediate) {
        Storage::disk($rep->disk)->assertExists($rep->storage_path);
        $this->artisan('documents:representations:gc --non-estimates --apply')->assertFailed();
        config(['documents.retention.representations_enabled' => true]);
        $this->artisan('documents:representations:gc --non-estimates')->expectsOutputToContain('eligible=1')->assertSuccessful();
        Storage::disk($rep->disk)->assertExists($rep->storage_path);
        $this->artisan('documents:representations:gc --non-estimates --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    }
    Storage::disk($rep->disk)->assertMissing($rep->storage_path);
    $this->assertDatabaseHas('prc_analysis_runs', ['id' => $f->run->id->value, 'representation_id' => $rep->id]);
    $this->assertDatabaseHas('prc_document_representations', ['id' => $rep->id, 'blob_id' => $rep->blob_id]);
    $this->artisan('documents:representations:gc --non-estimates --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    expect($f->durable())->toBe($before - $f->version->blob->sizeBytes - $rep->size_bytes)
        ->and(app(DocumentWorkRepository::class)->needsRepresentationRestore($f->version->id))->toBeTrue();
})->with([true, false]);

test('повторная проверка перед удалением представления защищает закрепление и общие байты', function (bool $shared): void {
    config(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined',
        'documents.retention.representations_enabled' => false]);
    $f = new BlobRetentionFixture;
    app(DocumentBlobEviction::class)->afterScreening($f->version->id);
    config(['documents.retention.representations_enabled' => true]);
    $repo = app(EvictedDocumentRepository::class);
    $row = $repo->representations(10)[$f->run->representationId];
    expect($row)->not->toBeNull();
    if ($shared) {
        $other = Document::factory()->create();
        DocumentStorageFixtures::observe(new DocumentHead($other->id, 1, null),
            DocumentStorageFixtures::upload(Storage::disk($row->string('disk'))->get($row->string('object_key')), $f->version->blob->domainId));
    } else {
        DB::table('prc_documents')->where('id', $f->document->id)->update(['retention_pinned_at' => now()]);
    }
    expect($repo->claimRepresentation($row))->toBeNull();
    Storage::disk($row->string('disk'))->assertExists($row->string('object_key'));
})->with([true, false]);
