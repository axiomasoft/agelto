<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\SmartAnalysisTargetSelector;
use App\Services\Procurement\Extraction\Pipeline\DiscoveryStep;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ComplexityGuard;
use App\Services\Procurement\Screening\ScreeningContract;
use App\Services\Procurement\Screening\ScreeningHandler;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Contracts\Transport\ProviderSendGate;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

function registerFixtureProviderTarget(PinnedLlmContext $llm, string $period): void
{
    $origin = CanonicalOrigin::fromUrl('https://fixture.test');
    $profile = TransportFixtures::profile(['total_seconds' => 4]);
    app(AnalysisProviderConnections::class)->register(new AnalysisProviderConnection(
        $llm,
        $origin->value(),
        FinancialFixtures::pricing(),
        $period,
        $profile,
        'fixture-only-key',
    ), preferred: true);
    app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey($llm->provider), [
        new SourceTargetDefinition("provider:{$llm->provider}:generate", 'provider', $origin, [$profile], new OriginBudgetPolicy(600, 1, 2)),
    ]));
}

test('ScreeningHandler корректно обрабатывает AgentHubPending и OutboundUnavailable без пометки как не-смета', function (): void {
    $llm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work($llm);
    registerFixtureProviderTarget($run->recipe->llm, $period);
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $contexts = app(ExecutionContextFactory::class);

    // 1. AgentHubPending -> StageDeferred(WaitingRemoteJob)
    $pendingOutcome = new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(new DateTimeImmutable('+15 seconds')));
    app()->bind(AnalysisProviderSendGate::class, static fn () => throw new AgentHubPending($pendingOutcome));
    $outPending = app(ScreeningHandler::class)->execute($input, $contexts->open($lease));
    expect($outPending)->toBe($pendingOutcome)
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('screening_result'))->toBeNull();

    // 2. OutboundUnavailable(TransportDeferred) -> StageDeferred(DependencyUnavailable)
    app()->bind(AnalysisProviderSendGate::class, static fn () => throw OutboundUnavailable::dependency(45));
    $outDeferred = app(ScreeningHandler::class)->execute($input, $contexts->open($lease));
    expect($outDeferred)->toBeInstanceOf(StageDeferred::class)
        ->and($outDeferred->reason)->toBe(DeferralReason::DependencyUnavailable)
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('screening_result'))->toBeNull();

    // 3. OutboundUnavailable(TransportBlocked) -> StageBlocked(Paused)
    app()->bind(AnalysisProviderSendGate::class, static fn () => throw new OutboundUnavailable(
        new TransportBlocked(NetworkBlockedReason::Paused),
    ));
    $outBlocked = app(ScreeningHandler::class)->execute($input, $contexts->open($lease));
    expect($outBlocked)->toBeInstanceOf(StageBlocked::class)
        ->and($outBlocked->reason)->toBe(BlockedReason::Paused)
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('screening_result'))->toBeNull();
});

test('DiscoveryStep и ExtractionHandler корректно обрабатывают OutboundUnavailable', function (): void {
    $llm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    $contexts = app(ExecutionContextFactory::class);

    // 4. DiscoveryStep catches OutboundUnavailable cleanly
    [$pageWork, $pageLease, $pageRun, $period] = PageRuntimeFixtures::work($llm);
    registerFixtureProviderTarget($pageRun->recipe->llm, $period);
    $screeningInput = new ScreeningInput($pageRun->documentVersionId, $pageRun->representationHash, $pageRun->recipe->hash);
    $finalizer = app(WorkFinalizer::class);
    PageRuntimeFixtures::capture($pageLease, $pageRun, $period, ScreeningRuntimeFixtures::raw());
    $finalizer->finish($pageLease, app(ScreeningHandler::class)->execute($screeningInput, $contexts->open($pageLease)));
    $pageLease = FinalizeFixtures::running($pageWork);

    app()->bind(AnalysisProviderSendGate::class, static fn () => throw OutboundUnavailable::dependency(20));
    $progress = $pageLease->checkpoint->stageProgress;
    $discOut = app(DiscoveryStep::class)->execute($pageRun, $progress, $contexts->open($pageLease));
    expect($discOut)->toBeInstanceOf(StageDeferred::class)
        ->and($discOut->reason)->toBe(DeferralReason::DependencyUnavailable);
});

test('ExtractionHandler корректно обрабатывает OutboundUnavailable', function (): void {
    $llm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    $contexts = app(ExecutionContextFactory::class);

    // 5. ExtractionHandler catches OutboundUnavailable cleanly
    [, $extLease, $extWindow, $period] = ExtractionRuntimeFixtures::work(recipe: AiFixtures::recipe($llm));
    registerFixtureProviderTarget($extWindow->run->recipe->llm, $period);
    app()->bind(AnalysisProviderSendGate::class, static fn () => throw OutboundUnavailable::dependency(25));
    $extOut = app(ExtractionHandler::class)->execute(
        new ExtractionWindowInput($extWindow->run->id, $extWindow->windowKey, $extWindow->run->recipe->hash),
        $contexts->open($extLease),
    );
    expect($extOut)->toBeInstanceOf(StageDeferred::class)
        ->and($extOut->reason)->toBe(DeferralReason::DependencyUnavailable);
});

test('AnalysisGeneration::screeningReceipt отправляет компактное превью ScreeningPreviewBuilder вместо 8 МБ текста', function (): void {
    $largeLines = [];
    for ($i = 1; $i <= 2500; $i++) {
        $largeLines[] = "{$i}\tПозиция номер {$i} монтажные работы в здании с длинным описанием\t100.00";
    }
    $largeText = implode("\n", $largeLines);
    expect(strlen($largeText))->toBeGreaterThan(100_000);

    $previewBuilder = app(ScreeningPreviewBuilder::class);
    $preview = $previewBuilder->buildFromRepresentation('text_grid', $largeText, filename: 'big.xlsx');
    expect(mb_strlen($preview, 'UTF-8'))->toBeLessThanOrEqual(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS)
        ->and(strlen($preview))->toBeLessThan(strlen($largeText));

    // Also confirm ScreeningPreviewBuilder::buildForRun() is invoked by AnalysisGeneration::screeningReceipt()
    $llm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work($llm);
    registerFixtureProviderTarget($llm, $period);
    $capturedWire = (object) ['body' => '', 'fingerprint' => ''];
    app()->bind(AnalysisProviderSendGate::class, static function () use ($capturedWire): ProviderSendGate {
        return new class($capturedWire) implements ProviderSendGate
        {
            public function __construct(private object $captured) {}

            public function claimSend(AuthorizedProviderOperation $operation, ProviderWireRequest $wireRequest): SendClaimResult
            {
                $this->captured->body = $wireRequest->body;
                $this->captured->fingerprint = $wireRequest->fingerprint;

                throw new RuntimeException('stop_before_send');
            }

            public function recordTransportOutcome(string $physicalCallId, ProviderTransportOutcome $outcome): void {}
        };
    });
    $snapshot = $run->recipe->tasks->task(TaskPurpose::Screening);
    $task = (new ScreeningContract)->task($snapshot->prompt);

    expect(fn () => app(AnalysisGeneration::class)
        ->screeningReceipt($run, 0, $task, app(ExecutionContextFactory::class)->open($lease)))
        ->toThrow(RuntimeException::class, 'stop_before_send');

    $fpHex = DB::table('llm_provider_calls')->selectRaw("encode(wire_fingerprint, 'hex') AS fp")->sole()->fp;
    $expectedPreview = $previewBuilder->buildForRun($run);
    expect($expectedPreview)->toContain('### SCREENING_METADATA')
        ->and($expectedPreview)->toContain('### DOCUMENT_PREVIEW')
        ->and($capturedWire->body)->toContain('### SCREENING_METADATA')
        ->and($capturedWire->body)->toContain('### DOCUMENT_PREVIEW')
        ->and($fpHex)->not->toBe('')
        ->and($fpHex)->toBe($capturedWire->fingerprint);
});

test('Screening -> ComplexityGuard -> SmartTargetResolver записывает complexity_tier/analysis_track и выбирает extraction модель по SmartTargetResolver', function (): void {
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work();
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $terra = LlmModel::query()->where('model_key', 'gpt-6.1-terra')->sole();
    $neon = LlmModel::query()->where('model_key', 'gemini-4-neon')->sole();

    $accOpenAi = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'oai-routing-test',
        'budget_account_id' => 'oai-routing-test',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'credit_deposited_micros' => 50_000_000,
    ]);
    $accGemini = LlmAccount::query()->create([
        'provider_id' => $gemini->id,
        'execution_via' => 'direct_api',
        'label' => 'gem-routing-test',
        'budget_account_id' => 'gem-routing-test',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'credit_deposited_micros' => 50_000_000,
    ]);

    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount($accOpenAi->budget_account_id, 'USD', 1, null, 'fixture', 'Маршрут скрининга');
    $finance->configureAccount($accGemini->budget_account_id, 'USD', 1, null, 'fixture', 'Маршрут извлечения');
    ExecutionTarget::query()->create([
        'account_id' => $accOpenAi->id,
        'model_id' => $terra->id,
        'remote_model_id' => 'gpt-6.1-terra',
        'quota_group' => 'openai_default',
        'allowed_efforts' => ['none', 'low', 'medium', 'high'],
        'default_effort' => 'low',
        'availability' => 'ready',
        'priority' => 1,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    ExecutionTarget::query()->create([
        'account_id' => $accGemini->id,
        'model_id' => $neon->id,
        'remote_model_id' => 'gemini-4-neon',
        'quota_group' => 'gemini_default',
        'allowed_efforts' => ['low', 'medium', 'high', 'xhigh'],
        'default_effort' => 'high',
        'availability' => 'ready',
        'priority' => 1,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $coveragePages = [];
    for ($p = 1; $p <= 4; $p++) {
        $coveragePages[] = ['page' => $p, 'status' => $p <= 3 ? PageTextStatus::OcrText->value : PageTextStatus::NativeText->value];
    }
    DB::statement('ALTER TABLE prc_document_representations DISABLE TRIGGER prc_representations_immutable');
    DB::table('prc_document_representations')->where('id', $run->representationId)->update([
        'meta' => json_encode(['page_count' => 4, 'ocr_page_ratio' => 0.75, 'low_confidence_pages' => 1]),
        'coverage_manifest' => json_encode(['unit' => 'page', 'source_units' => 4, 'covered' => [[0, 4]], 'missing' => [], 'pages' => $coveragePages]),
    ]);
    DB::statement('ALTER TABLE prc_document_representations ENABLE TRIGGER prc_representations_immutable');

    $lowScreening = json_decode(ScreeningRuntimeFixtures::raw(), true, flags: JSON_THROW_ON_ERROR);
    $lowScreening['complexity_tier'] = 'low';

    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);
    $handler = app(ScreeningHandler::class);

    PageRuntimeFixtures::capture($lease, $run, $period, json_encode($lowScreening, JSON_THROW_ON_ERROR));
    $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));

    $lease = FinalizeFixtures::running($work);
    $discovery = json_encode(['pages' => array_map(static fn (int $p): array => ['page_index' => $p, 'estimate_ordinal' => 1], range(0, 3)), 'ambiguous_pages' => []]);
    PageRuntimeFixtures::capture($lease, $run, $period, $discovery, new PageRange(0, 4));
    $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));

    $lease = FinalizeFixtures::running($work);
    $finish = $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));
    expect($finish->state?->value)->toBe('succeeded');

    $runRow = DB::table('prc_analysis_runs')->where('id', $run->id->value)->first();
    $storedScreening = json_decode($runRow->screening_result, true, flags: JSON_THROW_ON_ERROR);
    expect($runRow->complexity_tier)->toBe('high')
        ->and($runRow->analysis_track)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($runRow->screening_result_schema_version)->toBe(2)
        ->and($storedScreening['is_estimate_candidate'])->toBeTrue()
        ->and($storedScreening['estimate_form_variant'])->toBe('bim_421_12col')
        ->and($storedScreening['tax_regime'])->toBe('osno_vat_22')
        ->and($storedScreening['recommended_track'])->toBe('track_3_llm')
        ->and($storedScreening['detected_signals'])->toBe(['fer_gesn_codes']);

    $routingInputs = app(AnalysisRequestRepository::class)->readDocumentRoutingInputs($run->documentVersionId);
    expect($routingInputs['doc_type'])->toBe('estimate')
        ->and($routingInputs['tier']->value)->toBe('high')
        ->and($routingInputs['requires_raw_pdf_vision'])->toBeTrue();

    $extractionWorkId = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'extraction')->orderBy('id')->value('id')));
    $effective = app(AnalysisRequestRepository::class)->effectiveContext($run, $extractionWorkId);
    expect($effective->model)->toBe('gemini-4-neon');

    Http::assertNothingSent();
});

test('ScreeningFinalizer откладывает extraction при AllTargetsExhausted с сохранением retry-after и не откатывается на screening-провайдера', function (): void {
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work();
    (new LlmCatalogSeeder)->run();

    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $neon = LlmModel::query()->where('model_key', 'gemini-4-neon')->sole();
    $accGemini = LlmAccount::query()->create([
        'provider_id' => $gemini->id,
        'execution_via' => 'direct_api',
        'label' => 'gem-exhausted-test',
        'budget_account_id' => 'gem-exhausted-test',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'credit_deposited_micros' => 50_000_000,
    ]);
    app(FinancialReservationRepository::class)->configureAccount($accGemini->budget_account_id, 'USD', 1, null, 'fixture', 'Восстановление цели');
    $cooldownUntil = now()->addSeconds(180);
    $target = ExecutionTarget::query()->create([
        'account_id' => $accGemini->id,
        'model_id' => $neon->id,
        'remote_model_id' => 'gemini-4-neon',
        'quota_group' => 'gemini_default',
        'allowed_efforts' => ['low', 'medium', 'high', 'xhigh'],
        'default_effort' => 'high',
        'availability' => 'cooldown',
        'cooldown_until' => $cooldownUntil,
        'priority' => 1,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    DB::statement('ALTER TABLE prc_document_representations DISABLE TRIGGER prc_representations_immutable');
    DB::table('prc_document_representations')->where('id', $run->representationId)->update([
        'meta' => json_encode(['page_count' => 4, 'ocr_page_ratio' => 0.75, 'low_confidence_pages' => 1]),
    ]);
    DB::statement('ALTER TABLE prc_document_representations ENABLE TRIGGER prc_representations_immutable');

    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);
    $handler = app(ScreeningHandler::class);

    PageRuntimeFixtures::capture($lease, $run, $period, ScreeningRuntimeFixtures::raw());
    $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));

    $lease = FinalizeFixtures::running($work);
    $discovery = json_encode(['pages' => array_map(static fn (int $p): array => ['page_index' => $p, 'estimate_ordinal' => 1], range(0, 3)), 'ambiguous_pages' => []]);
    PageRuntimeFixtures::capture($lease, $run, $period, $discovery, new PageRange(0, 4));
    $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));

    // Finalize attempt while all extraction targets are exhausted -> must defer cleanly!
    $lease = FinalizeFixtures::running($work);
    $deferred = $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));
    $workRow = ExecutionFixtures::work($work);

    expect($deferred->state?->value)->toBe('deferred')
        ->and($workRow->state)->toBe('deferred')
        ->and($workRow->reason_code)->toBe(DeferralReason::NoRoute->value)
        ->and(strtotime($workRow->due_at))->toBeGreaterThanOrEqual($cooldownUntil->getTimestamp() - 1)
        ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBe(0)
        ->and(DB::table('prc_analysis_windows')->count())->toBe(0)
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('screening_result'))->toBeNull();

    // Recover target -> screening finishes with 0 extra LLM calls and pins recovered extraction target
    $target->update(['availability' => 'ready', 'cooldown_until' => null]);
    DB::update("UPDATE prc_process_work SET state='ready', reason_code=NULL, due_at=NULL WHERE id=?", [$work->value->value]);
    $lease = FinalizeFixtures::running($work);
    $finish = $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));

    expect($finish->state?->value)->toBe('succeeded')
        ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBe(2);

    $extractionWorkIds = DB::table('prc_process_work')->where('stage', 'extraction')->pluck('id');
    foreach ($extractionWorkIds as $wid) {
        expect(app(AnalysisRequestRepository::class)->effectiveContext($run, new WorkId(new ProcessUuid($wid)))->model)
            ->toBe('gemini-4-neon');
    }
});

test('SmartAnalysisTargetSelector оценивает токены скрининга по ограниченному превью для 200-стр. PDF и не считает 100-строчный text_grid страницами', function (): void {
    FinancialFixtures::reset();
    AiFixtures::storageDomains();
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();
    $acc = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'luna-triage-test',
        'budget_account_id' => 'luna-triage-test',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'credit_deposited_micros' => 50_000_000,
    ]);
    app(FinancialReservationRepository::class)->configureAccount($acc->budget_account_id, 'USD', 1, null, 'fixture', 'Скрининг большого документа');
    ExecutionTarget::query()->create([
        'account_id' => $acc->id,
        'model_id' => $luna->id,
        'remote_model_id' => 'gpt-6-luna',
        'quota_group' => 'openai_default',
        'allowed_efforts' => ['none', 'low'],
        'default_effort' => 'none',
        'availability' => 'ready',
        'priority' => 1,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $domain = DocumentStorageFixtures::domain();
    $doc = DocumentStorageFixtures::document();
    $version = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload('200p pdf', $domain));
    $repUpload = DocumentStorageFixtures::upload('prepared 200 pages', $domain);
    $coverage200 = new RepresentationCoverage(CoverageUnit::Page, 200, [new DocumentRange(0, 200)], [], [], 'complete');
    $rep200Id = app(ProcessTransaction::class)->run(function () use ($domain, $version, $repUpload, $coverage200): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $version->head, $repUpload, AiFixtures::recipe()->preparationHash,
            RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $coverage200,
            pageCount: 200, tokenEstimate: 450_000,
        );
    });

    $selector = app(SmartAnalysisTargetSelector::class);
    $candidate200 = new PreparedAnalysisCandidate(
        documentId: $doc->id,
        documentVersionId: $version->id,
        representationId: $rep200Id,
        representationHash: $repUpload->hash,
        preparationHash: AiFixtures::recipe()->preparationHash,
        documentHeadGeneration: $version->head->generation,
        analysisGeneration: 1,
        platformId: null,
        procurementId: null,
        fileDisk: $domain->value,
        fileKey: 'dummy',
    );

    // 450k full-doc tokens exceeds openai_max_prompt_tokens (240k), yet bounded preview sizing passes triage admission!
    $context200 = $selector->selectForDocument($candidate200);
    $inputs200 = app(AnalysisRequestRepository::class)->readDocumentRoutingInputs($version->id);
    expect($context200->model)->toBe('gpt-6-luna')
        ->and($inputs200['page_count'])->toBe(200)
        ->and($inputs200['estimated_input_tokens'])->toBeLessThan(60_000);

    // 100-row spreadsheet must have page_count = 1 (NOT 100!)
    $docXlsx = DocumentStorageFixtures::document();
    $verXlsx = DocumentStorageFixtures::observe(new DocumentHead($docXlsx->id, 1, null), DocumentStorageFixtures::upload('100 rows xlsx', $domain));
    $gridUpload = DocumentStorageFixtures::upload("1\tПозиция\t100.00", $domain);
    $coverageGrid = new RepresentationCoverage(CoverageUnit::Row, 100, [new DocumentRange(0, 100)], [], [], 'complete');
    $repGridId = app(ProcessTransaction::class)->run(function () use ($domain, $verXlsx, $gridUpload, $coverageGrid): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $verXlsx->head, $gridUpload, AiFixtures::recipe()->preparationHash,
            RepresentationKind::TextGrid, 'complete', 'fixture/1', 'text/tab-separated-values', $coverageGrid,
            tokenEstimate: 4_000,
        );
    });
    $candidateGrid = new PreparedAnalysisCandidate(
        documentId: $docXlsx->id,
        documentVersionId: $verXlsx->id,
        representationId: $repGridId,
        representationHash: $gridUpload->hash,
        preparationHash: AiFixtures::recipe()->preparationHash,
        documentHeadGeneration: $verXlsx->head->generation,
        analysisGeneration: 1,
        platformId: null,
        procurementId: null,
        fileDisk: $domain->value,
        fileKey: 'dummy',
    );

    $selector->selectForDocument($candidateGrid);
    $inputsGrid = app(AnalysisRequestRepository::class)->readDocumentRoutingInputs($verXlsx->id);
    expect($inputsGrid['page_count'])->toBe(1);
});

test('ScreeningFinalizer не обходит SmartTargetResolver при отключённых extraction-политиках и откладывает на nextRetryAt без создания окон', function (): void {
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work();
    (new LlmCatalogSeeder)->run();

    // Disable ALL extraction policies ('extraction', 'rows', 'column_mapper')
    DB::table('llm_routing_policies')
        ->whereIn('purpose', ['extraction', TaskPurpose::Rows->value, TaskPurpose::ColumnMapper->value])
        ->update(['is_active' => false]);

    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);
    $handler = app(ScreeningHandler::class);

    PageRuntimeFixtures::capture($lease, $run, $period, ScreeningRuntimeFixtures::raw());
    $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));

    $lease = FinalizeFixtures::running($work);
    $discovery = json_encode(['pages' => array_map(static fn (int $p): array => ['page_index' => $p, 'estimate_ordinal' => 1], range(0, 3)), 'ambiguous_pages' => []]);
    PageRuntimeFixtures::capture($lease, $run, $period, $discovery, new PageRange(0, 4));
    $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));

    // Finalize with all extraction policies disabled -> must defer via SmartTargetResolver at nextRetryAt, NOT create windows!
    $lease = FinalizeFixtures::running($work);
    $deferred = $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));
    $workRow = ExecutionFixtures::work($work);

    expect($deferred->state?->value)->toBe('deferred')
        ->and($workRow->state)->toBe('deferred')
        ->and($workRow->reason_code)->toBe(DeferralReason::NoRoute->value)
        ->and($workRow->due_at)->not->toBeNull()
        ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBe(0)
        ->and(DB::table('prc_analysis_windows')->count())->toBe(0)
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('screening_result'))->toBeNull();
});

test('structured_xml в cooldown получает synthetic native, а при NativeParseException откладывается и затем резолвит реальный screening target вместо InvalidRecipeConfiguration', function (): void {
    app()->instance(StageRegistry::class, new StageRegistry);
    FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();
    $acc = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'luna-cooldown-fallback',
        'credential_key' => 'openai_key',
        'budget_account_id' => 'luna-cooldown-fallback',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'credit_deposited_micros' => 50_000_000,
    ]);
    $cooldownUntil = now()->addSeconds(120);
    $target = ExecutionTarget::query()->create([
        'account_id' => $acc->id,
        'model_id' => $luna->id,
        'remote_model_id' => 'gpt-6-luna',
        'quota_group' => 'openai_default',
        'allowed_efforts' => ['none', 'low'],
        'default_effort' => 'none',
        'availability' => 'cooldown',
        'cooldown_until' => $cooldownUntil,
        'priority' => 1,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    config(['llm.credentials' => ['openai_key' => 'sk-test-fallback']]);

    $domain = DocumentStorageFixtures::domain();
    $doc = DocumentStorageFixtures::document();
    $rawUpload = DocumentStorageFixtures::upload('<ExplanatoryNote/>', $domain);
    $version = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), $rawUpload);
    $xmlJson = json_encode([
        'schema_family' => 'gge_explanatory_note',
        'schema_version' => '01-05',
        'guid' => null,
        'sections' => [],
        'items' => [['kind' => 'explanatory_note', 'name' => 'Пояснительная записка']],
    ], JSON_THROW_ON_ERROR);
    $repUpload = DocumentStorageFixtures::upload($xmlJson, $domain);
    $coverage = new RepresentationCoverage(CoverageUnit::Section, 1, [new DocumentRange(0, 1)], [], [], 'complete');
    $repId = app(ProcessTransaction::class)->run(function () use ($domain, $version, $repUpload, $coverage): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $version->head, $repUpload, AiFixtures::recipe()->preparationHash,
            RepresentationKind::StructuredXml, 'complete', 'gge-xml-parser', 'application/json', $coverage,
            meta: ['tool' => 'gge-xml-parser', 'schema_family' => 'gge_explanatory_note'],
        );
    });

    Storage::disk('local')->put('dummy-raw.xml', '<ExplanatoryNote/>');
    $candidate = new PreparedAnalysisCandidate(
        documentId: $doc->id,
        documentVersionId: $version->id,
        representationId: $repId,
        representationHash: $repUpload->hash,
        preparationHash: AiFixtures::recipe()->preparationHash,
        documentHeadGeneration: $version->head->generation,
        analysisGeneration: 1,
        platformId: null,
        procurementId: null,
        fileDisk: 'local',
        fileKey: 'dummy-raw.xml',
    );

    // 1. During cooldown, SmartAnalysisTargetSelector admits structured_xml with synthetic deterministic/native context
    $selectedContext = app(SmartAnalysisTargetSelector::class)->selectForDocument($candidate);
    expect($selectedContext->provider)->toBe('deterministic')
        ->and($selectedContext->account)->toBe('native');

    app(AnalysisFeeder::class)->reconcile();
    $runId = DB::table('prc_analysis_runs')->soleValue('id');
    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid($runId));
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);
    $handler = app(ScreeningHandler::class);

    // Tick 1: seal source
    $lease1 = FinalizeFixtures::running($work);
    $finalizer->finish($lease1, $handler->execute($input, $contexts->open($lease1)));

    // 2. Tick 2 while target STILL in cooldown -> NativeParseException fallback MUST defer (NoRoute) at nextRetryAt, NOT block InvalidRecipeConfiguration!
    $lease2 = FinalizeFixtures::running($work);
    $outDeferred = $handler->execute($input, $contexts->open($lease2));
    expect($outDeferred)->toBeInstanceOf(StageDeferred::class)
        ->and($outDeferred->reason)->toBe(DeferralReason::NoRoute)
        ->and($outDeferred->retryAt->value->getTimestamp())->toBeGreaterThanOrEqual($cooldownUntil->getTimestamp() - 2);
    $finalizer->finish($lease2, $outDeferred);

    // 3. Target recovers -> fallback resolves and persists real screening target (gpt-6-luna) and executes screening!
    $target->update(['availability' => 'ready', 'cooldown_until' => null]);
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('luna-cooldown-fallback', 'USD', 1, null, 'test', 'cooldown fallback');
    $finance->openPeriod('luna-cooldown-fallback', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');
    $oaiOrigin = CanonicalOrigin::fromUrl('https://api.openai.com');
    $openai->update(['base_url' => $oaiOrigin->value()]);
    app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
        new ProviderKey('openai'),
        [new SourceTargetDefinition('provider:openai:generate', 'provider', $oaiOrigin, [TransportFixtures::profile(['total_seconds' => 4])], new OriginBudgetPolicy(600, 1, 2))],
    ));

    $nonEstimateJson = json_encode([
        'document_type' => 'tech_spec',
        'confidence' => 0.92,
        'summary' => 'Пояснительная записка к проекту',
        'estimate_cardinality' => 'none',
        'tags' => ['ПЗ'],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'small',
        ],
        'is_estimate_candidate' => false,
        'detected_signals' => ['explanatory_note'],
        'estimate_subtype' => null,
        'estimate_form_variant' => null,
        'tax_regime' => null,
        'recommended_track' => 'non_estimate',
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);

    $openAiBody = json_encode([
        'id' => 'resp_fallback_1',
        'status' => 'completed',
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'total_tokens' => 150],
        'output' => [[
            'type' => 'message',
            'content' => [['type' => 'output_text', 'text' => $nonEstimateJson]],
        ]],
    ], JSON_THROW_ON_ERROR);

    app()->bind(AnalysisProviderSendGate::class, static function () use ($openAiBody): ProviderSendGate {
        return new class($openAiBody) implements ProviderSendGate
        {
            public function __construct(private string $body) {}

            public function claimSend(AuthorizedProviderOperation $operation, ProviderWireRequest $wireRequest): SendClaimResult
            {
                DB::transaction(fn () => app(RequestRepository::class)->claimFinancialLocked($operation, $wireRequest->fingerprint));
                app(RequestLedger::class)->capture(
                    app(RequestRepository::class)->get($operation->physicalCallId),
                    200,
                    $this->body,
                    ['Content-Type' => ['application/json']],
                );

                return new SendClaimResult(null, ProviderSendDenial::Network);
            }

            public function recordTransportOutcome(string $physicalCallId, ProviderTransportOutcome $outcome): void {}
        };
    });

    $lease3 = FinalizeFixtures::rerun($work);
    $outPartial = $handler->execute($input, $contexts->open($lease3));
    expect($outPartial)->toBeInstanceOf(StagePartial::class)
        ->and($outPartial->checkpoint->deterministicNative)->toBeFalse()
        ->and(app(AnalysisRequestRepository::class)->effectiveContext($run, $work)->model)->toBe('gpt-6-luna');
    $finalizer->finish($lease3, $outPartial);

    $lease4 = FinalizeFixtures::running($work);
    $finish = $finalizer->finish($lease4, $handler->execute($input, $contexts->open($lease4)));
    expect($finish->state?->value)->toBe('succeeded')
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('screening_disposition'))->toBe('retain');
});

test('inline_pdf_memory_limit дробит диапазон в DiscoveryStep при span > 1 даже при minSpan >= span', function (): void {
    $llm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    $contexts = app(ExecutionContextFactory::class);

    [$pageWork, $pageLease, $pageRun, $period] = PageRuntimeFixtures::work(
        $llm,
        coverageStrategy: new CoverageStrategy(2, 0, minSpan: 2),
        analyzerVersion: AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER,
    );
    $finalizer = app(WorkFinalizer::class);
    registerFixtureProviderTarget($pageRun->recipe->llm, $period);
    PageRuntimeFixtures::capture($pageLease, $pageRun, $period, ScreeningRuntimeFixtures::raw());
    $finalizer->finish($pageLease, app(ScreeningHandler::class)->execute(
        new ScreeningInput($pageRun->documentVersionId, $pageRun->representationHash, $pageRun->recipe->hash),
        $contexts->open($pageLease),
    ));
    $pageLease = FinalizeFixtures::running($pageWork);

    app()->bind(AnalysisProviderSendGate::class, static fn () => throw new OperationDenied('inline_pdf_memory_limit'));
    $discSplit = app(DiscoveryStep::class)->execute($pageRun, $pageLease->checkpoint->stageProgress, $contexts->open($pageLease));
    expect($discSplit)->toBeInstanceOf(StagePartial::class)
        ->and($discSplit->checkpoint->discovery?->pending)->toEqual([new PageRange(0, 1), new PageRange(1, 2), new PageRange(2, 4)]);
});

test('inline_pdf_memory_limit блокирует DocumentQuality в DiscoveryStep на 1 странице', function (): void {
    $llm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    $contexts = app(ExecutionContextFactory::class);

    [$singleWork, $singleLease, $singleRun, $singlePeriod] = PageRuntimeFixtures::work(
        $llm,
        coverageStrategy: new CoverageStrategy(1, 0),
        analyzerVersion: AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER,
    );
    $finalizer = app(WorkFinalizer::class);
    registerFixtureProviderTarget($singleRun->recipe->llm, $singlePeriod);
    PageRuntimeFixtures::capture($singleLease, $singleRun, $singlePeriod, ScreeningRuntimeFixtures::raw());
    $finalizer->finish($singleLease, app(ScreeningHandler::class)->execute(
        new ScreeningInput($singleRun->documentVersionId, $singleRun->representationHash, $singleRun->recipe->hash),
        $contexts->open($singleLease),
    ));
    $singleLease = FinalizeFixtures::running($singleWork);

    app()->bind(AnalysisProviderSendGate::class, static fn () => throw new OperationDenied('inline_pdf_memory_limit'));
    $discBlocked = app(DiscoveryStep::class)->execute($singleRun, $singleLease->checkpoint->stageProgress, $contexts->open($singleLease));
    expect($discBlocked)->toBeInstanceOf(StageBlocked::class)
        ->and($discBlocked->reason)->toBe(BlockedReason::DocumentQuality);
});

test('inline_pdf_memory_limit дробит диапазон в ExtractionHandler при span > 1 и блокирует DocumentQuality на 1 странице', function (int $end, bool $expectsSplit): void {
    $llm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    $contexts = app(ExecutionContextFactory::class);
    $base = AiFixtures::recipe($llm);
    $recipe = new AnalysisRecipe(
        $base->preparationHash,
        $base->analyzerVersion,
        $base->tasks,
        $base->llm,
        new CoverageStrategy(2, 0, minSpan: 2),
        $base->currency,
        $base->locale,
        $base->screening,
        $base->arithmetic,
    );

    [, $extLease, $extWindow, $period] = ExtractionRuntimeFixtures::work(range: new RowRange(0, $end), recipe: $recipe);
    registerFixtureProviderTarget($extWindow->run->recipe->llm, $period);
    app()->bind(AnalysisProviderSendGate::class, static fn () => throw new OperationDenied('inline_pdf_memory_limit'));

    $outcome = app(ExtractionHandler::class)->execute(
        new ExtractionWindowInput($extWindow->run->id, $extWindow->windowKey, $extWindow->run->recipe->hash),
        $contexts->open($extLease),
    );
    if ($expectsSplit) {
        expect($outcome)->toBeInstanceOf(StagePartial::class)
            ->and($outcome->checkpoint->checkpoint?->pending)->toEqual([new RowRange(0, 1), new RowRange(1, 2)]);
    } else {
        expect($outcome)->toBeInstanceOf(StageBlocked::class)
            ->and($outcome->reason)->toBe(BlockedReason::DocumentQuality);
    }
})->with([
    'span=2 (minSpan=2) -> split' => [2, true],
    'span=1 -> blocked DocumentQuality' => [1, false],
]);
