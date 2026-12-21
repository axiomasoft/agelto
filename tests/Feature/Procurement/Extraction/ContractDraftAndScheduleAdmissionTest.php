<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\ContractDraft\ContractDraftLlmPurpose;
use App\Enums\Procurement\Analyzers\ContractDraft\ContractDraftPromptStep;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Analyzers\ContractDraft\ContractDraftAnalyzer;
use App\Services\Procurement\Analyzers\ContractDraft\Pipeline\ContractDraftDeterministicExtractor;
use App\Services\Procurement\Analyzers\ContractDraft\Pipeline\ContractDraftExtractionHandler;
use App\Services\Procurement\Analyzers\ContractDraft\Validation\ContractDraftProposalValidator;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateAnalyzer;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentRepresentationMetadata;
use App\Services\Procurement\Analyzers\TechSpec\TechSpecAnalyzer;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Orchestration\AnalysisStageRouter;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningPolicy;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Errors\UnsupportedConsumer;
use Database\Seeders\PromptSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedPromptCanon;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(RefreshesIntelDatabase::class, WithoutTestTransaction::class);

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    IntelPublicationRepository::clearPreparedCache();
    config()->set('ai.contract_draft_extraction_enabled', false);
    config()->set('ai.tech_spec_extraction_enabled', false);
    config()->set('ai.analyzers', [
        AiDocumentType::Estimate->value => EstimateAnalyzer::class,
        AiDocumentType::TechSpec->value => TechSpecAnalyzer::class,
        AiDocumentType::ContractDraft->value => ContractDraftAnalyzer::class,
    ]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
});

function contractDraftRegisterStages(): void
{
    $registry = new StageRegistry;
    app()->instance(StageRegistry::class, $registry);
    (new AnalysisRuntime)->register($registry);
    $sync = app(ProcessAuthoritySync::class);
    foreach ([StageCode::Screening, StageCode::Extraction, StageCode::Publication] as $stage) {
        $sync->registerHandler($stage, AnalysisRuntime::versionFor($stage));
    }
}

function contractDraftScreeningOutput(float $confidence = 0.94): ScreeningOutputV2
{
    return ScreeningOutputV2::from([
        'document_type' => AiDocumentType::ContractDraft->value,
        'confidence' => $confidence,
        'summary' => 'Проект муниципального контракта на поставку и монтаж оборудования с графиком этапов.',
        'estimate_cardinality' => EstimateCardinality::None->value,
        'tags' => ['contract_draft', 'schedule'],
        'complexity_tier' => ScreeningComplexityTier::Low->value,
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => EstimatedPositionsBucket::Small->value,
        ],
        'is_estimate_candidate' => false,
        'detected_signals' => ['contract_draft_clauses', 'delivery_schedule'],
        'estimate_subtype' => null,
        'estimate_form_variant' => null,
        'tax_regime' => null,
        'recommended_track' => null,
        'classification_note' => null,
    ]);
}

function contractDraftSampleText(): string
{
    return "[page:1]\n"
        ."ПРОЕКТ МУНИЦИПАЛЬНОГО КОНТРАКТА № 42\n"
        ."п. 5.1 Оборудование передаёт заказчик на складе объекта (этаж 2).\n"
        ."п. 6.2 Аванс 15% от этапа 1 выплачивается после подписания счёта.\n"
        ."п. 7.1 Приёмка работ оформляется актом сдачи-приёмки и формой КС-2.\n"
        ."п. 8.1 Гарантийный срок составляет 24 месяца с даты приёмки.\n"
        ."п. 9.1 Место выполнения работ: г. Казань, ул. Промышленная, д. 10.\n"
        ."п. 10.3 Дополнительная пусконаладка выполняется подрядчиком, если предусмотрено заявкой заказчика.\n"
        ."Ответственный исполнитель: Иванов Иван Иванович, тел. +7 (916) 555-12-34, ivanov@example.ru.\n\n"
        ."[page:2]\n"
        ."Приложение 1. График поставки и монтажа\n"
        ."Окончание подачи заявок: 15.03.2027.\n"
        ."Этап 2: Поставка в мае 2027.\n"
        ."Этап 3: Монтаж в течение 7 рабочих дней после передачи оборудования.\n";
}

/**
 * @return array{
 *     run: AnalysisRunSnapshot,
 *     procurement: Procurement,
 *     document: Document,
 *     versionId: int
 * }
 */
function contractDraftBootstrapRun(string $text, int $pageCount = 2): array
{
    PermitFixtures::clean();
    app()->instance(StageRegistry::class, new StageRegistry);
    FinancialFixtures::reset();
    AiFixtures::storageDomains();
    AiFixtures::ensurePromptsSeeded();
    contractDraftRegisterStages();

    $llm = new PinnedLlmContext(
        provider: 'fixture-provider',
        account: 'fixture-account',
        apiVersion: 'v1beta',
        model: 'fixture-model',
        routePolicyVersion: 'route/1',
        options: ['max_output_tokens' => 4096],
        thinking: ['include_thoughts' => false],
    );

    $base = AiFixtures::recipe($llm);
    $recipe = (new AnalysisRecipeFactory)->make(
        preparation: $base->preparationHash,
        context: $llm,
        coverage: new CoverageStrategy(4, 1),
        analyzerVersion: AnalysisRecipe::POSITION_ANALYZER,
    );

    $procurement = Procurement::factory()->create([
        'published_at' => '2026-12-15 10:00:00',
        'currency' => 'RUB',
    ]);
    $document = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Проект_контракта_и_график.docx',
        'extension' => 'docx',
        'status' => DocumentStatus::Prepared,
    ]);
    $domain = DocumentStorageFixtures::domain(capacity: 2_000_000);
    $version = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('immutable contract draft docx bytes', $domain),
    );

    $upload = DocumentStorageFixtures::upload($text, $domain);
    $pages = [];
    for ($p = 1; $p <= $pageCount; $p++) {
        $pages[] = new PreparePage($p, PageTextStatus::NativeText);
    }
    $coverage = new RepresentationCoverage(
        CoverageUnit::Page,
        $pageCount,
        [new DocumentRange(0, $pageCount)],
        [],
        $pages,
        'complete',
    );
    $repId = app(ProcessTransaction::class)->run(function () use ($domain, $version, $upload, $recipe, $coverage): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $version->head,
            $upload,
            $recipe->preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            $coverage,
            [],
        );
    });

    $run = new AnalysisRunSnapshot(
        id: LedgerFixtures::uuid(),
        documentVersionId: $version->id,
        representationId: $repId,
        representationHash: $upload->hash,
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $version->head->generation,
        expectedAnalysisGeneration: 2,
        requestedReason: 'manual',
    );

    $started = DB::transaction(fn (): bool => app(AnalysisRepository::class)->startPreparedRunLocked($document->id, $run));
    expect($started)->toBeTrue();

    DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
        'screening_result' => json_encode(contractDraftScreeningOutput()->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        'screening_result_schema_version' => 2,
        'screening_disposition' => ScreeningDisposition::Extract->value,
        'analysis_track' => 'non_estimate',
    ]);

    return [
        'run' => $run,
        'procurement' => $procurement,
        'document' => $document,
        'versionId' => $version->id,
    ];
}

function contractDraftStoreWork(DocumentExtractionInput|PublicationInput $input, int $revision): WorkId
{
    $workId = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($workId, $input, $revision): void {
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $workId,
            input: $input,
            inputRevision: $revision,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });

    return $workId;
}

test('по умолчанию AI_CONTRACT_DRAFT_EXTRACTION_ENABLED=false даёт Retain/KnownTypeNoAnalyzer и не меняет хэш сметных рецептов', function (): void {
    IsolatedPromptCanon::install();
    app(PromptSeeder::class)->run();

    $registry = app(DocumentAnalyzerRegistry::class);
    $analyzer = $registry->for(AiDocumentType::ContractDraft);

    expect($analyzer)->toBeInstanceOf(ContractDraftAnalyzer::class)
        ->and($analyzer?->hasExtraction())->toBeFalse()
        ->and($registry->pipeline(AiDocumentType::ContractDraft))->toBeNull()
        ->and($registry->registeredPipeline(AiDocumentType::ContractDraft))->toBeInstanceOf(ContractDraftAnalyzer::class)
        ->and($analyzer?->promptSteps())->toBe([ContractDraftPromptStep::ExtractionContractDraft])
        ->and($analyzer?->purposes())->toBe([ContractDraftLlmPurpose::ExtractContractDraft]);

    $policy = app(ScreeningPolicy::class);
    $screening = contractDraftScreeningOutput(0.95);
    $snapshot = new ScreeningPolicySnapshot(0.4, 0.6, false);

    $decisionWithRegistry = $policy->decideForRun($screening, $snapshot);
    $decisionWithoutRegistry = (new ScreeningPolicy)->decide($screening, $snapshot);

    expect($decisionWithRegistry->disposition)->toBe(ScreeningDisposition::Retain)
        ->and($decisionWithRegistry->reason)->toBe(ScreeningDecisionReason::KnownTypeNoAnalyzer)
        ->and($decisionWithRegistry->extractionDispatched)->toBeFalse()
        ->and($decisionWithoutRegistry->disposition)->toBe(ScreeningDisposition::Retain)
        ->and($decisionWithoutRegistry->reason)->toBe(ScreeningDecisionReason::KnownTypeNoAnalyzer)
        ->and($decisionWithoutRegistry->extractionDispatched)->toBeFalse();

    // Хэш сметного рецепта не зависит от флага AI_CONTRACT_DRAFT_EXTRACTION_ENABLED.
    $llm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', [], []);
    $base = AiFixtures::recipe($llm);
    $hashOff = (new AnalysisRecipeFactory)->make($base->preparationHash, $llm, new CoverageStrategy(4, 1))->hash->hex;

    config()->set('ai.contract_draft_extraction_enabled', true);
    $hashOn = (new AnalysisRecipeFactory)->make($base->preparationHash, $llm, new CoverageStrategy(4, 1))->hash->hex;

    expect($hashOn)->toBe($hashOff);

    // Проверка компиляции wire-схемы задачи ContractDraftAnalyzer через ProviderSchemaCompiler.
    $tasks = $analyzer->tasks(static fn (string $step): PromptSnapshot => new PromptSnapshot("Prompt {$step}", 1));
    expect($tasks)->toHaveCount(1)
        ->and($tasks[0]->purpose)->toBe(TaskPurpose::ExtractContractDraft);
    (new ProviderSchemaCompiler)->compile($tasks[0]->schema);

    expect(fn () => $analyzer->dispatchExtraction(1))->toThrow(UnsupportedConsumer::class);
});

test('ContractDraftAnalyzer извлекает проект договора и секцию schedule (section_role_id=5) в agelto_intel без записей в prc_estimates', function (): void {
    config()->set('ai.contract_draft_extraction_enabled', true);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);

    $policy = app(ScreeningPolicy::class);
    $decision = $policy->decideForRun(contractDraftScreeningOutput(0.96), new ScreeningPolicySnapshot(0.4, 0.6, false));
    expect($decision->disposition)->toBe(ScreeningDisposition::Extract)
        ->and($decision->reason)->toBe(ScreeningDecisionReason::AnalyzerAvailable)
        ->and($decision->extractionDispatched)->toBeTrue();

    $boot = contractDraftBootstrapRun(contractDraftSampleText(), 2);
    $run = $boot['run'];

    // 1. Стадия extraction через ExtractionHandler -> AnalysisStageRouter -> ContractDraftExtractionHandler
    $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);
    $extractionWork = contractDraftStoreWork($extractionInput, $run->expectedDocumentHeadGeneration);
    $extractionLease = FinalizeFixtures::running($extractionWork);
    $extractionCtx = app(ExecutionContextFactory::class)->open($extractionLease);

    $extractionOutcome = app(ExtractionHandler::class)->execute($extractionInput, $extractionCtx);
    expect($extractionOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($extractionOutcome->result)->toBeInstanceOf(DocumentExtractionEnvelope::class);

    $extractionCompletion = app(WorkFinalizer::class)->finish($extractionLease, $extractionOutcome);
    expect($extractionCompletion->status)->toBe(CompletionStatus::Applied);

    // 2. Стадия publication через PublicationHandler -> AnalysisStageRouter -> ContractDraftPublicationHandler -> IntelPublicationRepository
    $pubRow = DB::table('prc_process_work')
        ->where('stage', StageCode::Publication->value)
        ->where('analysis_run_id', $run->id->value)
        ->sole();
    $publicationWork = new WorkId(new ProcessUuid((string) $pubRow->id));
    $publicationInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
    $publicationLease = FinalizeFixtures::running($publicationWork);
    $publicationCtx = app(ExecutionContextFactory::class)->open($publicationLease);

    $publicationOutcome = app(PublicationHandler::class)->execute($publicationInput, $publicationCtx);
    expect($publicationOutcome)->toBeInstanceOf(StageSucceeded::class);

    $publicationCompletion = app(WorkFinalizer::class)->finish($publicationLease, $publicationOutcome);
    expect($publicationCompletion->status)->toBe(CompletionStatus::Applied);

    // 3. Проверка agelto_intel: 1 активный синтез, 2 секции (contract_draft=4 и schedule=5), PII очищены!
    $intelSynthesis = DB::connection('intel')->table('intel_document_syntheses')
        ->where('document_version_id', $run->documentVersionId)
        ->where('analysis_run_id', $run->id->value)
        ->sole();

    expect($intelSynthesis->is_active)->toBeTrue()
        ->and((int) $intelSynthesis->state)->toBe(2)
        ->and((int) $intelSynthesis->pii_state)->toBeIn([1, 2]);

    $intelSections = DB::connection('intel')->table('intel_document_sections')
        ->where('synthesis_id', $intelSynthesis->id)
        ->orderBy('section_role_id')
        ->get();

    expect($intelSections)->toHaveCount(2)
        ->and((int) $intelSections[0]->section_role_id)->toBe(SectionRoleCode::ContractDraft->value)
        ->and($intelSections[0]->section_schema)->toBe('contract-draft/1')
        ->and((int) $intelSections[1]->section_role_id)->toBe(SectionRoleCode::Schedule->value)
        ->and($intelSections[1]->section_schema)->toBe('schedule/1');

    // Полный payload из agelto_intel проверяет все S05-правила и отсутствие ПДн.
    $storedPayload = json_decode((string) $intelSynthesis->payload_inline, true, flags: JSON_THROW_ON_ERROR);
    $rawPayloadJson = (string) $intelSynthesis->payload_inline;
    expect($rawPayloadJson)->not->toContain('ivanov@example.ru')
        ->and($rawPayloadJson)->not->toContain('555-12-34')
        ->and($rawPayloadJson)->not->toContain('Иванов Иван Иванович');

    $contractPayload = $storedPayload['sections'][0]['payload'];
    $schedulePayload = $storedPayload['sections'][1]['payload'];

    expect($contractPayload['document_status'])->toBe('draft')
        ->and($contractPayload['is_executed_fact'])->toBeFalse();

    $supplyTerms = array_values(array_filter($contractPayload['terms'], static fn (array $t): bool => $t['category'] === 'supply_side'));
    $paymentTerms = array_values(array_filter($contractPayload['terms'], static fn (array $t): bool => $t['category'] === 'payment'));
    $conditionalTerms = array_values(array_filter($contractPayload['terms'], static fn (array $t): bool => $t['is_conditional'] === true));

    expect($supplyTerms)->toHaveCount(1)
        ->and($supplyTerms[0]['obligated_party'])->toBe('customer')
        ->and($paymentTerms)->toHaveCount(1)
        ->and($paymentTerms[0]['payment_percent'])->toBe('15')
        ->and($paymentTerms[0]['payment_base'])->toBe('stage')
        ->and($paymentTerms[0]['payment_amount'])->toBeNull()
        ->and($conditionalTerms)->not->toBeEmpty()
        ->and($conditionalTerms[0]['polarity'])->toBe('conditional');

    // В секции schedule: этап 2 (май 2027, delivery) + этап 3 (относительный 7 рабочих дней после передачи, без календарной даты),
    // а окончание подачи заявок (15.03.2027) НЕ попало в entries, а записано в issues с non_delivery_deadline.
    $scheduleEntries = $schedulePayload['entries'];
    expect($scheduleEntries)->toHaveCount(2);

    $mayEntry = array_values(array_filter($scheduleEntries, static fn (array $e): bool => $e['stage_key'] === 'stage_2'));
    $relativeEntry = array_values(array_filter($scheduleEntries, static fn (array $e): bool => $e['stage_key'] === 'stage_3'));
    $bidEntry = array_values(array_filter($scheduleEntries, static fn (array $e): bool => $e['date_role'] === 'bid_submission'));

    expect($mayEntry)->toHaveCount(1)
        ->and($mayEntry[0]['date_role'])->toBe('delivery')
        ->and($mayEntry[0]['date_precision'])->toBe('month')
        ->and($mayEntry[0]['start_date'])->toBe('2027-05')
        ->and($relativeEntry)->toHaveCount(1)
        ->and($relativeEntry[0]['date_role'])->toBe('installation')
        ->and($relativeEntry[0]['date_precision'])->toBe('relative')
        ->and($relativeEntry[0]['duration_value'])->toBe(7)
        ->and($relativeEntry[0]['calendar_kind'])->toBe('working_days')
        ->and($relativeEntry[0]['start_date'])->toBeNull()
        ->and($relativeEntry[0]['end_date'])->toBeNull()
        ->and($bidEntry)->toBeEmpty();

    $nonDeliveryIssues = array_values(array_filter(
        $schedulePayload['issues'],
        static fn (array $i): bool => $i['reason'] === 'non_delivery_deadline',
    ));
    expect($nonDeliveryIssues)->toHaveCount(1);

    // 4. Проверка основной БД agelto: 0 записей в prc_estimates, лёгкий указатель intel-pointer/1 в prc_ai_analyses!
    expect(DB::table('prc_estimates')->count())->toBe(0);

    $analysis = Analysis::query()
        ->where('document_version_id', $run->documentVersionId)
        ->where('step', AnalysisStep::Extraction->value)
        ->where('status', AnalysisStatus::Succeeded->value)
        ->sole();

    expect($analysis->document_type)->toBe(AiDocumentType::ContractDraft->value)
        ->and($analysis->result?->get('schema'))->toBe(IntelPointerProjection::SCHEMA)
        ->and($analysis->result?->get('synthesis_id'))->toBe($intelSynthesis->id);

    $summary = app(ContractDraftAnalyzer::class)->summarize($analysis);
    expect($summary->title)->toContain('Проект договора (intel)')
        ->and($summary->metrics)->toHaveCount(3);
});

test('выключение AI_CONTRACT_DRAFT_EXTRACTION_ENABLED во время полёта останавливает новые постановки, но in-flight работы доходят через registeredPipeline()', function (): void {
    config()->set('ai.contract_draft_extraction_enabled', true);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);

    $boot = contractDraftBootstrapRun(contractDraftSampleText(), 2);
    $run = $boot['run'];

    // Постановка работы произошла при включённом флаге.
    $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);
    $extractionWork = contractDraftStoreWork($extractionInput, $run->expectedDocumentHeadGeneration);
    $extractionLease = FinalizeFixtures::running($extractionWork);

    // Выключаем флаг во время полёта!
    config()->set('ai.contract_draft_extraction_enabled', false);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);

    // Новые постановки остановлены.
    expect(app(DocumentAnalyzerRegistry::class)->pipeline(AiDocumentType::ContractDraft))->toBeNull()
        ->and(app(ScreeningPolicy::class)->decideForRun(contractDraftScreeningOutput(0.95), new ScreeningPolicySnapshot(0.4, 0.6, false))->disposition)
        ->toBe(ScreeningDisposition::Retain);

    // Уже поставленная работа проходит AnalysisStageRouter через registeredPipeline(),
    // а оконный ExtractionWindowInput по-прежнему запрещён (usesWindowPlan === false).
    $router = app(AnalysisStageRouter::class);
    expect($router->pipeline($extractionInput))->toBeInstanceOf(ContractDraftAnalyzer::class)
        ->and(fn () => $router->pipeline(new ExtractionWindowInput($run->id, 'w-1', $run->recipe->hash)))
        ->toThrow(PublicationBlocked::class);

    $outcome = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($extractionLease));
    expect($outcome)->toBeInstanceOf(StageSucceeded::class);
    expect(app(WorkFinalizer::class)->finish($extractionLease, $outcome)->status)->toBe(CompletionStatus::Applied);

    // И стадия publication также доходит при выключенном флаге!
    $pubRow = DB::table('prc_process_work')
        ->where('stage', StageCode::Publication->value)
        ->where('analysis_run_id', $run->id->value)
        ->sole();
    $pubInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
    $pubLease = FinalizeFixtures::running(new WorkId(new ProcessUuid((string) $pubRow->id)));

    $pubOutcome = app(PublicationHandler::class)->execute($pubInput, app(ExecutionContextFactory::class)->open($pubLease));
    expect($pubOutcome)->toBeInstanceOf(StageSucceeded::class);
    expect(app(WorkFinalizer::class)->finish($pubLease, $pubOutcome)->status)->toBe(CompletionStatus::Applied);
    expect(DB::connection('intel')->table('intel_document_syntheses')->where('analysis_run_id', $run->id->value)->where('is_active', true)->count())->toBe(1);
});

test('валидатор отклоняет нарушения S05 (вычисленный аванс от цены контракта, окончание подачи заявок в графике, выдуманная дата для относительного срока, конфликтующие сроки без отметки)', function (): void {
    $text = "[page:1]\n"
        ."Проект контракта.\n"
        ."п. 3.1 Дополнительная поставка, если предусмотрено заявкой заказчика.\n"
        ."п. 4.1 Аванс 15% от этапа 1.\n"
        ."Окончание подачи заявок: 15.03.2027.\n"
        ."Этап 2: Монтаж в течение 7 рабочих дней после передачи.\n"
        ."Этап 1: Поставка 10.05.2027.\n"
        ."Этап 1: Поставка 25.06.2027.\n";

    $metadata = new FragmentRepresentationMetadata(
        documentVersionId: 101,
        representationId: 202,
        kind: RepresentationKind::Text->value,
        contentHash: hash('sha256', $text),
        sizeBytes: strlen($text),
        pageCount: 1,
        coverageSchemaVersion: 1,
        coverageManifestJson: json_encode(['unit' => 'page', 'total' => 1, 'status' => 'complete'], JSON_THROW_ON_ERROR),
    );
    $manifest = FragmentManifest::fromMetadata(SubjectRef::procurement(77), $metadata, $text);
    $fragId = $manifest->parts[0]->id;
    $validator = new ContractDraftProposalValidator;

    // 1. Нарушение: условная оговорка помечена как affirmed / is_conditional=false
    $conditionalViolation = [
        'schema' => 'contract-draft-proposal/1',
        'document_status' => 'draft',
        'terms' => [[
            'id' => 't1',
            'category' => 'obligation',
            'obligated_party' => 'contractor',
            'action' => 'Дополнительная поставка',
            'is_conditional' => false,
            'polarity' => 'affirmed',
            'provenance_tier' => 'text',
            'null_reason' => null,
            'evidence' => [['fragment_id' => $fragId, 'quote' => 'Дополнительная поставка, если предусмотрено заявкой заказчика.']],
        ]],
        'schedule' => [],
        'review' => [],
        'issues' => [],
    ];
    expect($validator->validate($conditionalViolation, $manifest)->valid)->toBeFalse();

    // 2. Нарушение: аванс от этапа с вычисленной суммой от всего контракта
    $advanceViolation = [
        'schema' => 'contract-draft-proposal/1',
        'document_status' => 'draft',
        'terms' => [[
            'id' => 't1',
            'category' => 'payment',
            'obligated_party' => 'customer',
            'action' => 'Аванс 15%',
            'is_conditional' => false,
            'payment_percent' => '15',
            'payment_amount' => '150000.00',
            'payment_base' => 'stage',
            'polarity' => 'affirmed',
            'provenance_tier' => 'text',
            'null_reason' => null,
            'evidence' => [['fragment_id' => $fragId, 'quote' => 'п. 4.1 Аванс 15% от этапа 1.']],
        ]],
        'schedule' => [],
        'review' => [],
        'issues' => [],
    ];
    expect($validator->validate($advanceViolation, $manifest)->valid)->toBeFalse();

    // 3. Нарушение: окончание подачи заявок записано в график как delivery
    $bidViolation = [
        'schema' => 'contract-draft-proposal/1',
        'document_status' => 'draft',
        'terms' => [],
        'schedule' => [[
            'id' => 's1',
            'stage_key' => 'stage_1',
            'stage_label' => 'Этап 1',
            'end_date' => '2027-03-15',
            'date_precision' => 'day',
            'date_role' => 'delivery',
            'provenance_tier' => 'text',
            'null_reason' => null,
            'evidence' => [['fragment_id' => $fragId, 'quote' => 'Окончание подачи заявок: 15.03.2027.']],
        ]],
        'review' => [],
        'issues' => [],
    ];
    expect($validator->validate($bidViolation, $manifest)->valid)->toBeFalse();

    // 4. Нарушение: относительный срок с выдуманной календарной датой
    $relativeViolation = [
        'schema' => 'contract-draft-proposal/1',
        'document_status' => 'draft',
        'terms' => [],
        'schedule' => [[
            'id' => 's1',
            'stage_key' => 'stage_2',
            'stage_label' => 'Этап 2',
            'depends_on_event' => 'передачи',
            'end_date' => '2027-05-10',
            'date_precision' => 'relative',
            'duration_value' => 7,
            'calendar_kind' => 'working_days',
            'date_role' => 'installation',
            'provenance_tier' => 'text',
            'null_reason' => null,
            'evidence' => [['fragment_id' => $fragId, 'quote' => 'Этап 2: Монтаж в течение 7 рабочих дней после передачи.']],
        ]],
        'review' => [],
        'issues' => [],
    ];
    expect($validator->validate($relativeViolation, $manifest)->valid)->toBeFalse();

    // 5. Детерминированный извлекатель корректно помечает два конфликтующих срока этапа 1 как conflict + conflicting_dates
    $extracted = (new ContractDraftDeterministicExtractor)->extract($manifest);
    $validated = $validator->validate($extracted, $manifest);
    expect($validated->valid)->toBeTrue()
        ->and($validated->piiState)->toBe(PiiState::Clean);

    $stage1Entries = array_values(array_filter($validated->schedule, static fn (array $e): bool => $e['stage_key'] === 'stage_1'));
    $conflictIssues = array_values(array_filter($validated->issues, static fn (array $i): bool => $i['reason'] === 'conflicting_dates'));
    expect($stage1Entries)->toHaveCount(2)
        ->and($stage1Entries[0]['null_reason'])->toBe('conflict')
        ->and($stage1Entries[1]['null_reason'])->toBe('conflict')
        ->and($conflictIssues)->not->toBeEmpty();
});

test('повторная публикация contract_draft/schedule идемпотентна, а сбой agelto_intel переводит работу в deferred(dependency_unavailable)', function (): void {
    config()->set('ai.contract_draft_extraction_enabled', true);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);

    $boot = contractDraftBootstrapRun(contractDraftSampleText(), 2);
    $run = $boot['run'];

    // Симулируем недоступность agelto_intel на extraction -> StageDeferred(DependencyUnavailable), 0 записей в prc_estimates.
    $intelConfig = (array) config('database.connections.intel', []);
    config()->set('database.connections.intel_unavailable_test', [
        ...$intelConfig,
        'host' => '127.0.0.1',
        'port' => 1,
        'connect_timeout' => 1,
    ]);
    $failingSyntheses = new IntelSynthesisRepository(connection: 'intel_unavailable_test');
    $failingHandler = new ContractDraftExtractionHandler(
        analyses: app(AnalysisRepository::class),
        representation: app(AnalysisRepresentation::class),
        clock: app(ProcessClock::class),
        syntheses: $failingSyntheses,
    );
    $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);
    $workId = contractDraftStoreWork($extractionInput, $run->expectedDocumentHeadGeneration);
    $lease = FinalizeFixtures::running($workId);

    $deferredOutcome = $failingHandler->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease));
    expect($deferredOutcome)->toBeInstanceOf(StageDeferred::class)
        ->and($deferredOutcome->reason)->toBe(DeferralReason::DependencyUnavailable)
        ->and(DB::table('prc_estimates')->count())->toBe(0);

    // Повторный штатный запуск extraction + повторный вызов upsertCandidate/preparePublication идемпотентен.
    $realOutcome1 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease));
    $realOutcome2 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease));

    expect($realOutcome1)->toBeInstanceOf(StageSucceeded::class)
        ->and($realOutcome2)->toBeInstanceOf(StageSucceeded::class);

    expect(DB::connection('intel')->table('intel_document_syntheses')->where('analysis_run_id', $run->id->value)->count())->toBe(1);
    expect(DB::connection('intel')->table('intel_document_sections')->count())->toBe(2);

    // Повторный PromptSeeder также идемпотентен.
    IsolatedPromptCanon::install();
    app(PromptSeeder::class)->run();
    app(PromptSeeder::class)->run();
    $this->artisan('ai:prompts:sync', ['--check' => true])->assertExitCode(0);
});
