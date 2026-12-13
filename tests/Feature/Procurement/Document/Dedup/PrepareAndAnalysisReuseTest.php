<?php

declare(strict_types=1);

use App\Actions\Procurement\Ai\ReviewAnalysisAction;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\PdfBatchText;
use App\Dto\Procurement\Document\Prepare\PreparedBatch;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Document\Prepare\ReusedPreparedDocument;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\CorrectionReason;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisResultProjectionRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\PrepareFinalizer;
use App\Repositories\Procurement\Document\PrepareStorageRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\PrepareHandler;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\PrepareStageCodec;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Extraction\AnalysisReuseService;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Extraction\Orchestration\RerunAnalysisAction;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Prepare\PrepareReuseService;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\DocumentAcquisitionSettings;
use App\Settings\EstimateParsingSettings;
use ControLlm\Application\Schema\CanonicalJson;
use Database\Seeders\ParsingDictionarySeeder;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\LaravelSettings\Exceptions\MissingSettings;
use Tests\Support\Doubles\DefaultEnvTargetSelector;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

pest()->group('document-processing', 'analysis-execution');

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

test('PrepareReuseService переиспользует завершённое представление по content_hash и обходит OCR/LibreOffice без новых байт в S3', function (): void {
    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.prepare.temporary_domain', DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'));
    config()->set('documents.prepare.disk', 'local');

    $policy = app(PreparePolicy::class);
    $effectiveRulesHash = PrepareReuseService::computeEffectiveRulesHash();
    ExecutionFixtures::authority([StageCode::Prepare]);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));

    $rawPdf = '%PDF-1.7 identical estimate payload';
    $doc1 = DocumentStorageFixtures::document();
    $rev1 = DocumentStorageFixtures::observe(
        new DocumentHead($doc1->id, 1, null),
        DocumentStorageFixtures::upload($rawPdf, $domain),
        new SourceDocumentMetadata('estimate_a.pdf', 'application/pdf'),
    );

    $reprText = "[page:1]\nЛСР 02-01-01 Устройство фундаментов\n";
    $reprUpload = DocumentStorageFixtures::upload($reprText, $domain);
    $coverage = new RepresentationCoverage(
        CoverageUnit::Page,
        1,
        [new DocumentRange(0, 1)],
        [],
        [new PreparePage(1, PageTextStatus::NativeText)],
        'complete',
    );
    $repr1Id = app(ProcessTransaction::class)->run(function () use ($domain, $rev1, $reprUpload, $policy, $coverage, $effectiveRulesHash): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            head: $rev1->head,
            artifact: $reprUpload,
            recipe: $policy->hash,
            kind: RepresentationKind::Text,
            rangeKey: 'complete',
            toolVersion: $policy->toolsVersion,
            mime: 'text/plain',
            coverage: $coverage,
            meta: ['rules_hash' => $effectiveRulesHash],
            pageCount: 1,
            tokenEstimate: 12,
        );
    });

    // Second identical file on another procurement & document.
    $doc2 = DocumentStorageFixtures::document();
    $rev2 = DocumentStorageFixtures::observe(
        new DocumentHead($doc2->id, 1, null),
        DocumentStorageFixtures::upload($rawPdf, $domain),
        new SourceDocumentMetadata('estimate_copy.pdf', 'application/pdf'),
    );

    $work = new WorkId(LedgerFixtures::uuid());
    $input = new PrepareInput($rev2->id, $policy->hash);
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $work,
        input: $input,
        inputRevision: $rev2->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    // Mock PdfPreparationTools that MUST NOT be invoked because PrepareReuseService short-circuits.
    $tools = Mockery::mock(PdfPreparationTools::class);
    $tools->shouldNotReceive('probe');
    $tools->shouldNotReceive('renderPage');
    $tools->shouldNotReceive('extractText');

    $handler = app()->makeWith(PrepareHandler::class, ['tools' => $tools]);
    $lease = FinalizeFixtures::running($work);
    $context = app(ExecutionContextFactory::class)->open($lease);

    $blobsBefore = DB::table('prc_document_blobs')->count();
    $outcome = $handler->execute($input, $context);

    expect($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result)->toBeInstanceOf(ReusedPreparedDocument::class);

    // PrepareStageCodec roundtrip check
    $codec = new PrepareStageCodec;
    $roundtrip = $codec->decodeResult($codec->encodeResult($outcome->result));
    expect($roundtrip)->toEqual($outcome->result);

    app(WorkFinalizer::class)->finish($lease, $outcome);

    $repr2 = DB::table('prc_document_representations')->where('document_version_id', $rev2->id)->sole();
    $repr1 = DB::table('prc_document_representations')->where('id', $repr1Id)->sole();

    expect(DB::table('prc_document_blobs')->count())->toBe($blobsBefore)
        ->and($repr2->blob_id)->toBe($repr1->blob_id)
        ->and($repr2->storage_path)->toBe($repr1->storage_path)
        ->and($repr2->coverage_manifest)->toBe($repr1->coverage_manifest)
        ->and(json_decode($repr2->meta, true, flags: JSON_THROW_ON_ERROR)['reused_from_representation_id'])->toBe($repr1Id)
        ->and(DB::table('prc_documents')->where('id', $doc2->id)->value('status'))->toBe('prepared')
        ->and(DB::table('prc_operation_intents')->where('stage', 'screening')->where('subject_id', (string) $rev2->id)->where('state', 'pending')->count())->toBe(1);
});

test('PrepareReuseService блокирует переиспользование неполных, удаляемых, битых представлений и при несовпадении rules_hash, домена/диска или отсутствии page-proof', function (): void {
    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.prepare.temporary_domain', DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'));
    config()->set('documents.prepare.disk', 'local');

    $policy = app(PreparePolicy::class);
    $effectiveRulesHash = PrepareReuseService::computeEffectiveRulesHash();
    $rawBytes = '%PDF-1.7 guard-check';

    $doc1 = DocumentStorageFixtures::document();
    $rev1 = DocumentStorageFixtures::observe(new DocumentHead($doc1->id, 1, null), DocumentStorageFixtures::upload($rawBytes, $domain));
    $reprUpload = DocumentStorageFixtures::upload("[page:1]\nok text\n", $domain);

    // 1) Incomplete coverage_manifest (complete=false) must NEVER be reused.
    $incompleteCoverage = new RepresentationCoverage(
        CoverageUnit::Page,
        2,
        [new DocumentRange(0, 1)],
        [new DocumentRange(1, 2)],
        [new PreparePage(1, PageTextStatus::NativeText), new PreparePage(2, PageTextStatus::Failed)],
        'partial',
    );
    $repId = app(ProcessTransaction::class)->run(function () use ($domain, $rev1, $reprUpload, $policy, $incompleteCoverage, $effectiveRulesHash): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $rev1->head,
            $reprUpload,
            $policy->hash,
            RepresentationKind::Text,
            'complete',
            $policy->toolsVersion,
            'text/plain',
            $incompleteCoverage,
            ['rules_hash' => $effectiveRulesHash],
        );
    });

    $doc2 = DocumentStorageFixtures::document();
    $rev2 = DocumentStorageFixtures::observe(new DocumentHead($doc2->id, 1, null), DocumentStorageFixtures::upload($rawBytes, $domain));
    $source2 = new PrepareSource($rev2->head, $rev2->blob, 'application/pdf');

    $service = new PrepareReuseService;
    expect($service->findReusable($source2, $policy->hash))->toBeNull();

    // 2) complete=true + contiguous ranges WITHOUT page proof or WITH failed page proof MUST be rejected!
    $missingProofJson = json_encode([
        'unit' => 'page',
        'source_units' => 1,
        'covered' => [[0, 1]],
        'missing' => [],
        'complete' => true,
    ], JSON_THROW_ON_ERROR);
    DB::unprepared('ALTER TABLE prc_document_representations DISABLE TRIGGER prc_representations_immutable');
    DB::table('prc_document_representations')->where('id', $repId)->update(['coverage_manifest' => $missingProofJson]);
    DB::unprepared('ALTER TABLE prc_document_representations ENABLE TRIGGER prc_representations_immutable');
    expect($service->findReusable($source2, $policy->hash, $effectiveRulesHash, $policy))->toBeNull();

    $failedProofJson = json_encode([
        'unit' => 'page',
        'source_units' => 1,
        'covered' => [[0, 1]],
        'missing' => [],
        'complete' => true,
        'pages' => [['page' => 1, 'status' => 'failed', 'evidence' => 'ocr_timeout']],
    ], JSON_THROW_ON_ERROR);
    DB::unprepared('ALTER TABLE prc_document_representations DISABLE TRIGGER prc_representations_immutable');
    DB::table('prc_document_representations')->where('id', $repId)->update(['coverage_manifest' => $failedProofJson]);
    DB::unprepared('ALTER TABLE prc_document_representations ENABLE TRIGGER prc_representations_immutable');
    expect($service->findReusable($source2, $policy->hash, $effectiveRulesHash, $policy))->toBeNull();

    // 3) Valid complete coverage with page proof, then check rules_hash missing/mismatch, domain/disk mismatch, corrupt blob, deletion_marked_at, and disabled setting.
    $completeCoverage = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');
    DB::unprepared('ALTER TABLE prc_document_representations DISABLE TRIGGER prc_representations_immutable');
    DB::table('prc_document_representations')->where('id', $repId)->update(['coverage_manifest' => $completeCoverage->json()]);
    DB::unprepared('ALTER TABLE prc_document_representations ENABLE TRIGGER prc_representations_immutable');

    expect($service->findReusable($source2, $policy->hash, 'rules-v2', $policy))->toBeNull()
        ->and($service->findReusable($source2, $policy->hash, $effectiveRulesHash, $policy))->not->toBeNull()
        ->and($service->findReusable($source2, $policy->hash, null, $policy))->not->toBeNull();

    // Representation lacking rules_hash MUST be rejected even when findReusable is called without explicit hash.
    DB::unprepared('ALTER TABLE prc_document_representations DISABLE TRIGGER prc_representations_immutable');
    DB::table('prc_document_representations')->where('id', $repId)->update(['meta' => '{}']);
    DB::unprepared('ALTER TABLE prc_document_representations ENABLE TRIGGER prc_representations_immutable');
    expect($service->findReusable($source2, $policy->hash, null, $policy))->toBeNull();

    DB::unprepared('ALTER TABLE prc_document_representations DISABLE TRIGGER prc_representations_immutable');
    DB::table('prc_document_representations')->where('id', $repId)->update(['meta' => json_encode(['rules_hash' => $effectiveRulesHash], JSON_THROW_ON_ERROR)]);
    DB::unprepared('ALTER TABLE prc_document_representations ENABLE TRIGGER prc_representations_immutable');

    // Incompatible durable domain or disk MUST be rejected.
    config()->set('documents.prepare.disk', 's3');
    expect($service->findReusable($source2, $policy->hash, $effectiveRulesHash, app(PreparePolicy::class)))->toBeNull();
    config()->set('documents.prepare.disk', 'local');

    $otherDomain = DocumentStorageFixtures::domain(1073741824, 'other-durable');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $otherDomain->value)->value('domain_key'));
    expect($service->findReusable($source2, $policy->hash, $effectiveRulesHash, app(PreparePolicy::class)))->toBeNull();
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));

    // Disabled setting
    $disabledSettings = new EstimateParsingSettings;
    $disabledSettings->enable_content_hash_reuse = false;
    expect((new PrepareReuseService($disabledSettings))->findReusable($source2, $policy->hash, $effectiveRulesHash, $policy))->toBeNull();

    // Corrupt blob bytes -> sha256 mismatch
    Storage::disk($reprUpload->reservation->disk)->put($reprUpload->reservation->objectKey(), 'CORRUPTED BYTES');
    expect($service->findReusable($source2, $policy->hash, $effectiveRulesHash, $policy))->toBeNull();

    // Restore valid blob, mark deletion_marked_at -> blocked
    Storage::disk($reprUpload->reservation->disk)->put($reprUpload->reservation->objectKey(), "[page:1]\nok text\n");
    DB::table('prc_document_blobs')->where('id', $reprUpload->reservation->id->value)->update(['deletion_marked_at' => now()]);
    expect($service->findReusable($source2, $policy->hash, $effectiveRulesHash, $policy))->toBeNull();

    // 4) Blob lacking independent `[page:N]` anchors (`ok text\n`) MUST be rejected by AnalysisRepresentation::source() check!
    $unanchoredRaw = '%PDF-1.7 unanchored-guard';
    $docUnanchored = DocumentStorageFixtures::document();
    $revUnanchored = DocumentStorageFixtures::observe(new DocumentHead($docUnanchored->id, 1, null), DocumentStorageFixtures::upload($unanchoredRaw, $domain));
    $unanchoredUpload = DocumentStorageFixtures::upload("ok text\n", $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $revUnanchored, $unanchoredUpload, $policy, $completeCoverage, $effectiveRulesHash): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked(
            $revUnanchored->head,
            $unanchoredUpload,
            $policy->hash,
            RepresentationKind::Text,
            'complete',
            $policy->toolsVersion,
            'text/plain',
            $completeCoverage,
            ['rules_hash' => $effectiveRulesHash],
        );
    });
    $docUnanchoredTarget = DocumentStorageFixtures::document();
    $revUnanchoredTarget = DocumentStorageFixtures::observe(new DocumentHead($docUnanchoredTarget->id, 1, null), DocumentStorageFixtures::upload($unanchoredRaw, $domain));
    expect($service->findReusable(
        new PrepareSource($revUnanchoredTarget->head, $revUnanchoredTarget->blob, 'application/pdf'),
        $policy->hash,
        $effectiveRulesHash,
        $policy,
    ))->toBeNull();
});

test('PrepareHandler отклоняет reuse при несовпадении rules_hash и не теряет вложения при подготовке GSFX-контейнера', function (): void {
    app(ParsingDictionarySeeder::class)->run();
    app(ParsingDictionaryRepository::class)->invalidateAll();

    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.prepare.temporary_domain', DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'));
    config()->set('documents.prepare.disk', 'local');

    $policy = app(PreparePolicy::class);
    ExecutionFixtures::authority([StageCode::Prepare]);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));

    // Part A: rules_hash mismatch through PrepareHandler forces fresh preparation and persists new rules_hash.
    $rawPdf = '%PDF-1.7 rules-mismatch-handler';
    $doc1 = DocumentStorageFixtures::document();
    $rev1 = DocumentStorageFixtures::observe(
        new DocumentHead($doc1->id, 1, null),
        DocumentStorageFixtures::upload($rawPdf, $domain),
        new SourceDocumentMetadata('rules_a.pdf', 'application/pdf'),
    );
    $reprUpload = DocumentStorageFixtures::upload("[page:1]\nOld rules text\n", $domain);
    $completeCov = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');
    app(ProcessTransaction::class)->run(function () use ($domain, $rev1, $reprUpload, $policy, $completeCov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked(
            $rev1->head,
            $reprUpload,
            $policy->hash,
            RepresentationKind::Text,
            'complete',
            $policy->toolsVersion,
            'text/plain',
            $completeCov,
            ['rules_hash' => 'stale-old-rules-hash'],
        );
    });

    $doc2 = DocumentStorageFixtures::document();
    $rev2 = DocumentStorageFixtures::observe(
        new DocumentHead($doc2->id, 1, null),
        DocumentStorageFixtures::upload($rawPdf, $domain),
        new SourceDocumentMetadata('rules_b.pdf', 'application/pdf'),
    );
    $work2 = new WorkId(LedgerFixtures::uuid());
    $input2 = new PrepareInput($rev2->id, $policy->hash);
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $work2,
        input: $input2,
        inputRevision: $rev2->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    $freshReprBytes = "[page:1]\nFresh extracted text\n";
    $tools = Mockery::mock(PdfPreparationTools::class);
    $tools->shouldReceive('pageCount')->twice()->andReturn(1);
    $tools->shouldReceive('batch')->once()->andReturn(
        new PdfBatchText(
            anchoredText: $freshReprBytes,
            pages: [new PreparePage(1, PageTextStatus::NativeText)],
            seconds: 0.05,
        ),
    );

    $handler = app()->makeWith(PrepareHandler::class, ['tools' => $tools]);
    $lease2a = FinalizeFixtures::running($work2);
    $outcome2a = $handler->execute($input2, app(ExecutionContextFactory::class)->open($lease2a));
    expect($outcome2a)->toBeInstanceOf(StagePartial::class);
    app(WorkFinalizer::class)->finish($lease2a, $outcome2a);

    $lease2b = FinalizeFixtures::running($work2);
    $outcome2 = $handler->execute($input2, app(ExecutionContextFactory::class)->open($lease2b));
    expect($outcome2)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome2->result)->toBeInstanceOf(PreparedDocument::class);
    app(WorkFinalizer::class)->finish($lease2b, $outcome2);

    $storedRepr2 = DB::table('prc_document_representations')
        ->where('document_version_id', $rev2->id)
        ->where('range_key', 'complete')
        ->sole();
    $storedMeta2 = json_decode($storedRepr2->meta, true, flags: JSON_THROW_ON_ERROR);
    expect($storedMeta2['rules_hash'] ?? null)->toBe(PrepareReuseService::computeEffectiveRulesHash());

    // Changing excel_service_sheets dictionary changes effective rules_hash and causes miss on doc3!
    $dictId = DB::table('llm_parsing_dictionaries')->where('code', 'excel_service_sheets')->value('id');
    DB::table('llm_parsing_dictionary_entries')->insert([
        'dictionary_id' => $dictId,
        'canonical_key' => 'custom_skip_sheet',
        'aliases' => json_encode(['Служебный_Лист_P55'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'match_mode' => 'exact_ci',
        'sort_order' => 999,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $newRulesHash = PrepareReuseService::computeEffectiveRulesHash();
    expect($newRulesHash)->not->toBe($storedMeta2['rules_hash']);
    $oldGrid = PreparePolicy::representationRecipe($policy->hash, RepresentationKind::TextGrid, $storedMeta2);
    $newGrid = PreparePolicy::representationRecipe($policy->hash, RepresentationKind::TextGrid, ['rules_hash' => $newRulesHash]);
    expect($newGrid)->not->toEqual($oldGrid)
        ->and(PreparePolicy::representationRecipe($policy->hash, RepresentationKind::Text, ['rules_hash' => $newRulesHash, 'fallback_from' => 'xlsx']))->toEqual($newGrid)
        ->and(PreparePolicy::representationRecipe($policy->hash, RepresentationKind::StructuredXml, ['rules_hash' => $newRulesHash]))->toEqual($policy->hash);

    $doc3 = DocumentStorageFixtures::document();
    $rev3 = DocumentStorageFixtures::observe(
        new DocumentHead($doc3->id, 1, null),
        DocumentStorageFixtures::upload($rawPdf, $domain),
        new SourceDocumentMetadata('rules_c.pdf', 'application/pdf'),
    );
    expect((new PrepareReuseService)->findReusable(
        new PrepareSource($rev3->head, $rev3->blob, 'application/pdf'),
        $policy->hash,
        $newRulesHash,
        $policy,
    ))->toBeNull();

    // Part B: GSFX container with embedded attachments MUST NOT drop child documents on PrepareHandler reuse!
    $gsfxTmpPath = tempnam(sys_get_temp_dir(), 'gsfx_attach_');
    assert(is_string($gsfxTmpPath));
    $zip = new ZipArchive;
    $opened = $zip->open($gsfxTmpPath, ZipArchive::OVERWRITE | ZipArchive::CREATE);
    expect($opened)->toBeTrue();
    $gsfxXml = '<?xml version="1.0" encoding="utf-8"?><Document ProgramVersion="10.0"><Properties><ObjectName Value="Тестовая смета"/><LocNum Value="02-01-01"/></Properties><Chapters><Chapter Caption="Раздел 1"><Position SysID="1" Num="1" Code="ФЕР01" Name="Работа" Units="м3" Quantity="10"><PriceCurr Base="100"/></Position></Chapter></Chapters></Document>';
    $zip->addFromString('Data.xml', $gsfxXml);
    $zip->addFromString('Attachments/spec.txt', "Embedded attachment spec\n");
    $zip->close();
    $gsfxBytes = (string) file_get_contents($gsfxTmpPath);
    @unlink($gsfxTmpPath);

    $gsfxDoc1 = DocumentStorageFixtures::document();
    $gsfxRev1 = DocumentStorageFixtures::observe(
        new DocumentHead($gsfxDoc1->id, 1, null),
        DocumentStorageFixtures::upload($gsfxBytes, $domain),
        new SourceDocumentMetadata('container_1.gsfx', 'application/zip', detectedExtension: 'gsfx'),
    );
    $gsfxRepr1 = DocumentStorageFixtures::upload('{"passport":{"loc_num":"02-01-01"}}', $domain);
    $sectionCov = new RepresentationCoverage(CoverageUnit::Section, 1, [new DocumentRange(0, 1)], [], [], 'complete');
    app(ProcessTransaction::class)->run(function () use ($domain, $gsfxRev1, $gsfxRepr1, $policy, $sectionCov, $newRulesHash): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked(
            $gsfxRev1->head,
            $gsfxRepr1,
            $policy->hash,
            RepresentationKind::StructuredXml,
            'complete',
            'gsfx-reader',
            'application/json',
            $sectionCov,
            [
                'tool' => 'gsfx-reader',
                'container_format' => 'gsfx',
                'has_attachments' => true,
                'attachment_count' => 1,
                'rules_hash' => $newRulesHash,
            ],
        );
    });

    $gsfxDoc2 = DocumentStorageFixtures::document();
    $gsfxRev2 = DocumentStorageFixtures::observe(
        new DocumentHead($gsfxDoc2->id, 1, null),
        DocumentStorageFixtures::upload($gsfxBytes, $domain),
        new SourceDocumentMetadata('container_2.gsfx', 'application/zip', detectedExtension: 'gsfx'),
    );
    $gsfxSource2 = new PrepareSource($gsfxRev2->head, $gsfxRev2->blob, 'application/zip');
    expect((new PrepareReuseService)->findReusable($gsfxSource2, $policy->hash, $newRulesHash, $policy))->toBeNull();

    // And PrepareHandler executes NativeEstimatePrepareStrategy on container_2.gsfx, extracting child attachment!
    $workGsfx2 = new WorkId(LedgerFixtures::uuid());
    $inputGsfx2 = new PrepareInput($gsfxRev2->id, $policy->hash);
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $workGsfx2,
        input: $inputGsfx2,
        inputRevision: $gsfxRev2->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    $leaseGsfx2 = FinalizeFixtures::running($workGsfx2);
    $outcomeGsfx2 = app(PrepareHandler::class)->execute($inputGsfx2, app(ExecutionContextFactory::class)->open($leaseGsfx2));
    expect($outcomeGsfx2)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcomeGsfx2->result)->toBeInstanceOf(PreparedDocument::class)
        ->and($outcomeGsfx2->result->expandedChildDocumentIds)->toHaveCount(1);
    app(WorkFinalizer::class)->finish($leaseGsfx2, $outcomeGsfx2);

    $childDocs = DB::table('prc_documents')->where('parent_document_id', $gsfxDoc2->id)->get();
    expect($childDocs)->toHaveCount(1);
});

test('AnalysisReuseService переиспользует ignore/retain и опубликованный valid extract с reused_from_run_id и EstimateWriter за $0', function (): void {
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $base = AiFixtures::recipe();
    $recipe = (new AnalysisRecipeFactory)->make($base->preparationHash, $base->llm, new CoverageStrategy(8, 1));
    $connections = app(AnalysisProviderConnections::class);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connections->register(new AnalysisProviderConnection($recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);
    app()->bind(AnalysisTargetSelector::class, DefaultEnvTargetSelector::class);

    $domain = DocumentStorageFixtures::domain();

    // --- Case 1: ignore disposition reuse ---
    $rawDocA = 'identical contract draft bytes';
    $docA1 = DocumentStorageFixtures::document();
    $revA1 = DocumentStorageFixtures::observe(new DocumentHead($docA1->id, 1, null), DocumentStorageFixtures::upload($rawDocA, $domain));
    $reprTextA = "[page:1]\nПроект контракта №123\n";
    $uploadA = DocumentStorageFixtures::upload($reprTextA, $domain);
    $covA = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');
    $repA1Id = app(ProcessTransaction::class)->run(function () use ($domain, $revA1, $uploadA, $recipe, $covA): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked($revA1->head, $uploadA, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $covA);
    });

    $runA1Id = LedgerFixtures::uuid();
    $screeningJson = CanonicalJson::encode([
        'document_type' => 'contract_draft',
        'confidence' => 0.98,
        'summary' => 'Проект муниципального контракта',
        'estimate_cardinality' => 'none',
        'tags' => ['контракт'],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'lt_50',
        ],
        'estimate_subtype' => null,
        'classification_note' => null,
    ]);
    DB::insert(
        "INSERT INTO prc_analysis_runs(id, document_version_id, representation_id, representation_hash, recipe_json, recipe_schema_version, recipe_hash,
            generation, expected_document_head_generation, expected_analysis_generation, requested_reason, publication_status,
            run_role, input_mode, screening_result, screening_result_schema_version, screening_disposition)
         VALUES (?, ?, ?, decode(?, 'hex'), ?::jsonb, 2, decode(?, 'hex'), 1, ?, 2, 'seed', 'unpublished', 'default', 'windowed_structured', ?::jsonb, 1, 'ignore')",
        [$runA1Id->value, $revA1->id, $repA1Id, $uploadA->hash->hex, $recipe->json, $recipe->hash->hex, $revA1->head->generation, $screeningJson],
    );
    DB::update('UPDATE prc_document_versions SET analysis_generation = 2, current_analysis_run_id = ? WHERE id = ?', [$runA1Id->value, $revA1->id]);

    // Second identical contract in another procurement
    $procB = Procurement::factory()->create();
    $docA2 = Document::factory()->create(['procurement_id' => $procB->id, 'platform_id' => $procB->platform_id]);
    $revA2 = DocumentStorageFixtures::observe(new DocumentHead($docA2->id, 1, null), DocumentStorageFixtures::upload($rawDocA, $domain));
    $repA2Id = app(ProcessTransaction::class)->run(function () use ($domain, $revA2, $uploadA, $recipe, $covA): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked($revA2->head, $uploadA, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $covA);
    });

    DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
    $retention = new class
    {
        public array $attempts = [];

        public function afterScreening(int $versionId): void
        {
            $this->attempts[] = [$versionId, DB::transactionLevel()];
        }
    };
    app()->instance(DocumentBlobEviction::class, $retention);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and($retention->attempts)->toBe([[$revA2->id, 0]])
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->count())->toBe(0)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);

    $reusedRunA2 = DB::table('prc_analysis_runs')->where('document_version_id', $revA2->id)->sole();
    expect($reusedRunA2->reused_from_run_id)->toBe($runA1Id->value)
        ->and($reusedRunA2->screening_disposition)->toBe('ignore')
        ->and(DB::table('prc_ai_analyses')->where('analysis_run_id', $reusedRunA2->id)->where('step', 'screening')->count())->toBe(1);

    // --- Case 2: extract + published valid estimate reuse across procurements ---
    $procC = Procurement::factory()->create();
    $procD = Procurement::factory()->create();
    $docE1 = Document::factory()->create(['procurement_id' => $procC->id, 'platform_id' => $procC->platform_id, 'title' => 'ЛСР_1.pdf', 'extension' => 'pdf']);
    $revE1 = DocumentStorageFixtures::observe(new DocumentHead($docE1->id, 1, null), DocumentStorageFixtures::upload('identical estimate pdf', $domain));
    $reprE = "[page:1]\nЛСР 02-01-01\n";
    $uploadE = DocumentStorageFixtures::upload($reprE, $domain);
    $repE1Id = app(ProcessTransaction::class)->run(function () use ($domain, $revE1, $uploadE, $recipe, $covA): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked($revE1->head, $uploadE, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $covA);
    });

    $runE1Id = LedgerFixtures::uuid();
    $pubDigest = ContentHash::of('estimate-digest-1');
    $estScreeningJson = CanonicalJson::encode([
        'document_type' => 'estimate',
        'confidence' => 0.99,
        'summary' => 'Локальный сметный расчёт № 02-01-01',
        'estimate_cardinality' => 'single',
        'tags' => ['лср'],
        'complexity_tier' => 'medium',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'lt_50',
        ],
        'estimate_subtype' => 'lsr_rim',
        'classification_note' => null,
    ]);
    DB::insert(
        "INSERT INTO prc_analysis_runs(id, document_version_id, representation_id, representation_hash, recipe_json, recipe_schema_version, recipe_hash,
            generation, expected_document_head_generation, expected_analysis_generation, requested_reason, publication_status, publication_digest,
            run_role, input_mode, complexity_tier, analysis_track, screening_result, screening_result_schema_version, screening_disposition)
         VALUES (?, ?, ?, decode(?, 'hex'), ?::jsonb, 2, decode(?, 'hex'), 1, ?, 2, 'seed', 'published', decode(?, 'hex'), 'default', 'windowed_structured', 'medium', 'track_3_api', ?::jsonb, 1, 'extract')",
        [$runE1Id->value, $revE1->id, $repE1Id, $uploadE->hash->hex, $recipe->json, $recipe->hash->hex, $revE1->head->generation, $pubDigest->hex, $estScreeningJson],
    );
    DB::update('UPDATE prc_document_versions SET analysis_generation = 2, current_analysis_run_id = ?, published_analysis_run_id = ? WHERE id = ?', [$runE1Id->value, $runE1Id->value, $revE1->id]);

    $raw = '{"source":"synthetic"}';
    $rawDisk = Storage::fake('estimate-history');
    $rawDisk->put('estimates/original.json', $raw);
    $estId = DB::table('prc_estimates')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'raw_result_disk' => 'estimate-history',
        'raw_result_ref' => 'estimates/original.json',
        'analysis_run_id' => $runE1Id->value,
        'document_version_id' => $revE1->id,
        'procurement_id' => $procC->id,
        'platform_id' => $procC->platform_id,
        'ordinal' => 1,
        'estimate_number' => '02-01-01',
        'currency' => 'RUB',
        'total_amount' => '125000.50',
        'rows_extracted' => 1,
        'validation_status' => 'valid',
        'analysis_provenance' => CanonicalJson::encode(['track' => 'track_3_api']),
        'analysis_provenance_schema_version' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $secId = DB::table('prc_estimate_sections')->insertGetId([
        'estimate_id' => $estId,
        'parent_id' => null,
        'position' => 1,
        'title' => 'Раздел 1. Земляные работы',
        'analysis_provenance' => '{}',
        'analysis_provenance_schema_version' => 1,
    ]);
    $itemId = DB::table('prc_estimate_items')->insertGetId([
        'estimate_id' => $estId,
        'section_id' => $secId,
        'row_index' => 1,
        'code' => 'ФЕР01-01-001-01',
        'name' => 'Разработка грунта',
        'unit' => 'м3',
        'quantity' => '100',
        'unit_price_curr' => '1250.005',
        'total_price_curr' => '125000.50',
        'analysis_provenance' => '{}',
        'analysis_provenance_schema_version' => 1,
    ]);
    DB::table('prc_estimate_resources')->insert([
        'item_id' => $itemId,
        'resource_type' => 'labor',
        'code' => '1-100-1',
        'name' => 'Затраты труда рабочих',
        'unit' => 'чел.-ч',
        'quantity' => '50',
        'price_curr' => '450.00',
        'is_deductible' => false,
        'analysis_provenance' => '{}',
        'analysis_provenance_schema_version' => 1,
    ]);
    DB::table('prc_estimate_totals')->insert([
        'estimate_id' => $estId,
        'position' => 1,
        'label' => 'Всего по смете',
        'kind' => 'grand_total',
        'amount' => '125000.50',
        'source_node_id' => 'total_1',
        'source_parent_node_id' => null,
        'analysis_provenance' => '{}',
        'analysis_provenance_schema_version' => 1,
    ]);

    // Document E2 in Procurement D with the exact same representation hash
    $docE2 = Document::factory()->create(['procurement_id' => $procD->id, 'platform_id' => $procD->platform_id, 'title' => 'ЛСР_копия.pdf', 'extension' => 'pdf']);
    $revE2 = DocumentStorageFixtures::observe(new DocumentHead($docE2->id, 1, null), DocumentStorageFixtures::upload('identical estimate pdf', $domain));
    app(ProcessTransaction::class)->run(function () use ($domain, $revE2, $uploadE, $recipe, $covA): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked($revE2->head, $uploadE, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $covA);
    });

    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and($retention->attempts)->toBe([[$revA2->id, 0]])
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->count())->toBe(0)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);

    $reusedRunE2 = DB::table('prc_analysis_runs')->where('document_version_id', $revE2->id)->sole();
    expect($reusedRunE2->reused_from_run_id)->toBe($runE1Id->value)
        ->and($reusedRunE2->publication_status)->toBe('published')
        ->and(DB::table('prc_document_versions')->where('id', $revE2->id)->value('published_analysis_run_id'))->toBe($reusedRunE2->id);

    $clonedEstimate = DB::table('prc_estimates')->where('analysis_run_id', $reusedRunE2->id)->sole();
    $clonedProvenance = json_decode($clonedEstimate->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
    expect($clonedEstimate->raw_result_disk)->toBe('estimate-history')
        ->and($clonedEstimate->raw_result_ref)->toBe('estimates/original.json')
        ->and(hash('sha256', $rawDisk->get($clonedEstimate->raw_result_ref)))->toBe(hash('sha256', $raw))
        ->and(DB::table('prc_estimates')->where('id', $estId)->value('raw_result_disk'))->toBe('estimate-history')
        ->and($clonedEstimate->procurement_id)->toBe($procD->id)
        ->and($clonedEstimate->document_version_id)->toBe($revE2->id)
        ->and($clonedEstimate->estimate_number)->toBe('02-01-01')
        ->and($clonedEstimate->total_amount)->toBe('125000.50')
        ->and($clonedProvenance['provenance_kind'])->toBe(AnalysisReuseService::PROVENANCE_KIND)
        ->and($clonedProvenance['reused_from_run_id'])->toBe($runE1Id->value)
        ->and(DB::table('prc_estimate_sections')->where('estimate_id', $clonedEstimate->id)->count())->toBe(1)
        ->and(DB::table('prc_estimate_items')->where('estimate_id', $clonedEstimate->id)->count())->toBe(1)
        ->and(DB::table('prc_estimate_resources')->join('prc_estimate_items', 'prc_estimate_items.id', '=', 'prc_estimate_resources.item_id')->where('prc_estimate_items.estimate_id', $clonedEstimate->id)->count())->toBe(1)
        ->and(DB::table('prc_estimate_totals')->where('estimate_id', $clonedEstimate->id)->count())->toBe(1);

    // --- Case 3: forceFresh = true bypasses AnalysisReuseService and plans fresh Screening ---
    $docE3 = Document::factory()->create(['procurement_id' => $procD->id, 'platform_id' => $procD->platform_id, 'title' => 'ЛСР_свежий.pdf', 'extension' => 'pdf']);
    $revE3 = DocumentStorageFixtures::observe(new DocumentHead($docE3->id, 1, null), DocumentStorageFixtures::upload('identical estimate pdf', $domain));
    app(ProcessTransaction::class)->run(function () use ($domain, $revE3, $uploadE, $recipe, $covA): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked($revE3->head, $uploadE, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $covA);
    });

    $manualRunId = ProcessUuid::random();
    $actor = User::factory()->create();
    app(ProcessTransaction::class)->run(function () use ($manualRunId, $actor): void {
        app(RunStoreRepository::class)->storeRun(
            id: $manualRunId,
            kind: RunKind::Manual,
            triggerKey: 'manual:'.$manualRunId->value,
            profileId: null,
            configuration: new VersionedPayload('{}', 1),
            requestedBy: $actor->id,
            eventId: ProcessUuid::random(),
            projectionMessageId: ProcessUuid::random(),
        );
    });

    app(AnalysisFeeder::class)->launchPrepared($revE3->id, $recipe->llm, $actor->id, $manualRunId, forceFresh: true);
    $freshRun = DB::table('prc_analysis_runs')->where('document_version_id', $revE3->id)->sole();
    expect($freshRun->reused_from_run_id)->toBeNull()
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->where('document_version_id', $revE3->id)->count())->toBe(1);

    Http::assertNothingSent();
});

/** @return array{AnalysisRunSnapshot, AnalysisRunSnapshot} */
function publishedAnalysisReusePair(
    string $targetBytes = 'scan-1000',
    AnalysisInputMode $mode = AnalysisInputMode::WindowedStructured,
    bool $legacyCopy = false,
): array {
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    $base = AiFixtures::recipe();
    $recipe = (new AnalysisRecipeFactory)->make($base->preparationHash, $base->llm, new CoverageStrategy(8, 1));
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(new AnalysisProviderConnection($recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);
    app()->bind(AnalysisTargetSelector::class, DefaultEnvTargetSelector::class);

    $domain = DocumentStorageFixtures::domain();
    $text = DocumentStorageFixtures::upload("[page:1]\nЛСР 02-01-01\n", $domain);
    $prepare = function (string $bytes) use ($domain, $text, $recipe, $mode): AnalysisRunSnapshot {
        $procurement = Procurement::factory()->create();
        $doc = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'title' => 'ЛСР.pdf', 'extension' => 'pdf']);
        $rev = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload($bytes, $domain));
        $repId = app(ProcessTransaction::class)->run(function () use ($domain, $rev, $text, $recipe): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            $coverage = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');

            return app(DocumentRepresentationRepository::class)->storeLocked($rev->head, $text, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $coverage);
        });

        return new AnalysisRunSnapshot(ProcessUuid::random(), $rev->id, $repId, $text->hash, $recipe, 1, $rev->head->generation, 2, 'seed', inputMode: $mode);
    };
    $publish = function (AnalysisRunSnapshot $run, ?ProcessUuid $copiedFrom = null): void {
        app(ProcessTransaction::class)->run(function () use ($run, $copiedFrom): void {
            $document = DB::table('prc_documents')->where('current_version_id', $run->documentVersionId)->lockForUpdate()->sole();
            DB::table('prc_document_versions')->where('id', $run->documentVersionId)->lockForUpdate()->sole();
            $screening = CanonicalJson::encode(['document_type' => 'estimate', 'confidence' => 0.99, 'summary' => 'ЛСР', 'estimate_cardinality' => 'single', 'tags' => []]);
            $analyses = app(AnalysisRepository::class);
            if ($copiedFrom === null) {
                $analyses->storeRunLocked($run);
                DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
                    'screening_result' => $screening, 'screening_result_schema_version' => 1, 'screening_disposition' => 'extract',
                ]);
            } else {
                expect($analyses->startReusedRunLocked($document->id, $run, $copiedFrom, null, null, $screening, 1, 'extract'))->toBeTrue();
            }
            DB::update("UPDATE prc_analysis_runs SET publication_status='published', publication_digest=decode(?, 'hex') WHERE id=?",
                [ContentHash::of('published-estimate')->hex, $run->id->value]);
            DB::table('prc_document_versions')->where('id', $run->documentVersionId)->update(['published_analysis_run_id' => $run->id->value]);
            DB::table('prc_estimates')->insert([
                'uuid' => (string) Str::uuid(), 'analysis_run_id' => $run->id->value, 'document_version_id' => $run->documentVersionId,
                'ordinal' => 1, 'estimate_number' => '02-01-01', 'currency' => 'RUB', 'total_amount' => '1000.00', 'rows_extracted' => 1,
                'validation_status' => 'valid', 'analysis_provenance' => '{}', 'analysis_provenance_schema_version' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    };

    $donor = $prepare('scan-1000');
    $publish($donor);
    if ($legacyCopy) {
        // Ранее ошибочно скопированная сумма не должна стать источником для новых версий.
        $publish($prepare('scan-2000'), $donor->id);
    }

    return [$donor, $prepare($targetBytes)];
}

test('отклонённый оператором анализ не становится источником даже при valid у всех смет', function (): void {
    [$donor, $target] = publishedAnalysisReusePair();
    $analysis = app(ProcessTransaction::class)->run(fn () => app(AnalysisResultProjectionRepository::class)
        ->extraction($donor, ContentHash::of('published-estimate')));
    $rejected = app(ReviewAnalysisAction::class)->rejectWithCorrection($analysis, User::factory()->create()->id, [
        'reason' => CorrectionReason::WrongValue->value, 'content' => 'Проверить сумму',
    ]);

    expect($rejected)->toBeTrue()
        ->and(DB::table('prc_estimates')->where('analysis_run_id', $donor->id->value)->soleValue('validation_status'))->toBe('valid')
        ->and(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('document_version_id', $target->documentVersionId)->count())->toBe(0);
    Http::assertNothingSent();
});

test('изменение или блокировка источника при публикации откатывает только копию и оставляет заявку для следующего прохода', function (string $conflict, bool $manual): void {
    [$donor, $target] = publishedAnalysisReusePair();
    if ($conflict === 'rejected') {
        app(ProcessTransaction::class)->run(fn () => app(AnalysisResultProjectionRepository::class)
            ->extraction($donor, ContentHash::of('published-estimate')));
    }
    $document = DB::table('prc_document_versions')->where('id', $target->documentVersionId)->soleValue('document_id');
    $planner = $manual ? app(ManualDocumentAnalysis::class) : app(AnalysisFeeder::class);
    if ($manual) {
        $planner->request($document, ProcessUuid::random(), $target->recipe->llm, User::factory()->create()->id);
    }

    $other = 'reuse_fixture_'.bin2hex(random_bytes(5));
    config(["database.connections.{$other}" => config('database.connections.pgsql')]);
    $review = DB::connection($other);
    $changed = false;
    try {
        expect($review->getDatabaseName())->toBe(DB::connection()->getDatabaseName())
            ->and($review->selectOne('SELECT pg_backend_pid() AS pid')->pid)->not->toBe(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
        $review->statement("SET lock_timeout = '500ms'");
        DB::listen(static function (QueryExecuted $event) use (&$changed, $review, $donor, $conflict): void {
            if ($changed || ! str_contains($event->sql, 'INSERT INTO prc_analysis_promotions')) {
                return;
            }
            $changed = true;
            if ($conflict === 'busy') {
                $review->beginTransaction();
                $review->table('prc_document_versions')->where('id', $donor->documentVersionId)->lockForUpdate()->sole();
            } elseif ($conflict === 'busy-estimate') {
                $review->beginTransaction();
                $review->table('prc_estimates')->where('analysis_run_id', $donor->id->value)->lockForUpdate()->sole();
            } elseif ($conflict === 'rejected') {
                $review->table('prc_ai_analyses')->where('analysis_run_id', $donor->id->value)->update(['review_status' => 'rejected']);
            } else {
                $review->table('prc_estimates')->where('analysis_run_id', $donor->id->value)->update(['validation_status' => 'suspicious']);
            }
        });
        $created = $planner->reconcile();
        expect($changed)->toBeTrue()
            ->and($created)->toBe(0)
            ->and(DB::transactionLevel())->toBe(0)
            ->and(DB::table('prc_document_versions')->where('id', $target->documentVersionId)->soleValue('current_analysis_run_id'))->toBeNull();
        foreach (['prc_analysis_runs', 'prc_ai_analyses', 'prc_estimates', 'prc_analysis_promotions', 'prc_process_work'] as $table) {
            expect(DB::table($table)->where('document_version_id', $target->documentVersionId)->count())->toBe(0);
        }
        if ($manual) {
            expect(DB::table('prc_process_runs')->where('kind', 'manual')->soleValue('discovery_outcome'))->toBe('collecting');
        }
    } finally {
        if ($review->transactionLevel() > 0) {
            $review->rollBack();
        }
        DB::purge($other);
    }

    expect($planner->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))
        ->toBe(str_starts_with($conflict, 'busy') ? $donor->id->value : null)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
})->with([['busy', false], ['busy', true], ['busy-estimate', false], ['invalid', false], ['invalid', true], ['rejected', true]]);

test('Одинаковый текст разных оригиналов не переносит опубликованную смету в другую закупку', function (AnalysisInputMode $mode, bool $legacyCopy): void {
    // У двух сканов одинаковая длина и текстовая шапка. Суммы отличаются только в изображении.
    [, $target] = publishedAnalysisReusePair('scan-2000', $mode, $legacyCopy);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    $fresh = DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->sole();
    expect($fresh->reused_from_run_id)->toBeNull()
        ->and($fresh->publication_status)->toBe('unpublished')
        ->and(DB::table('prc_estimates')->where('document_version_id', $target->documentVersionId)->exists())->toBeFalse()
        ->and(DB::table('prc_process_work')->where('document_version_id', $target->documentVersionId)->where('stage', 'screening')->count())->toBe(1)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'вложенный оригинал' => [AnalysisInputMode::AttachedDocumentDialogue, false],
    'маршрут выбирается после скрининга' => [AnalysisInputMode::WindowedStructured, false],
    'есть старая копия с неверным источником' => [AnalysisInputMode::AttachedDocumentDialogue, true],
]);

test('перенос читает дочерние таблицы пакетами и разделяет локальные ключи смет', function (int $count, int $reads, ?int $secondRows): void {
    [$donor, $target] = publishedAnalysisReusePair();
    $first = DB::table('prc_estimates')->where('analysis_run_id', $donor->id->value)->soleValue('id');
    // ID и ordinal идут в разном порядке, все локальные ключи совпадают.
    foreach (range($count, 1) as $ordinal) {
        $id = $ordinal === 1 ? $first : DB::table('prc_estimates')->insertGetId([
            'uuid' => (string) Str::uuid(), 'analysis_run_id' => $donor->id->value,
            'document_version_id' => $donor->documentVersionId, 'ordinal' => $ordinal,
            'rows_extracted' => $ordinal === 2 ? $secondRows : 1, 'validation_status' => 'valid',
        ]);
        $section = DB::table('prc_estimate_sections')->insertGetId(['estimate_id' => $id, 'position' => 1, 'title' => 'Р-'.$ordinal]);
        $workType = DB::table('prc_estimate_work_types')->insertGetId(['estimate_id' => $id, 'position' => 1, 'title' => 'В-'.$ordinal]);
        $item = DB::table('prc_estimate_items')->insertGetId([
            'estimate_id' => $id, 'row_index' => 1, 'section_id' => $section, 'work_type_id' => $workType, 'name' => 'П-'.$ordinal,
        ]);
        DB::table('prc_estimate_resources')->insert(['item_id' => $item, 'resource_type' => 'material', 'name' => 'М-'.$ordinal]);
        DB::table('prc_estimate_totals')->insert(['estimate_id' => $id, 'position' => 1, 'label' => 'И-'.$ordinal, 'source_node_id' => 'sum']);
    }

    $queries = 0;
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        if (preg_match('/^\s*SELECT\b.*?\bFROM prc_estimate_(sections|items|work_types|resources|totals)\b/is', $query->sql)
            && ! str_contains($query->sql, 'FOR UPDATE')) {
            $queries++;
        }
    });
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and($queries)->toBe($reads);
    $rows = DB::select('SELECT e.ordinal, s.title AS section, w.title AS work_type, i.name, r.name AS material, t.label
        FROM prc_estimates e JOIN prc_estimate_items i ON i.estimate_id=e.id
        JOIN prc_estimate_sections s ON i.section_id=s.id AND s.estimate_id=e.id
        JOIN prc_estimate_work_types w ON w.id=i.work_type_id AND w.estimate_id=e.id
        JOIN prc_estimate_resources r ON r.item_id=i.id JOIN prc_estimate_totals t ON t.estimate_id=e.id
        WHERE e.document_version_id=? ORDER BY e.ordinal', [$target->documentVersionId]);
    expect($rows)->toHaveCount($count);
    foreach ($rows as $offset => $row) {
        $n = $offset + 1;
        expect(array_values((array) $row))->toBe([$n, 'Р-'.$n, 'В-'.$n, 'П-'.$n, 'М-'.$n, 'И-'.$n]);
    }
    Http::assertNothingSent();
})->with([
    'один пакет' => [6, 5, 1],
    'превышено число смет' => [17, 10, 1],
    'неизвестный объём' => [3, 15, null],
    'крупная смета' => [3, 15, 1000],
    'ровно тысяча позиций' => [3, 5, 998],
]);

test('Переиспользование связывает ранний подраздел и старые итоги с родителями новой сметы', function (): void {
    [$donor, $target] = publishedAnalysisReusePair();
    $estimateId = DB::table('prc_estimates')->where('analysis_run_id', $donor->id->value)->soleValue('id');
    $section = DB::table('prc_estimate_sections')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 20, 'title' => 'Земляные работы',
    ]);
    $subsection = DB::table('prc_estimate_sections')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 1, 'title' => 'Выемка', 'parent_id' => $section,
    ]);
    $rates = [
        'overhead_code' => 'НР-01', 'overhead_rate' => '102.123456', 'overhead_rate_curr' => '108.654321',
        'profit_code' => 'СП-02', 'profit_rate' => '55.010010', 'profit_rate_curr' => '0.000000',
    ];
    $workType = DB::table('prc_estimate_work_types')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 1, 'title' => 'Разработка', ...$rates,
    ]);
    DB::table('prc_estimate_work_types')->insert([
        'estimate_id' => $estimateId, 'position' => 2, 'title' => 'Погрузка',
    ]);
    DB::table('prc_estimate_items')->insert([
        'estimate_id' => $estimateId, 'row_index' => 2, 'section_id' => $subsection, 'work_type_id' => $workType, 'name' => 'Разработка грунта',
    ]);

    $root = DB::table('prc_estimate_totals')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 4, 'label' => 'Всего', 'amount' => '1000.00',
    ]);
    // Существующий ключ совпадает с тем, который обычно генерируется для корня.
    $childKey = 'node_'.$root;
    $child = DB::table('prc_estimate_totals')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 2, 'label' => 'Материалы', 'parent_id' => $root,
        'source_node_id' => $childKey, 'analysis_provenance' => '{"page":7}', 'analysis_provenance_schema_version' => 1,
    ]);
    DB::table('prc_estimate_totals')->insert([
        'estimate_id' => $estimateId, 'position' => 1, 'label' => 'Песок', 'parent_id' => $child,
        'source_node_id' => null, 'source_parent_node_id' => null,
    ]);
    DB::table('prc_estimate_totals')->insert([
        'estimate_id' => $estimateId, 'position' => 3, 'label' => 'Гравий', 'source_node_id' => '0',
        'source_parent_node_id' => $childKey,
    ]);

    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    $run = DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->sole();
    expect($run->reused_from_run_id)->toBe($donor->id->value)
        ->and($run->publication_status)->toBe('published');
    $clone = DB::table('prc_estimates')->where('analysis_run_id', $run->id)->sole();
    $sections = DB::table('prc_estimate_sections')->where('estimate_id', $clone->id)->get()->keyBy('position');
    $item = DB::table('prc_estimate_items')->where('estimate_id', $clone->id)->sole();
    $workTypes = DB::table('prc_estimate_work_types')->where('estimate_id', $clone->id)->get()->keyBy('position');
    foreach ($rates as $column => $value) {
        expect($workTypes[1]->{$column})->toBe($value)->and($workTypes[2]->{$column})->toBeNull();
    }
    $totals = DB::table('prc_estimate_totals')->where('estimate_id', $clone->id)->get()->keyBy('position');
    $provenance = json_decode($totals[2]->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
    expect($sections[1]->parent_id)->toBe($sections[20]->id)->not->toBe($section)
        ->and($item->section_id)->toBe($sections[1]->id)
        ->and($item->work_type_id)->toBe($workTypes[1]->id)
        ->and($item->analysis_provenance_schema_version)->toBe(1)
        ->and($totals)->toHaveCount(4)
        ->and($totals[4]->source_node_id)->not->toBeNull()->not->toBe($childKey)
        ->and($totals[2]->source_node_id)->toBe($childKey)
        ->and($totals[2]->parent_id)->toBe($totals[4]->id)
        ->and($totals[2]->source_parent_node_id)->toBe($totals[4]->source_node_id)
        ->and($totals[1]->source_parent_node_id)->toBe($childKey)
        ->and($totals[1]->parent_id)->toBe($totals[2]->id)
        ->and($totals[3]->source_node_id)->toBe('0')
        ->and($totals[3]->parent_id)->toBe($totals[2]->id)
        ->and($provenance['page'])->toBe(7)
        ->and($provenance['reused_from_run_id'])->toBe($donor->id->value)
        ->and(DB::table('prc_estimate_totals')->where('id', $root)->soleValue('source_node_id'))->toBeNull()
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->count())->toBe(0);
    Http::assertNothingSent();
});

test('Копия вложенной сметы сохраняет версию происхождения и координаты на каждом уровне', function (): void {
    [$donor, $target] = publishedAnalysisReusePair(mode: AnalysisInputMode::AttachedDocumentDialogue);
    $estimateId = DB::table('prc_estimates')->where('analysis_run_id', $donor->id->value)->soleValue('id');
    $evidence = static fn (string $location): array => [
        'analysis_provenance_schema_version' => 2,
        'analysis_provenance' => CanonicalJson::encode([
            'analysis_run_id' => $donor->id->value, 'document_version_id' => $donor->documentVersionId,
            'recipe_hash' => $donor->recipe->hash->hex, 'source_location' => $location, 'slice_index' => 2,
        ]),
    ];
    DB::table('prc_estimates')->where('id', $estimateId)->update($evidence('p2:r1'));
    $section = DB::table('prc_estimate_sections')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 1, 'title' => 'Раздел', ...$evidence('p2:r2'),
    ]);
    $item = DB::table('prc_estimate_items')->insertGetId([
        'estimate_id' => $estimateId, 'section_id' => $section, 'row_index' => 2, 'name' => 'Работы', ...$evidence('p2:r3'),
    ]);
    DB::table('prc_estimate_resources')->insert([
        'item_id' => $item, 'resource_type' => 'material', 'name' => 'Песок', ...$evidence('p2:r4'),
    ]);
    DB::table('prc_estimate_totals')->insert([
        'estimate_id' => $estimateId, 'position' => 1, 'label' => 'Всего', 'amount' => '1000.00', ...$evidence('p2:r5'),
    ]);

    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    $run = DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->sole();
    expect($run->reused_from_run_id)->toBe($donor->id->value)
        ->and($run->input_mode)->toBe(AnalysisInputMode::AttachedDocumentDialogue->value);
    $copy = DB::table('prc_estimates')->where('analysis_run_id', $run->id)->sole();
    $itemCopy = DB::table('prc_estimate_items')->where('estimate_id', $copy->id)->sole();
    foreach ([
        'p2:r1' => $copy,
        'p2:r2' => DB::table('prc_estimate_sections')->where('estimate_id', $copy->id)->sole(),
        'p2:r3' => $itemCopy,
        'p2:r4' => DB::table('prc_estimate_resources')->where('item_id', $itemCopy->id)->sole(),
        'p2:r5' => DB::table('prc_estimate_totals')->where('estimate_id', $copy->id)->sole(),
    ] as $location => $row) {
        $source = CanonicalJson::decodeAssocObject($row->analysis_provenance);
        expect($row->analysis_provenance_schema_version)->toBe(2)
            ->and($source['source_location'])->toBe($location)
            ->and($source['slice_index'])->toBe(2)
            ->and($source['reused_from_run_id'])->toBe($donor->id->value)
            ->and($source['source_document_version_id'])->toBe($donor->documentVersionId);
    }
    Http::assertNothingSent();
});

test('Фидер отказывается от всего переноса при нарушении целостности второй сметы', function (string $fault): void {
    [$donor, $target] = publishedAnalysisReusePair();
    $first = DB::table('prc_estimates')->where('analysis_run_id', $donor->id->value)->soleValue('id');
    $second = DB::table('prc_estimates')->insertGetId([
        'uuid' => (string) Str::uuid(), 'analysis_run_id' => $donor->id->value, 'document_version_id' => $donor->documentVersionId,
        'ordinal' => 2, 'validation_status' => 'valid',
    ]);
    $section = DB::table('prc_estimate_sections')->insertGetId([
        'estimate_id' => $first, 'position' => 1, 'title' => 'Чужой раздел',
    ]);
    $foreignTotal = DB::table('prc_estimate_totals')->insertGetId([
        'estimate_id' => $first, 'position' => 1, 'label' => 'Итого по первой смете',
    ]);
    $root = DB::table('prc_estimate_totals')->insertGetId([
        'estimate_id' => $second, 'position' => 1, 'label' => 'Всего', 'source_node_id' => 'total',
    ]);
    $child = DB::table('prc_estimate_totals')->insertGetId([
        'estimate_id' => $second, 'position' => 2, 'label' => 'Материалы', 'source_node_id' => 'materials', 'parent_id' => $root,
    ]);
    $changedAfterSelection = false;
    match ($fault) {
        'version' => DB::table('prc_estimates')->where('id', $second)->update(['document_version_id' => $target->documentVersionId]),
        'provenance' => DB::table('prc_estimate_totals')->where('id', $child)->update([
            'analysis_provenance_schema_version' => 2, 'analysis_provenance' => '"invalid"',
        ]),
        'validation', 'late-validation' => DB::listen(static function (QueryExecuted $query) use ($second, $fault, &$changedAfterSelection): void {
            // Статус может измениться как до чтения заголовков, так и при сборке позиций.
            $marker = $fault === 'validation' ? 'AS pub_digest_hex' : 'FROM prc_estimate_items WHERE estimate_id';
            if (! $changedAfterSelection && str_contains($query->sql, $marker)) {
                $changedAfterSelection = true;
                DB::table('prc_estimates')->where('id', $second)->update(['validation_status' => 'suspicious']);
            }
        }),
        'section' => DB::table('prc_estimate_sections')->insert([
            'estimate_id' => $second, 'position' => 2, 'title' => 'Подраздел', 'parent_id' => $section,
        ]),
        'item' => DB::table('prc_estimate_items')->insert([
            'estimate_id' => $second, 'row_index' => 1, 'name' => 'Разработка грунта', 'section_id' => $section,
        ]),
        'positions' => DB::table('prc_estimate_sections')->insert([
            ['estimate_id' => $second, 'position' => 1, 'title' => 'Раздел А'],
            ['estimate_id' => $second, 'position' => 1, 'title' => 'Раздел Б'],
        ]),
        'work-types' => DB::table('prc_estimate_work_types')->insert([
            ['estimate_id' => $second, 'position' => 1, 'title' => 'Выемка'],
            ['estimate_id' => $second, 'position' => 2, 'title' => 'Выемка'],
        ]),
        'hierarchy' => DB::table('prc_estimate_work_types')->insert([
            'estimate_id' => $second, 'position' => 2, 'title' => 'Выемка',
            'parent_id' => DB::table('prc_estimate_work_types')->insertGetId([
                'estimate_id' => $second, 'position' => 1, 'title' => 'Земляные работы',
            ]),
        ]),
        'rate' => DB::table('prc_estimate_work_types')->insert([
            'estimate_id' => $second, 'position' => 1, 'title' => 'Выемка', 'overhead_rate' => 'NaN',
        ]),
        'total' => DB::table('prc_estimate_totals')->where('id', $child)->update(['parent_id' => $foreignTotal]),
        'cycle' => DB::table('prc_estimate_totals')->where('id', $root)->update(['parent_id' => $child]),
        'unknown' => DB::table('prc_estimate_totals')->where('id', $root)->update(['source_parent_node_id' => 'missing']),
        'blank' => DB::table('prc_estimate_totals')->where('id', $root)->update(['source_parent_node_id' => '   ']),
        'conflict' => DB::table('prc_estimate_totals')->where('id', $child)->update(['source_parent_node_id' => 'other']),
    };

    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    if (in_array($fault, ['validation', 'late-validation'], true)) {
        expect($changedAfterSelection)->toBeTrue();
    }
    $run = DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->sole();
    expect($run->reused_from_run_id)->toBeNull()
        ->and($run->publication_status)->toBe('unpublished')
        ->and(DB::table('prc_estimates')->where('analysis_run_id', $run->id)->exists())->toBeFalse()
        ->and(DB::table('prc_analysis_promotions')->where('document_version_id', $target->documentVersionId)->exists())->toBeFalse()
        ->and(DB::table('prc_process_work')->where('document_version_id', $target->documentVersionId)->where('stage', 'screening')->count())->toBe(1)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'другая версия документа' => 'version',
    'повреждённые сведения об источнике итога' => 'provenance',
    'отмена подтверждения после выбора донора' => 'validation',
    'отмена проверки после чтения заголовка' => 'late-validation',
    'родитель подраздела из другой сметы' => 'section',
    'позиция ссылается на чужой раздел' => 'item',
    'повтор позиции раздела' => 'positions',
    'неоднозначное название вида работ' => 'work-types',
    'вложенный вид работ' => 'hierarchy',
    'нечисловая ставка накладных расходов' => 'rate',
    'родитель итога из другой сметы' => 'total',
    'цикл в итогах' => 'cycle',
    'неизвестный ключ родителя' => 'unknown',
    'родитель указан одними пробелами' => 'blank',
    'ключ противоречит parent_id' => 'conflict',
]);

test('AnalysisReuseService проверяет verifier_version, закрывает ручной request при hit и разрешает rerun переиспользованного анализа', function (): void {
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $base = AiFixtures::recipe();
    $recipe = (new AnalysisRecipeFactory)->make($base->preparationHash, $base->llm, new CoverageStrategy(8, 1));
    $connections = app(AnalysisProviderConnections::class);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connections->register(new AnalysisProviderConnection($recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);
    app()->bind(AnalysisTargetSelector::class, DefaultEnvTargetSelector::class);

    $domain = DocumentStorageFixtures::domain();
    $cov = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');

    // 1) Legacy/older donor run WITHOUT verifier_version in recipe_json MUST miss!
    $docLegacy = DocumentStorageFixtures::document();
    $revLegacy = DocumentStorageFixtures::observe(new DocumentHead($docLegacy->id, 1, null), DocumentStorageFixtures::upload('verifier-miss-bytes', $domain));
    $reprUploadMiss = DocumentStorageFixtures::upload("[page:1]\nЛСР без verifier_version\n", $domain);
    $repLegacyId = app(ProcessTransaction::class)->run(function () use ($domain, $revLegacy, $reprUploadMiss, $recipe, $cov): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked($revLegacy->head, $reprUploadMiss, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $cov);
    });
    $legacyRecipe = new AnalysisRecipe(
        $recipe->preparationHash,
        $recipe->analyzerVersion,
        $recipe->tasks,
        $recipe->llm,
        $recipe->coverage,
        $recipe->currency,
        $recipe->locale,
        $recipe->screening,
        new ExtractionArithmeticPolicy('0.00', '0.01', verifierVersion: null),
    );
    $legacyRunId = LedgerFixtures::uuid();
    $ignoreJson = CanonicalJson::encode([
        'document_type' => 'contract_draft',
        'confidence' => 0.95,
        'summary' => 'Legacy contract without verifier_version',
        'estimate_cardinality' => 'none',
        'tags' => [],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'lt_50',
        ],
        'estimate_subtype' => null,
        'classification_note' => null,
    ]);
    DB::insert(
        "INSERT INTO prc_analysis_runs(id, document_version_id, representation_id, representation_hash, recipe_json, recipe_schema_version, recipe_hash,
            generation, expected_document_head_generation, expected_analysis_generation, requested_reason, publication_status,
            run_role, input_mode, screening_result, screening_result_schema_version, screening_disposition)
         VALUES (?, ?, ?, decode(?, 'hex'), ?::jsonb, 2, decode(?, 'hex'), 1, ?, 2, 'seed', 'unpublished', 'default', 'windowed_structured', ?::jsonb, 1, 'ignore')",
        [$legacyRunId->value, $revLegacy->id, $repLegacyId, $reprUploadMiss->hash->hex, $legacyRecipe->json, $legacyRecipe->hash->hex, $revLegacy->head->generation, $ignoreJson],
    );
    DB::update('UPDATE prc_document_versions SET analysis_generation = 2, current_analysis_run_id = ? WHERE id = ?', [$legacyRunId->value, $revLegacy->id]);

    $docTargetMiss = DocumentStorageFixtures::document();
    $revTargetMiss = DocumentStorageFixtures::observe(new DocumentHead($docTargetMiss->id, 1, null), DocumentStorageFixtures::upload('verifier-miss-bytes', $domain));
    app(ProcessTransaction::class)->run(function () use ($domain, $revTargetMiss, $reprUploadMiss, $recipe, $cov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($revTargetMiss->head, $reprUploadMiss, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $cov);
    });
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    $missRun = DB::table('prc_analysis_runs')->where('document_version_id', $revTargetMiss->id)->sole();
    expect($missRun->reused_from_run_id)->toBeNull()
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->where('document_version_id', $revTargetMiss->id)->count())->toBe(1);

    // 2) ManualDocumentAnalysis hitting reuse MUST close its process request (`complete`, never stuck `collecting`),
    //    and the resulting reused run MUST be valid for explicit operator rerun!
    $docDonor = DocumentStorageFixtures::document();
    $revDonor = DocumentStorageFixtures::observe(new DocumentHead($docDonor->id, 1, null), DocumentStorageFixtures::upload('manual-reuse-bytes', $domain));
    $reprUploadHit = DocumentStorageFixtures::upload("[page:1]\nДоговор для manual reuse\n", $domain);
    $repDonorId = app(ProcessTransaction::class)->run(function () use ($domain, $revDonor, $reprUploadHit, $recipe, $cov): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked($revDonor->head, $reprUploadHit, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $cov);
    });
    $donorRunId = LedgerFixtures::uuid();
    DB::insert(
        "INSERT INTO prc_analysis_runs(id, document_version_id, representation_id, representation_hash, recipe_json, recipe_schema_version, recipe_hash,
            generation, expected_document_head_generation, expected_analysis_generation, requested_reason, publication_status,
            run_role, input_mode, screening_result, screening_result_schema_version, screening_disposition)
         VALUES (?, ?, ?, decode(?, 'hex'), ?::jsonb, 2, decode(?, 'hex'), 1, ?, 2, 'seed', 'unpublished', 'default', 'windowed_structured', ?::jsonb, 1, 'ignore')",
        [$donorRunId->value, $revDonor->id, $repDonorId, $reprUploadHit->hash->hex, $recipe->json, $recipe->hash->hex, $revDonor->head->generation, $ignoreJson],
    );
    DB::update('UPDATE prc_document_versions SET analysis_generation = 2, current_analysis_run_id = ? WHERE id = ?', [$donorRunId->value, $revDonor->id]);

    $docManual = DocumentStorageFixtures::document();
    $revManual = DocumentStorageFixtures::observe(new DocumentHead($docManual->id, 1, null), DocumentStorageFixtures::upload('manual-reuse-bytes', $domain));
    app(ProcessTransaction::class)->run(function () use ($domain, $revManual, $reprUploadHit, $recipe, $cov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($revManual->head, $reprUploadHit, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $cov);
    });
    DB::table('prc_documents')->where('id', $docManual->id)->update(['status' => 'prepared']);

    $actor = User::factory()->create();
    $commandId = ProcessUuid::random();
    $processRunId = ProcessUuid::derived('analysis-command:'.$commandId->value);
    $manualService = app(ManualDocumentAnalysis::class);
    $manualService->request($docManual->id, $commandId, $recipe->llm, $actor->id);
    expect(DB::table('prc_process_runs')->where('id', $processRunId->value)->value('discovery_outcome'))->toBe('collecting');

    expect($manualService->reconcile())->toBe(1);

    $manualProcessRun = DB::table('prc_process_runs')->where('id', $processRunId->value)->sole();
    $reusedManualRun = DB::table('prc_analysis_runs')->where('document_version_id', $revManual->id)->sole();
    expect($manualProcessRun->discovery_outcome)->toBe('complete')
        ->and($manualProcessRun->discovery_closed_at)->not->toBeNull()
        ->and($manualProcessRun->transition_seq)->toBe(2)
        ->and($reusedManualRun->reused_from_run_id)->toBe($donorRunId->value);

    // Explicit rerun of the reused analysis run MUST succeed (even without original screening work row)!
    $rerunWorkId = app(RerunAnalysisAction::class)->runFromRun(new ProcessUuid($reusedManualRun->id), $recipe->llm, actorId: $actor->id);
    $rerunRun = DB::table('prc_analysis_runs')
        ->where('document_version_id', $revManual->id)
        ->where('supersedes_run_id', $reusedManualRun->id)
        ->sole();
    expect($rerunRun->reused_from_run_id)->toBeNull()
        ->and($rerunRun->expected_analysis_generation)->toBe(3)
        ->and(DB::table('prc_process_work')->where('id', $rerunWorkId->value->value)->where('stage', 'screening')->exists())->toBeTrue();
});

test('PrepareFinalizer сохраняет null rules_hash, nested GSFX проверяет archive_depth, и reused run служит базой для LaunchCandidateAnalysisAction', function (): void {
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.prepare.temporary_domain', DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'));
    config()->set('documents.prepare.disk', 'local');

    $policy = app(PreparePolicy::class);
    ExecutionFixtures::authority([StageCode::Prepare]);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));

    // 1) PrepareFinalizer preserves missing rules_hash as null (ineligible for reuse), NEVER stamping current rules.
    $legacyRaw = '%PDF-1.7 legacy-no-rules';
    $legacyDoc = DocumentStorageFixtures::document();
    $legacyRev = DocumentStorageFixtures::observe(new DocumentHead($legacyDoc->id, 1, null), DocumentStorageFixtures::upload($legacyRaw, $domain));
    $legacyWork = new WorkId(LedgerFixtures::uuid());
    $legacyInput = new PrepareInput($legacyRev->id, $policy->hash);
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $legacyWork,
        input: $legacyInput,
        inputRevision: $legacyRev->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');
    $legacyLease = FinalizeFixtures::running($legacyWork);
    $reservations = app(PrepareStorageRepository::class)->reserve($legacyLease);
    assert($reservations instanceof PrepareReservations);
    $legacyText = "[page:1]\nLegacy prepared without rules_hash\n";
    $stream = fopen('php://memory', 'w+b');
    assert(is_resource($stream));
    fwrite($stream, $legacyText);
    rewind($stream);
    $legacyArtifact = app(BlobStore::class)->put($reservations->output, $stream, $reservations->spool);
    fclose($stream);
    $legacyManifest = new PrepareOcrCheckpoint(
        sourceHash: $legacyRev->blob->hash,
        recipeHash: $policy->hash,
        originalPages: 1,
        pageLimit: 1,
        pending: [],
        batches: [new PreparedBatch($legacyArtifact, [new PreparePage(1, PageTextStatus::NativeText)])],
        failed: [],
        nextBatchSize: 1,
    );
    $legacyResult = new PreparedDocument(
        head: $legacyRev->head,
        manifest: $legacyManifest,
        text: $legacyArtifact,
        kind: RepresentationKind::Text,
        mime: 'text/plain',
        meta: ['tool' => 'pdftotext'],
        coverageUnit: CoverageUnit::Page,
        pageCount: 1,
    );
    app(WorkFinalizer::class)->finish($legacyLease, new StageSucceeded($legacyResult));
    app(ArtifactGarbageCollector::class)->cleanup($reservations->spool);
    app(ArtifactGarbageCollector::class)->cleanup($reservations->workspace);

    $legacyRep = DB::table('prc_document_representations')->where('document_version_id', $legacyRev->id)->sole();
    $legacyMeta = json_decode($legacyRep->meta, true, flags: JSON_THROW_ON_ERROR);
    expect(array_key_exists('rules_hash', $legacyMeta))->toBeTrue()
        ->and($legacyMeta['rules_hash'])->toBeNull();

    $legacyTargetDoc = DocumentStorageFixtures::document();
    $legacyTargetRev = DocumentStorageFixtures::observe(new DocumentHead($legacyTargetDoc->id, 1, null), DocumentStorageFixtures::upload($legacyRaw, $domain));
    expect((new PrepareReuseService)->findReusable(
        new PrepareSource($legacyTargetRev->head, $legacyTargetRev->blob, 'application/pdf'),
        $policy->hash,
        PrepareReuseService::computeEffectiveRulesHash(),
        $policy,
    ))->toBeNull();

    // 2) Nested GSFX exceeding archive depth MUST bypass reuse and fail with ArchiveDepthExceeded!
    $gsfxTmp = tempnam(sys_get_temp_dir(), 'gsfx_depth_');
    assert(is_string($gsfxTmp));
    $zip = new ZipArchive;
    $zip->open($gsfxTmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
    $zip->addFromString('Data.xml', '<?xml version="1.0" encoding="utf-8"?><Document ProgramVersion="10.0"><Properties><ObjectName Value="Смета"/><LocNum Value="01-01"/></Properties><Chapters><Chapter Caption="Раздел 1"><Position SysID="1" Num="1" Code="ФЕР01" Name="Работа" Units="м3" Quantity="1"><PriceCurr Base="10"/></Position></Chapter></Chapters></Document>');
    $zip->close();
    $gsfxBytes = (string) file_get_contents($gsfxTmp);
    @unlink($gsfxTmp);

    $topGsfxDoc = DocumentStorageFixtures::document();
    $topGsfxRev = DocumentStorageFixtures::observe(
        new DocumentHead($topGsfxDoc->id, 1, null),
        DocumentStorageFixtures::upload($gsfxBytes, $domain),
        new SourceDocumentMetadata('top.gsfx', 'application/zip', detectedExtension: 'gsfx'),
    );
    $gsfxRepr = DocumentStorageFixtures::upload('{"passport":{"loc_num":"01-01"}}', $domain);
    $sectionCov = new RepresentationCoverage(CoverageUnit::Section, 1, [new DocumentRange(0, 1)], [], [], 'complete');
    app(ProcessTransaction::class)->run(function () use ($domain, $topGsfxRev, $gsfxRepr, $policy, $sectionCov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked(
            $topGsfxRev->head,
            $gsfxRepr,
            $policy->hash,
            RepresentationKind::StructuredXml,
            'complete',
            'gsfx-reader',
            'application/json',
            $sectionCov,
            [
                'tool' => 'gsfx-reader',
                'container_format' => 'gsfx',
                'has_attachments' => false,
                'attachment_count' => 0,
                'rules_hash' => PrepareReuseService::computeEffectiveRulesHash(),
            ],
        );
    });

    config()->set('ai.prepare.archive.max_depth', 2);
    $parentArchDoc = DocumentStorageFixtures::document();
    $parentArchRev = DocumentStorageFixtures::observe(new DocumentHead($parentArchDoc->id, 1, null), DocumentStorageFixtures::upload('outer-zip', $domain));
    $nestedGsfxDoc = Document::factory()->create([
        'platform_id' => $parentArchDoc->platform_id,
        'parent_document_id' => $parentArchDoc->id,
        'archive_depth' => 2,
        'title' => 'nested.gsfx',
        'extension' => 'gsfx',
    ]);
    $nestedGsfxRev = DocumentStorageFixtures::observe(
        new DocumentHead($nestedGsfxDoc->id, 1, null),
        DocumentStorageFixtures::upload($gsfxBytes, $domain),
        new SourceDocumentMetadata('nested.gsfx', 'application/zip', detectedExtension: 'gsfx', parentVersionId: $parentArchRev->id, normalizedEntryPath: 'nested.gsfx', childOrdinal: 1),
    );
    expect((new PrepareReuseService)->findReusable(
        new PrepareSource($nestedGsfxRev->head, $nestedGsfxRev->blob, 'application/zip'),
        $policy->hash,
        PrepareReuseService::computeEffectiveRulesHash(),
        $policy,
    ))->toBeNull();

    $nestedWork = new WorkId(LedgerFixtures::uuid());
    $nestedInput = new PrepareInput($nestedGsfxRev->id, $policy->hash);
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $nestedWork,
        input: $nestedInput,
        inputRevision: $nestedGsfxRev->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    $nestedLease = FinalizeFixtures::running($nestedWork);
    $nestedOutcome = app(PrepareHandler::class)->execute($nestedInput, app(ExecutionContextFactory::class)->open($nestedLease));
    expect($nestedOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($nestedOutcome->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($nestedOutcome->result->reason)->toBe(UnprocessableReason::ArchiveDepthExceeded);
    app(WorkFinalizer::class)->finish($nestedLease, $nestedOutcome);

    // 3) Published reused analysis with donor window plan serves as windowed basis in LaunchCandidateAnalysisAction!
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $base = AiFixtures::recipe();
    $recipe = (new AnalysisRecipeFactory)->make($base->preparationHash, $base->llm, new CoverageStrategy(8, 1));
    $connections = app(AnalysisProviderConnections::class);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connections->register(new AnalysisProviderConnection($recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);
    app()->bind(AnalysisTargetSelector::class, DefaultEnvTargetSelector::class);

    $donorDoc = DocumentStorageFixtures::document();
    $donorRev = DocumentStorageFixtures::observe(new DocumentHead($donorDoc->id, 1, null), DocumentStorageFixtures::upload('windowed-donor-src', $domain));
    $donorText = "[page:1]\nЛСР 03-01-01\n";
    $donorRepr = DocumentStorageFixtures::upload($donorText, $domain);
    $donorCov = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');
    $donorRepId = app(ProcessTransaction::class)->run(function () use ($domain, $donorRev, $donorRepr, $recipe, $donorCov): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked($donorRev->head, $donorRepr, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $donorCov);
    });
    $sourceManifest = (new AnalysisRepresentation)->source($donorText, $donorRepr->hash, $donorCov->json());
    $donorRunId = LedgerFixtures::uuid();
    $donorSnapshot = new AnalysisRunSnapshot(
        id: $donorRunId,
        documentVersionId: $donorRev->id,
        representationId: $donorRepId,
        representationHash: $donorRepr->hash,
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $donorRev->head->generation,
        expectedAnalysisGeneration: 2,
        requestedReason: 'seed',
        source: $sourceManifest,
    );
    app(ProcessTransaction::class)->run(function () use ($donorSnapshot, $sourceManifest): void {
        $analyses = app(AnalysisRepository::class);
        $plans = app(AnalysisPlanRepository::class);
        $analyses->storeRunLocked($donorSnapshot);
        $range = new PageRange(0, 1);
        $win = new AnalysisWindowSnapshot(ProcessUuid::derived('donor-win:'.$donorSnapshot->id->value), $donorSnapshot, 'est:1:pages:0:1', $range, 1, $sourceManifest->anchorsFor($range));
        $analyses->storeWindowLocked($win);
        $plans->sealLocked($donorSnapshot, [new AnalysisWindowPlan($donorSnapshot, 1, $range, [$win])]);
    });
    $pubDigest = ContentHash::of('donor-digest');
    $estScreeningJson = CanonicalJson::encode([
        'document_type' => 'estimate', 'confidence' => 0.99, 'summary' => 'ЛСР', 'estimate_cardinality' => 'single',
        'tags' => ['лср'], 'complexity_tier' => 'medium',
        'complexity_signals' => ['has_two_level_pricing' => false, 'has_multi_row_headers' => false, 'has_multiple_estimates' => false, 'ocr_degraded' => false, 'requires_raw_pdf_vision' => false, 'estimated_positions_bucket' => 'lt_50'],
        'estimate_subtype' => 'lsr_rim', 'classification_note' => null,
    ]);
    DB::update("UPDATE prc_analysis_runs SET publication_status='published', publication_digest=decode(?,'hex'), complexity_tier='medium', analysis_track='track_3_api', screening_result=?::jsonb, screening_result_schema_version=1, screening_disposition='extract' WHERE id=?", [$pubDigest->hex, $estScreeningJson, $donorRunId->value]);
    DB::update('UPDATE prc_document_versions SET published_analysis_run_id=? WHERE id=?', [$donorRunId->value, $donorRev->id]);
    DB::table('prc_estimates')->insert([
        'uuid' => (string) Str::uuid(), 'analysis_run_id' => $donorRunId->value, 'document_version_id' => $donorRev->id,
        'ordinal' => 1, 'estimate_number' => '03-01-01', 'currency' => 'RUB', 'total_amount' => '1000.00', 'rows_extracted' => 1, 'validation_status' => 'valid',
        'analysis_provenance' => '{}', 'analysis_provenance_schema_version' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    // Reuse onto target doc -> published reused run
    $targetDoc = DocumentStorageFixtures::document();
    $targetRev = DocumentStorageFixtures::observe(new DocumentHead($targetDoc->id, 1, null), DocumentStorageFixtures::upload('windowed-donor-src', $domain));
    app(ProcessTransaction::class)->run(function () use ($domain, $targetRev, $donorRepr, $recipe, $donorCov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($targetRev->head, $donorRepr, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $donorCov);
    });
    expect(app(AnalysisFeeder::class)->reconcile())->toBeGreaterThanOrEqual(1);
    $reusedRunId = (string) DB::table('prc_document_versions')->where('id', $targetRev->id)->value('published_analysis_run_id');
    expect($reusedRunId)->not->toBe('')
        ->and(DB::table('prc_analysis_runs')->where('id', $reusedRunId)->value('reused_from_run_id'))->toBe($donorRunId->value);

    $actor = User::factory()->create();
    $targetProfile = (string) array_key_first($connections->profileOptions());
    $candidateId = app(LaunchCandidateAnalysisAction::class)->launch(new CandidateLaunchCommand(
        commandId: ProcessUuid::random()->value,
        documentVersionId: $targetRev->id,
        basisRunId: $reusedRunId,
        inputMode: AnalysisInputMode::WindowedStructured,
        targetRef: $targetProfile,
        reasoningEffort: null,
        actorId: $actor->id,
    ));
    expect(DB::table('prc_analysis_windows')->where('run_id', $candidateId)->count())->toBe(1);

    // Also test legacy reused run WITHOUT local windows: AnalysisPlanRepository::plans() resolves through reused_from_run_id!
    $legacyReusedDoc = DocumentStorageFixtures::document();
    $legacyReusedRev = DocumentStorageFixtures::observe(new DocumentHead($legacyReusedDoc->id, 1, null), DocumentStorageFixtures::upload('legacy-reused-no-windows', $domain));
    $legacyReusedRepId = app(ProcessTransaction::class)->run(function () use ($domain, $legacyReusedRev, $donorRepr, $recipe, $donorCov): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked($legacyReusedRev->head, $donorRepr, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $donorCov);
    });
    $legacyReusedRunId = ProcessUuid::random();
    DB::insert(
        "INSERT INTO prc_analysis_runs(id,document_version_id,representation_id,representation_hash,recipe_json,recipe_schema_version,recipe_hash,generation,expected_document_head_generation,expected_analysis_generation,requested_reason,publication_status,publication_digest,declared_coverage,declared_coverage_schema_version,run_role,input_mode,reused_from_run_id,screening_result,screening_result_schema_version,screening_disposition)
         VALUES (?,?,?,decode(?,'hex'),?::jsonb,2,decode(?,'hex'),1,?,2,'legacy_reused','published',decode(?,'hex'),?::jsonb,2,'default','windowed_structured',?,?::jsonb,1,'extract')",
        [$legacyReusedRunId->value, $legacyReusedRev->id, $legacyReusedRepId, $donorRepr->hash->hex, $recipe->json, $recipe->hash->hex, $legacyReusedRev->head->generation, $pubDigest->hex, CanonicalJson::encode(['source' => $sourceManifest->fields(), 'estimates' => null]), $donorRunId->value, $estScreeningJson],
    );
    DB::update('UPDATE prc_document_versions SET analysis_generation=2,current_analysis_run_id=?,published_analysis_run_id=? WHERE id=?', [$legacyReusedRunId->value, $legacyReusedRunId->value, $legacyReusedRev->id]);

    $candidateId2 = app(LaunchCandidateAnalysisAction::class)->launch(new CandidateLaunchCommand(
        commandId: ProcessUuid::random()->value,
        documentVersionId: $legacyReusedRev->id,
        basisRunId: $legacyReusedRunId->value,
        inputMode: AnalysisInputMode::WindowedStructured,
        targetRef: $targetProfile,
        reasoningEffort: null,
        actorId: $actor->id,
    ));
    expect(DB::table('prc_analysis_windows')->where('run_id', $candidateId2)->count())->toBe(1);

    // 4) PrepareHandler captures spreadsheet filter snapshot ONCE and passes same snapshot to TextGridRenderer & hashing!
    $spreadsheet = new Spreadsheet;
    $sheet1 = $spreadsheet->getActiveSheet();
    $sheet1->setTitle('Смета');
    $sheet1->setCellValue('A1', 'Работа');
    $sheet1->setCellValue('B1', 100);
    $sheet2 = $spreadsheet->createSheet();
    $sheet2->setTitle('Скрытый_Тест');
    $sheet2->setCellValue('A1', 'Служебные данные');
    $xlsxPath = tempnam(sys_get_temp_dir(), 'snapshot_test_').'.xlsx';
    (new Xlsx($spreadsheet))->save($xlsxPath);
    $spreadsheet->disconnectWorksheets();
    $xlsxBytes = (string) file_get_contents($xlsxPath);
    @unlink($xlsxPath);

    $sheetDoc = DocumentStorageFixtures::document();
    $sheetRev = DocumentStorageFixtures::observe(
        new DocumentHead($sheetDoc->id, 1, null),
        DocumentStorageFixtures::upload($xlsxBytes, $domain),
        new SourceDocumentMetadata('snapshot.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', detectedExtension: 'xlsx'),
    );
    $sheetWork = new WorkId(LedgerFixtures::uuid());
    $sheetInput = new PrepareInput($sheetRev->id, $policy->hash);
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $sheetWork,
        input: $sheetInput,
        inputRevision: $sheetRev->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::authority([StageCode::Prepare]);
    $sheetLease = FinalizeFixtures::running($sheetWork);
    $sheetOutcome = app(PrepareHandler::class)->execute($sheetInput, app(ExecutionContextFactory::class)->open($sheetLease));
    expect($sheetOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($sheetOutcome->result)->toBeInstanceOf(PreparedDocument::class)
        ->and($sheetOutcome->result->meta['rules_hash'] ?? null)->toBe(PrepareReuseService::computeEffectiveRulesHash());

    // Verify TextGridRenderer honors an explicitly captured SpreadsheetSheetFilter snapshot even after DB rules mutate.
    $capturedFilter = new SpreadsheetSheetFilter(
        exactCi: ['Скрытый_Тест'],
        regexPatterns: [],
        smetaRuSheets: [],
    );
    $snapshotHash = PrepareReuseService::computeEffectiveRulesHash($capturedFilter);
    expect($snapshotHash)->not->toBe(PrepareReuseService::computeEffectiveRulesHash());

    $xlsxTmpSnapshot = tempnam(sys_get_temp_dir(), 'snapshot_render_').'.xlsx';
    file_put_contents($xlsxTmpSnapshot, $xlsxBytes);
    try {
        $renderedWithSnapshot = app(TextGridRenderer::class)->render($xlsxTmpSnapshot, 'xlsx', sheetFilter: $capturedFilter);
        expect($renderedWithSnapshot)->toBeArray()
            ->and($renderedWithSnapshot['text'])->not->toContain('Скрытый_Тест')
            ->and($renderedWithSnapshot['workbook_manifest']['filtered_service_sheets'])->toContain('Скрытый_Тест');
    } finally {
        @unlink($xlsxTmpSnapshot);
    }
});

test('D2: MissingSettings сохраняет дефолт первого развёртывания, а QueryException приводит к PolicyUnavailableException без платного запуска', function (): void {
    // The queued input predates the outage. A failed read must never mint a fallback recipe.
    $queuedRecipe = app(PreparePolicy::class)->hash;
    $queryFailure = new QueryException(
        'pgsql',
        'SELECT * FROM settings',
        [],
        new PDOException('connection lost'),
    );

    // 1. MissingSettings -> true (совместимость первого развёртывания).
    app()->forgetInstance(EstimateParsingSettings::class);
    app()->bind(EstimateParsingSettings::class, static function (): never {
        throw MissingSettings::create(EstimateParsingSettings::class, ['enable_content_hash_reuse'], 'loading');
    });
    expect((new PrepareReuseService)->isEnabled())->toBeTrue()
        ->and(app(AnalysisReuseService::class)->isEnabled())->toBeTrue();

    // 2. QueryException -> PolicyUnavailableException (не подменяется на true и не пишет fallback rules_hash).
    app()->forgetInstance(EstimateParsingSettings::class);
    app()->bind(EstimateParsingSettings::class, static function () use ($queryFailure): never {
        throw $queryFailure;
    });
    expect(fn () => (new PrepareReuseService)->isEnabled())
        ->toThrow(PolicyUnavailableException::class)
        ->and(fn () => app(AnalysisReuseService::class)->isEnabled())
        ->toThrow(PolicyUnavailableException::class);

    app()->forgetInstance(DocumentAcquisitionSettings::class);
    app()->bind(DocumentAcquisitionSettings::class, static function () use ($queryFailure): never {
        throw $queryFailure;
    });
    expect(fn () => PrepareReuseService::computeEffectiveRulesHash())
        ->toThrow(PolicyUnavailableException::class);

    // 3. PrepareHandler при QueryException возвращает StageDeferred(DependencyUnavailable), не записывая fallback rules_hash.
    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare-d2');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-d2-tmp');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.prepare.temporary_domain', DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'));
    config()->set('documents.prepare.disk', 'local');
    $doc = DocumentStorageFixtures::document();
    $rev = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload('%PDF-1.7 d2-test', $domain));
    $work = new WorkId(LedgerFixtures::uuid());
    $input = new PrepareInput($rev->id, $queuedRecipe);
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $work,
        input: $input,
        inputRevision: $rev->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::authority([StageCode::Prepare]);
    $lease = FinalizeFixtures::running($work);
    $outcome = app(PrepareHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::DependencyUnavailable)
        ->and(DB::table('prc_document_representations')->where('document_version_id', $rev->id)->count())->toBe(0);

    // Восстанавливаем биндинги настроек.
    app()->forgetInstance(EstimateParsingSettings::class);
    app()->forgetInstance(DocumentAcquisitionSettings::class);
    unset(app()[EstimateParsingSettings::class], app()[DocumentAcquisitionSettings::class]);
});

test('параметры OCR закреплены в рецепте и хеше правил на момент создания политики', function (): void {
    $settings = app(DocumentAcquisitionSettings::class);
    app()->instance(DocumentAcquisitionSettings::class, $settings);
    $settings->prepare_max_ocr_pages = 42;
    $settings->prepare_ocr_languages = 'eng';
    $settings->prepare_quality_threshold = 0.25;
    $initial = app(PreparePolicy::class);
    $rules = PrepareReuseService::computeEffectiveRulesHash(policy: $initial);
    expect($initial->languages)->toBe('eng')
        ->and($initial->maxPages)->toBe(42)
        ->and($initial->qualityThreshold)->toBe(0.25);

    $settings->prepare_max_ocr_pages = 43;
    $next = app(PreparePolicy::class);
    expect($next->maxPages)->toBe(43)
        ->and($initial->maxPages)->toBe(42)
        ->and($initial->hash)->not->toEqual($next->hash)
        ->and(PrepareReuseService::computeEffectiveRulesHash(policy: $initial))->toBe($rules)
        ->and(PrepareReuseService::computeEffectiveRulesHash(policy: $next))->not->toBe($rules);
});
