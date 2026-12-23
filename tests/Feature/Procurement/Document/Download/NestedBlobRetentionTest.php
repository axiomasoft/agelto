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
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\RetentionMode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Exceptions\Procurement\Document\BlobIntegrityMismatchException;
use App\Exceptions\Procurement\Document\DocumentHeadChanged;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\PartitionCoverage;
use App\Services\Procurement\Document\Retention\ArchiveMemberVerification;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelSettings\Exceptions\MissingSettings;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;
use Tests\Support\RefreshesIntelDatabase;

uses(RefreshesIntelDatabase::class);

pest()->group('document-storage-and-references');

beforeEach(function (): void {
    StoredDocumentFixtures::reset();
    config()->set(['documents.disk' => 'local', 'documents.download.disk' => 'local']);
});

final readonly class NestedRetentionFixture
{
    public Document $document;

    public DocumentRevision $version;

    public DocumentRevision $archive;

    public Document $parent;

    public AnalysisRunSnapshot $run;

    public string $original;

    public function __construct(string $scenario = 'ignore')
    {
        $procurement = Procurement::factory()->create();
        expect(DB::table('prc_platforms')->where('id', $procurement->platform_id)->value('code'))->toBe('eis');
        $profile = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null]);
        app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions('eis', [
            new SourceTargetDefinition('card', 'download', CanonicalOrigin::fromUrl('https://zakupki.gov.ru/'), [$profile], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        $this->parent = Document::factory()->create([
            'procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id,
            'title' => 'docs.zip', 'source_url' => null, 'source_document_key' => 'eis:document:'.$procurement->id,
            'source_key_version' => 1, 'access_schema_version' => 1, 'access_descriptor_version' => 1,
            'reference_observed_at' => now(), 'acquisition_cycle_seq' => 1,
            'access_descriptor' => json_encode([
                'url' => 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid='.$procurement->id,
                'expires_at' => null,
            ], JSON_THROW_ON_ERROR),
        ]);
        $id = $this->parent->id;
        DB::table('prc_procurement_documents')->insert(['procurement_id' => $procurement->id, 'document_id' => $id, 'observed_at' => now()]);
        $key = ContentHash::of("document-acquisition:{$id}:1");
        DB::transaction(fn () => app(WorkStoreRepository::class)->storeIntent(
            ProcessUuid::derived('document-intent:'.$key->hex), $key, StageCode::Download,
            new SubjectKey(SubjectKind::Document, $id), ContentHash::of('document-reference:v1'), LedgerFixtures::hash('access'),
            1, 1, IntentState::Terminal,
        ));

        $domain = DocumentStorageFixtures::domain();
        $plain = $scenario === 'plain';
        $filename = $plain ? 'protocol.txt' : 'protocol.pdf';
        $this->original = $plain ? "[page:1]\nПротокол приёмки" : '%PDF-retention-'.$id;
        $path = PipelineTemporaryFile::create(prefix: 'retention_', extension: 'zip');
        try {
            $zip = new ZipArchive;
            expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
            $entry = $scenario === 'missing_path' ? 'docs/another.pdf' : 'docs/'.$filename;
            $bytes = match ($scenario) {
                'different_hash' => str_replace('PDF', 'pdf', $this->original),
                'different_size' => $this->original.'extra',
                default => $this->original,
            };
            expect($zip->addFromString($entry, $bytes))->toBeTrue();
            if ($scenario === 'file_limit') {
                expect($zip->addFromString('docs/second.txt', 'second'))->toBeTrue();
            }
            expect($zip->close())->toBeTrue();
            $this->archive = DocumentStorageFixtures::observe(new DocumentHead($id, 1, null),
                DocumentStorageFixtures::upload($scenario === 'invalid' ? 'not a zip' : (string) file_get_contents($path), $domain),
                new SourceDocumentMetadata('docs.zip', 'application/zip', detectedExtension: 'zip'));
        } finally {
            @unlink($path);
        }
        DB::table('prc_documents')->where('id', $id)->update(['status' => 'expanded']);
        $this->document = Document::factory()->create([
            'procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id,
            'parent_document_id' => $id, 'archive_depth' => 1, 'source_url' => null, 'title' => $filename,
        ]);
        $id = $this->document->id;
        DB::table('prc_procurement_documents')->insert(['procurement_id' => $procurement->id, 'document_id' => $id, 'observed_at' => now()]);
        $this->version = DocumentStorageFixtures::observe(new DocumentHead($id, 1, null),
            DocumentStorageFixtures::upload($this->original, $domain),
            new SourceDocumentMetadata($filename, $plain ? 'text/plain' : 'application/pdf', parentVersionId: $this->archive->id,
                normalizedEntryPath: 'docs/'.$filename, childOrdinal: 0));
        DB::table('prc_document_version_runtime_states')->insert([
            'document_version_id' => $this->archive->id, 'namespace' => 'archive_inventory',
            'payload' => json_encode(['members_sha256_v1' => ArchiveInventory::digest($this->archive->id), 'children' => [$id], 'skipped' => 0, 'expected' => 1, 'exclusions' => [], 'complete' => true], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($plain) {
            $domain = DocumentStorageFixtures::domain(prefix: 'representation');
        }
        $text = DocumentStorageFixtures::upload($plain ? $this->original : "[page:1]\nПротокол {$id}", $domain);
        $representationId = DB::transaction(function () use ($domain, $text): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(DocumentRepresentationRepository::class)->storeLocked(
                $this->version->head, $text, LedgerFixtures::hash('prepare'), RepresentationKind::Text,
                'complete', 'fixture/1', 'text/plain', new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []),
            );
        });
        DB::table('prc_documents')->where('id', $id)->update(['status' => 'prepared']);
        $this->run = AiFixtures::pinScreening($representationId);
        $decision = new ScreeningDecision(ScreeningDisposition::Ignore, ScreeningDecisionReason::IgnoreRule, false);
        $result = (new StoredScreeningResult(1.0, 'Протокол', EstimateCardinality::None, [], null, 1, $decision))->toArray();
        DB::table('prc_analysis_runs')->where('id', $this->run->id->value)->update([
            'screening_result' => json_encode($scenario === 'candidate' ? [
                'document_type' => 'protocol', 'estimate_cardinality' => 'none', 'is_estimate_candidate' => true,
            ] : $result, JSON_THROW_ON_ERROR),
            'screening_result_schema_version' => 2, 'screening_disposition' => 'ignore',
        ]);
        Analysis::factory()->create([
            'document_version_id' => $this->version->id, 'analysis_run_id' => $this->run->id->value,
            'document_type' => 'protocol', 'result' => $result, 'finished_at' => now(),
        ]);
    }

    public function assertRetained(): void
    {
        $blob = $this->version->blob;
        expect(Storage::disk($blob->disk)->get($blob->objectKey))->toBe($this->original);
        $row = DB::table('prc_document_blobs')->where('id', $blob->id->value)->sole();
        expect($row->deletion_marked_at)->toBeNull()->and($row->evicted_at)->toBeNull();
    }

    public function close(Carbon $at): void
    {
        DB::table('prc_procurements')->where('id', $this->document->procurement_id)->update(['status' => 'completed']);
        app(PartitionCoverage::class)->ensureMonths('prc_events', [$at]);
        DB::table('prc_events')->insert([
            'procurement_id' => $this->document->procurement_id, 'event_type' => 'status_changed',
            'field' => 'status', 'new_value' => 'completed', 'occurred_at' => $at->toIso8601String(),
        ]);
    }
}

test('очистка удаляет только разобранное вложение и сохраняет архив и анализ', function (bool $candidate): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $f = new NestedRetentionFixture($candidate ? 'candidate' : 'ignore');
    $service = app(DocumentBlobEviction::class);
    if (! $candidate) {
        $item = app(BlobRetentionRepository::class)->forScreening($f->version->id, new BlobRetentionPolicy(RetentionMode::AfterProcessing));
        $verification = app(ArchiveMemberVerification::class);
        expect($item?->archiveMemberPath)->toBe('docs/protocol.pdf')
            ->and(fn () => DB::transaction(fn () => $verification->verify($item)))->toThrow(DomainException::class)
            ->and($verification->verify($item))->toBeTrue();
        $f->assertRetained();
    }
    $service->afterScreening($f->version->id);
    if ($candidate) {
        $f->assertRetained();
        $policy = new BlobRetentionPolicy(RetentionMode::Combined);
        $repo = app(BlobRetentionRepository::class);
        expect(collect($repo->scan($policy, $f->parent->id))->filter())->toBeEmpty();
        $f->close(Carbon::parse(DB::scalar('SELECT statement_timestamp()'))->utc()->subMonthsNoOverflow(2));
        $item = collect($repo->scan($policy, $f->parent->id))->filter()->sole();
        expect($item->archive)->toEqual($f->archive->blob)
            ->and($service->evict($item, $policy))->toBeTrue();
    }
    Storage::disk($f->version->blob->disk)->assertMissing($f->version->blob->objectKey);
    $archive = $f->archive->blob;
    expect(hash('sha256', Storage::disk($archive->disk)->get($archive->objectKey)))->toBe($archive->hash->hex);
    $this->assertDatabaseHas('prc_analysis_runs', ['id' => $f->run->id->value]);
    $this->assertDatabaseHas('prc_document_versions', ['id' => $f->version->id, 'parent_version_id' => $f->archive->id]);
    $this->assertDatabaseHas('prc_document_blobs', ['id' => $archive->id->value, 'deletion_marked_at' => null]);
})->with([false, true]);

test('повреждённая копия архива не даёт разрешения удалить вложение', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $f = new NestedRetentionFixture;
    $archive = $f->archive->blob;
    $disk = Storage::disk($archive->disk);
    $bytes = $disk->get($archive->objectKey);
    $bytes[30] = chr(ord($bytes[30]) ^ 1);
    $disk->put($archive->objectKey, $bytes);
    expect(fn () => app(DocumentBlobEviction::class)->afterScreening($f->version->id))
        ->toThrow(BlobIntegrityMismatchException::class);
    $f->assertRetained();
});

test('изменения источника и общие ссылки отменяют разрешение на очистку вложения', function (string $change): void {
    $f = new NestedRetentionFixture;
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    $repo = app(BlobRetentionRepository::class);
    $item = $repo->forScreening($f->version->id, $policy);
    expect($item?->archive)->toEqual($f->archive->blob);
    $parent = DB::table('prc_documents')->where('id', $f->parent->id);
    match ($change) {
        'replace' => DocumentStorageFixtures::observe($f->archive->head, DocumentStorageFixtures::upload('replacement', $f->archive->blob->domainId)),
        'depth_limit' => config()->set('ai.prepare.archive.max_depth', 0),
        'pin' => $parent->update(['retention_pinned_at' => now()]),
        'removed' => $parent->update(['removed_at' => now()]),
        'nested' => $parent->update(['archive_depth' => 1, 'parent_document_id' => Document::factory()->create()->id]),
        'expired' => $parent->update(['access_descriptor' => '{"url":"https://zakupki.gov.ru/archive.zip","expires_at":"2000-01-01T00:00:00Z"}']),
        'host' => $parent->update(['access_descriptor' => '{"url":"https://example.test/archive.zip","expires_at":null}']),
        'shared' => DocumentStorageFixtures::observe(new DocumentHead(Document::factory()->create()->id, 1, null),
            DocumentStorageFixtures::upload($f->original, $f->version->blob->domainId)),
    };
    expect($repo->claim($item, $policy))->toBeNull()
        ->and($repo->forScreening($f->version->id, $policy))->toBeNull();
    $f->assertRetained();
})->with(['replace', 'depth_limit', 'pin', 'removed', 'nested', 'expired', 'host', 'shared']);

test('завершившийся ремонт архива требует новой проверки извлечения вложения', function (): void {
    $f = new NestedRetentionFixture('ignore');
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    $item = $repo->forScreening($f->version->id, $policy);
    expect($item?->archive)->toEqual($f->archive->blob);
    $repairs = app(ArtifactRepairRepository::class);
    $claim = $repairs->beginLocalRepair($f->archive->blob, takeoverStopped: false) ?? throw new LogicException('Missing repair claim.');
    expect($claim)->not->toBe('');
    $repairs->finishVerifiedRepair($f->archive->blob, $claim);
    $fresh = $repo->forScreening($f->version->id, $policy);
    expect($fresh?->archive)->toEqual($f->archive->blob)
        ->and($fresh->snapshotHash)->not->toBe($item->snapshotHash)
        ->and($repo->claim($item, $policy))->toBeNull();
    $f->assertRetained();
});

test('отказ пробного восстановления защищает вложение даже при верном SHA-256 самого архива', function (string $scenario): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $f = new NestedRetentionFixture($scenario);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);
    $candidate = app(BlobRetentionRepository::class)->forScreening($f->version->id, $policy);
    expect($candidate?->archiveMemberPath)->toBe('docs/protocol.pdf');
    if ($scenario === 'file_limit') {
        config()->set('ai.prepare.archive.max_files', 1);
    }
    if ($scenario === 'missing_settings') {
        app()->forgetInstance(DocumentAcquisitionSettings::class);
        app()->bind(DocumentAcquisitionSettings::class, static function (): never {
            throw MissingSettings::create(DocumentAcquisitionSettings::class, ['archive_max_files'], 'loading');
        });
    }
    $workspace = PipelineTemporaryFile::createDirectory('nested_retention_test_');
    $originalRoot = config('documents.temporary_directory');
    $path = getenv('PATH');
    try {
        config()->set('documents.temporary_directory', $workspace);
        if ($scenario === 'missing_python') {
            Log::spy();
            putenv('PATH='.$workspace);
        }
        expect(app(DocumentBlobEviction::class)->evict($candidate, $policy))->toBeFalse()
            ->and(DB::table('prc_document_versions')->where('parent_version_id', $f->archive->id)->count())->toBe(1)
            ->and(DB::table('prc_process_work')->count())->toBe(0)
            ->and(glob($workspace.'/*'))->toBe([]);
        if ($scenario === 'missing_python') {
            Log::shouldHaveReceived('warning')->once()->with('cleanup.archive_verification_unavailable', [
                'blob_id' => $candidate->blob->id->value,
                'reason' => 'tool_supervisor_unavailable',
            ]);
        }
    } finally {
        putenv($path === false ? 'PATH' : 'PATH='.$path);
        config()->set('documents.temporary_directory', $originalRoot);
        PipelineTemporaryFile::deleteDirectory($workspace);
    }
    $f->assertRetained();
})->with(['invalid', 'different_hash', 'different_size', 'missing_path', 'file_limit', 'missing_settings', 'missing_python']);

test('после очистки вложения плановая перепроверка не заменяет единственную версию архива', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $f = new NestedRetentionFixture;
    DB::table('prc_documents')->where('id', $f->parent->id)->update(['next_revalidation_due_at' => now()->subDay()]);
    $repository = app(DocumentWorkRepository::class);
    expect($repository->dueRevalidationDocumentIds())->toContain($f->parent->id);
    app(DocumentBlobEviction::class)->afterScreening($f->version->id);
    Storage::disk($f->version->blob->disk)->assertMissing($f->version->blob->objectKey);
    expect($repository->dueRevalidationDocumentIds())->not->toContain($f->parent->id);
    $allocated = DB::transaction(fn () => $repository->allocateRevalidationLocked(
        $f->parent->id, ProcessUuid::derived('revalidate-parent'),
    ));
    expect($allocated)->toBeNull();
    $replacement = DocumentStorageFixtures::upload('different archive', $f->archive->blob->domainId);
    expect(fn () => DocumentStorageFixtures::observe($f->archive->head, $replacement))->toThrow(DocumentHeadChanged::class);
    $this->assertDatabaseHas('prc_documents', ['id' => $f->parent->id, 'current_version_id' => $f->archive->id]);
});

test('GC сначала освобождает вложение и только затем архив', function (string $status): void {
    config(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined',
        'documents.retention.after_analysis_hours' => 1]);
    $f = new NestedRetentionFixture;
    if ($status === 'unprocessable') {
        DB::table('prc_documents')->where('id', $f->document->id)->update([
            'status' => $status, 'updated_at' => now()->subHours(2),
        ]);
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
        $f->assertRetained();
        Storage::disk($f->archive->blob->disk)->assertExists($f->archive->blob->objectKey);

        return;
    }
    $archive = $f->archive->blob;
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    $f->assertRetained();
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk($archive->disk)->assertExists($archive->objectKey);
    Storage::disk($f->version->blob->disk)->assertMissing($f->version->blob->objectKey);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk($archive->disk)->assertMissing($archive->objectKey);
    $this->assertDatabaseHas('prc_document_versions', ['id' => $f->version->id, 'parent_version_id' => $f->archive->id]);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('eligible=0')->assertSuccessful();
})->with(['prepared', 'unprocessable']);

test('незавершённое удаление, неразобранное вложение и кандидат после срока сохраняют архив', function (string $state): void {
    config(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $f = new NestedRetentionFixture($state);
    $policy = new BlobRetentionPolicy(RetentionMode::Combined);
    $repo = app(BlobRetentionRepository::class);
    if ($state === 'pending') {
        expect($repo->claim(collect($repo->scan($policy, 0))->filter()->sole(), $policy))->not->toBeNull();
    } elseif ($state === 'candidate') {
        $f->close(Carbon::parse(DB::scalar('SELECT statement_timestamp()'))->utc()->subMonthsNoOverflow(2));
        expect(app(DocumentBlobEviction::class)->evict(collect($repo->scan($policy, 0))->filter()->sole(), $policy))->toBeTrue();
    } else {
        DB::table('prc_documents')->where('id', $f->document->id)->update(['status' => 'downloaded']);
    }
    expect(collect($repo->scan($policy, 0))->filter())->toBeEmpty();
    Storage::disk($f->archive->blob->disk)->assertExists($f->archive->blob->objectKey);
})->with(['pending', 'candidate', 'downloaded']);

test('после отбора архив защищают закрепление и новая работа', function (string $change): void {
    config(['documents.retention.enabled' => true, 'documents.retention.policy' => 'combined']);
    $f = new NestedRetentionFixture;
    app(DocumentBlobEviction::class)->afterScreening($f->version->id);
    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::Combined);
    $candidate = collect($repo->scan($policy, 0))->filter()->sole();
    expect($candidate->blob)->toEqual($f->archive->blob);
    match ($change) {
        'pinned' => DB::table('prc_documents')->where('id', $f->parent->id)->update(['retention_pinned_at' => now()]),
        'no_inventory' => DB::table('prc_document_version_runtime_states')->where('document_version_id', $f->archive->id)
            ->where('namespace', 'archive_inventory')->delete(),
        'skipped', 'missing_child', 'wrong_count', 'excluded', 'changed_digest', 'legacy_inventory' => DB::table('prc_document_version_runtime_states')->where('document_version_id', $f->archive->id)
            ->where('namespace', 'archive_inventory')->update(['payload' => json_encode([
                ...($change === 'legacy_inventory' ? [] : ['members_sha256_v1' => $change === 'changed_digest' ? str_repeat('0', 64) : ArchiveInventory::digest($f->archive->id)]),
                'complete' => true, 'children' => $change === 'missing_child' ? [] : [$f->document->id],
                'expected' => $change === 'wrong_count' ? 2 : 1, 'exclusions' => $change === 'excluded' ? ['missing'] : [],
                'skipped' => $change === 'skipped' ? 1 : 0,
            ], JSON_THROW_ON_ERROR)]),
        'child_pin' => DB::table('prc_documents')->where('id', $f->document->id)->update(['retention_pinned_at' => now()]),
        'ready' => DB::transaction(fn () => LedgerFixtures::storeWork(new PrepareInput($f->archive->id, LedgerFixtures::hash('prepare')))),
    };
    expect($repo->claim($candidate, $policy))->toBeNull();
    Storage::disk($f->archive->blob->disk)->assertExists($f->archive->blob->objectKey);
    $held = in_array($change, ['no_inventory', 'skipped', 'missing_child', 'wrong_count', 'excluded', 'changed_digest', 'legacy_inventory'], true);
    expect(app(DocumentBackpressure::class)->snapshot(report: true)->quarantineBytes)
        ->toBe($held ? $f->archive->blob->sizeBytes : 0);
})->with(['pinned', 'child_pin', 'ready', 'no_inventory', 'missing_child', 'skipped', 'wrong_count', 'excluded', 'changed_digest', 'legacy_inventory']);

test('повтор без ZIP и исходника требует действующую квитанцию каждого вложения', function (bool $revoke): void {
    config(['intel.ir.enabled' => true, 'documents.retention.enabled' => true,
        'documents.retention.representations_enabled' => true, 'documents.retention.policy' => 'combined']);
    $f = new NestedRetentionFixture('plain');
    $sha = hash('sha256', $f->original);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $f->original, 'txt');
    expect(app(DocumentIrProof::class)->publish($f->version->id, $sha, $sha, $ir))->toBeTrue();
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    app(DocumentBlobEviction::class)->afterScreening($f->version->id);
    $rep = DB::table('prc_document_representations')->where('id', $f->run->representationId)->sole();
    Storage::disk($rep->disk)->assertMissing($rep->storage_path);
    Storage::disk($f->version->blob->disk)->assertMissing($f->version->blob->objectKey);
    $archive = $f->archive->blob;
    Storage::disk($archive->disk)->assertExists($archive->objectKey);
    $this->artisan('documents:blobs:gc')->expectsOutputToContain('eligible=1')->assertSuccessful();
    if ($revoke) {
        app(DocumentIrStore::class)->redact($sha);
        $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
        Storage::disk($archive->disk)->assertExists($archive->objectKey);

        return;
    }
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=1')->assertSuccessful();
    Storage::disk($archive->disk)->assertMissing($archive->objectKey);
    $this->artisan('documents:blobs:gc --apply')->expectsOutputToContain('evicted=0')->assertSuccessful();
    Storage::shouldReceive('disk')->never();
    expect(app(AnalysisRepresentation::class)->text($f->run))->toBe($f->original);
})->with([true, false]);
