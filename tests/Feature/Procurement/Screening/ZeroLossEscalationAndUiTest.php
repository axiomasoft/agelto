<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\RetentionMode;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ListAnalyses;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ViewAnalysis;
use App\Filament\Resources\Procurement\Documents\Pages\ListDocuments;
use App\Filament\Resources\Procurement\Estimates\Pages\ListEstimates;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Screening\ScreeningHandler;
use App\Services\Procurement\Screening\ScreeningPolicy;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Contracts\Transport\ProviderSendGate;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

use function Pest\Laravel\actingAs;

function screeningOutputV2Sample(array $overrides = []): ScreeningOutputV2
{
    return ScreeningOutputV2::validateAndCreate([
        'document_type' => 'estimate',
        'confidence' => 0.90,
        'summary' => 'Документ закупки',
        'estimate_cardinality' => 'single',
        'tags' => [],
        'complexity_tier' => 'medium',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'medium',
        ],
        'is_estimate_candidate' => false,
        'detected_signals' => [],
        'estimate_subtype' => null,
        'estimate_form_variant' => null,
        'tax_regime' => null,
        'recommended_track' => 'track_3_llm',
        'classification_note' => null,
        ...$overrides,
    ]);
}

function registerSecondScreeningTarget(string $modelKey = 'gpt-6.1-terra'): void
{
    $origin = CanonicalOrigin::fromUrl('https://api.openai.com');
    $openai = Provider::query()->updateOrCreate(
        ['code' => 'openai'],
        [
            'driver' => 'openai',
            'transport_kind' => 'direct_api',
            'base_url' => $origin->value(),
            'is_active' => true,
            'connection_config' => [],
        ],
    );
    $account = LlmAccount::query()->updateOrCreate(
        ['label' => 'screening-second-opinion'],
        [
            'provider_id' => $openai->id,
            'execution_via' => 'direct_api',
            'credential_key' => 'openai_key',
            'budget_account_id' => 'screening-second-opinion',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'status' => 'active',
            'is_available_remote' => true,
            'locally_enabled' => true,
            'credit_deposited_micros' => 50_000_000,
        ],
    );
    config(['llm.credentials.openai_key' => 'sk-test-second-opinion']);
    $model = LlmModel::query()->updateOrCreate(
        ['model_key' => $modelKey],
        [
            'vendor' => 'openai',
            'display_name' => 'GPT 6.1 Terra',
            'complexity_tier' => 'high',
            'context_window_tokens' => 400_000,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => ['low', 'medium', 'high'],
            'default_effort' => 'medium',
            'capabilities' => ['schema_mode' => 'json_schema', 'supports_attachments' => true],
            'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1_000_000, 'output_per_1m' => 8_000_000],
            'is_active' => true,
            'sort_order' => 20,
        ],
    );
    ExecutionTarget::query()->updateOrCreate(
        ['account_id' => $account->id, 'model_id' => $model->id],
        [
            'remote_model_id' => $modelKey,
            'quota_group' => 'openai_default',
            'allowed_efforts' => ['low', 'medium', 'high'],
            'default_effort' => 'medium',
            'availability' => 'ready',
            'priority' => 1,
            'is_available_remote' => true,
            'locally_enabled' => true,
        ],
    );
    $policy = LlmRoutingPolicy::query()->updateOrCreate(
        ['scope_key' => 'any', 'purpose' => TaskPurpose::Screening->value, 'complexity_tier' => 'high', 'priority' => 0],
        [
            'model_id' => $model->id,
            'preferred_execution_via' => 'direct_api',
            'pinned_account_id' => null,
            'input_mode' => 'windowed_structured',
            'service_tier' => 'standard',
            'effort' => 'medium',
            'max_output_tokens' => 4096,
            'criteria' => ['requires_raw_pdf_vision' => false],
            'criteria_schema_version' => 1,
            'is_active' => true,
        ],
    );
    LlmRoutingPolicy::query()->updateOrCreate(
        ['scope_key' => 'any', 'purpose' => 'extraction', 'complexity_tier' => 'any', 'priority' => 0],
        [
            'model_id' => $model->id,
            'preferred_execution_via' => 'direct_api',
            'pinned_account_id' => null,
            'input_mode' => 'windowed_structured',
            'service_tier' => 'standard',
            'effort' => 'medium',
            'max_output_tokens' => 16384,
            'criteria' => ['requires_raw_pdf_vision' => false],
            'criteria_schema_version' => 1,
            'is_active' => true,
        ],
    );
    app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
        new ProviderKey('openai'),
        [new SourceTargetDefinition('provider:openai:generate', 'provider', $origin, [TransportFixtures::profile(['total_seconds' => 4])], new OriginBudgetPolicy(600, 1, 2))],
    ));
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('screening-second-opinion', 'USD', 1, null, 'fixture', 'second opinion');
    $finance->openPeriod('screening-second-opinion', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '100');
}

function bindOpenAiScreeningResponse(string $rawScreeningJson): void
{
    $openAiBody = json_encode([
        'id' => 'resp_second_opinion',
        'status' => 'completed',
        'usage' => ['input_tokens' => 120, 'output_tokens' => 60, 'total_tokens' => 180],
        'output' => [[
            'type' => 'message',
            'content' => [['type' => 'output_text', 'text' => $rawScreeningJson]],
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
}

test('ScreeningPolicy никогда молча не выбрасывает низкую уверенность или unknown-кандидата в Ignore', function (): void {
    $policy = new ScreeningPolicy;
    $snapshot = new ScreeningPolicySnapshot(confidenceHigh: 0.70, confidenceLow: 0.40);

    // 1. Низкая уверенность на tech_spec / contract_draft -> Review (а НЕ Ignore).
    $lowConfTechSpec = screeningOutputV2Sample([
        'document_type' => 'tech_spec',
        'confidence' => 0.25,
        'estimate_cardinality' => 'none',
        'recommended_track' => 'non_estimate',
        'is_estimate_candidate' => false,
    ]);
    $lowDecision = $policy->decide($lowConfTechSpec, $snapshot);
    expect($lowDecision->disposition)->toBe(ScreeningDisposition::Review)
        ->and($lowDecision->reason)->toBe(ScreeningDecisionReason::LowConfidence)
        ->and($policy->requiresSecondOpinion($lowConfTechSpec, $snapshot))->toBeTrue();

    // 2. Unknown с признаком is_estimate_candidate = true при высокой confidence -> Review + second opinion.
    $unknownCandidate = screeningOutputV2Sample([
        'document_type' => 'unknown',
        'confidence' => 0.90,
        'estimate_cardinality' => 'unknown',
        'is_estimate_candidate' => true,
        'recommended_track' => 'non_estimate',
    ]);
    $candidateDecision = $policy->decide($unknownCandidate, $snapshot);
    expect($candidateDecision->disposition)->toBe(ScreeningDisposition::Review)
        ->and($candidateDecision->reason)->toBe(ScreeningDecisionReason::BorderlineConfidence)
        ->and($policy->requiresSecondOpinion($unknownCandidate, $snapshot))->toBeTrue();

    // 3. Unknown без признаков кандидата и высокой confidence остаётся Ignore без second opinion.
    $clearUnknown = screeningOutputV2Sample([
        'document_type' => 'unknown',
        'confidence' => 0.92,
        'estimate_cardinality' => 'none',
        'is_estimate_candidate' => false,
        'recommended_track' => 'non_estimate',
    ]);
    $ignoreDecision = $policy->decide($clearUnknown, $snapshot);
    expect($ignoreDecision->disposition)->toBe(ScreeningDisposition::Ignore)
        ->and($ignoreDecision->reason)->toBe(ScreeningDecisionReason::UnknownType)
        ->and($policy->requiresSecondOpinion($clearUnknown, $snapshot))->toBeFalse();
});

test('EstimateArithmeticVerifier и ReaskPolicy не пропускают нечитаемые строки как Valid и не тратят платный reask', function (): void {
    $estimate = [
        'ordinal' => 1,
        'estimate_number' => 'ЛСР-1',
        'currency' => 'RUB',
        'source_sheet_name' => 'Лист1',
        'source_row_start' => 1,
        'source_row_end' => 2,
        'source_page_start' => null,
        'source_page_end' => null,
        'total_amount' => '200.00',
        'passport' => [
            'estimate_type' => 'local_estimate',
            'tax_regime' => 'vat_exempt_no_compensation',
            'unit_scale_rub' => 1,
        ],
        'rows' => [
            [
                'row_index' => 1,
                'row_type' => 'item',
                'name' => 'Монтаж кабеля',
                'unit' => 'шт',
                'quantity' => '2',
                'is_deductible' => false,
                'unit_price_curr' => '100.00',
                'total_price_curr' => '200.00',
                'quality' => ['reason' => 'unreadable', 'fields' => ['quantity', 'unit_price_curr']],
                'source_location' => 'Лист1!A2',
                'resources' => [],
                'modifiers' => [],
            ],
        ],
        'totals' => [
            [
                'node_id' => 't1',
                'parent_id' => null,
                'label' => 'Всего по смете',
                'value' => '200.00',
                'kind' => TotalKind::GrandTotal->value,
                'source_location' => 'Лист1!F10',
            ],
        ],
    ];

    $verifiable = VerifiableEstimate::fromAttached($estimate);
    $result = (new EstimateArithmeticVerifier)->verify($verifiable);
    expect($result->status)->toBe(EstimateValidationStatus::Suspicious)
        ->and($result->hasCode('model_unreadable_fields'))->toBeTrue()
        ->and($result->rowReasons[1] ?? [])->not->toBeEmpty();

    $reask = (new ReaskPolicy)->decide($result, new ReaskBudgetContext(
        reaskCount: 0,
        primaryCostUsd: '0.50',
        reaskEstimatedCostUsd: '0.10',
        analysisTrack: 'track_3_llm',
    ));
    expect($reask->shouldReask)->toBeFalse()
        ->and($reask->reason)->toBe('only_non_reaskable_diagnostics');
});

test('ScreeningHandler вызывает второе мнение при пограничном скрининге и не теряет документ без альтернативной модели', function (string $scenario): void {
    [$work, $lease, $window, $period] = ScreeningRuntimeFixtures::work();
    $input = new ScreeningInput($window->run->documentVersionId, $window->run->representationHash, $window->run->recipe->hash);
    $open = app(ExecutionContextFactory::class)->open(...);
    $finish = app(WorkFinalizer::class)->finish(...);
    $handler = app(ScreeningHandler::class);

    $borderlinePrimary = json_encode([
        'document_type' => 'unknown',
        'confidence' => 0.55,
        'summary' => 'Приложение с таблицей работ и расценками',
        'estimate_cardinality' => 'unknown',
        'tags' => ['таблица'],
        'complexity_tier' => 'medium',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'medium',
        ],
        'is_estimate_candidate' => true,
        'detected_signals' => ['расценка'],
        'estimate_subtype' => null,
        'estimate_form_variant' => null,
        'tax_regime' => null,
        'recommended_track' => 'non_estimate',
        'classification_note' => 'Нечёткий скан таблицы',
    ], JSON_THROW_ON_ERROR);

    ScreeningRuntimeFixtures::capture($lease, $window, $period, $borderlinePrimary);

    if ($scenario === 'no_alt') {
        $currentLease = $lease;
        $final = null;
        for ($tick = 0; $tick < 4; $tick++) {
            $outcome = $handler->execute($input, $open($currentLease));
            $final = $finish($currentLease, $outcome);
            if ($final->state?->value === 'succeeded') {
                break;
            }
            $currentLease = FinalizeFixtures::running($work);
        }
        expect($final?->state?->value)->toBe('succeeded')
            ->and(DB::table('llm_provider_calls')->count())->toBe(1)
            ->and(DB::table('prc_analysis_runs')->where('id', $window->run->id->value)->soleValue('screening_disposition'))->toBe('review');

        $analysis = DB::table('prc_ai_analyses')->where('analysis_run_id', $window->run->id->value)->sole();
        $result = json_decode($analysis->result, true, flags: JSON_THROW_ON_ERROR);
        expect($result['needs_review'] ?? null)->toBeTrue()
            ->and($result['branch_reason'] ?? null)->toBe('second_opinion_unavailable');

        $retentionPayload = json_encode([[
            'id' => (string) $analysis->id,
            'current' => true,
            'active' => true,
            'schema' => 2,
            'type' => 'unknown',
            'disposition' => 'review',
            'source' => ['document_type' => 'unknown', 'estimate_cardinality' => 'unknown', 'is_estimate_candidate' => true],
            'projection' => $result,
        ]], JSON_THROW_ON_ERROR);
        expect((new BlobRetentionPolicy(RetentionMode::AfterProcessing))->confirmedNonEstimate('Документ.pdf', $retentionPayload))->toBeFalse();

        return;
    }

    registerSecondScreeningTarget();
    $secondRaw = $scenario === 'confirm_estimate'
        ? ScreeningRuntimeFixtures::raw()
        : json_encode([
            'document_type' => 'contract_draft',
            'confidence' => 0.88,
            'summary' => 'Проект договора подряда',
            'estimate_cardinality' => 'none',
            'tags' => ['договор'],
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
            'detected_signals' => [],
            'estimate_subtype' => null,
            'estimate_form_variant' => null,
            'tax_regime' => null,
            'recommended_track' => 'non_estimate',
            'classification_note' => null,
        ], JSON_THROW_ON_ERROR);

    bindOpenAiScreeningResponse($secondRaw);

    $currentLease = $lease;
    $final = null;
    for ($tick = 0; $tick < 5; $tick++) {
        $outcome = $handler->execute($input, $open($currentLease));
        $final = $finish($currentLease, $outcome);
        if ($final->state?->value === 'succeeded') {
            break;
        }
        expect($final->state?->value)->toBe('ready', 'Unexpected screening work state at tick '.$tick.': '.(string) DB::table('prc_process_work')->where('id', $work->value->value)->value('reason_code').' outcome='.$outcome::class);
        $currentLease = FinalizeFixtures::running($work);
    }

    expect($final?->state?->value)->toBe('succeeded')
        ->and(DB::table('llm_provider_calls')->count())->toBe(2);

    $analysis = DB::table('prc_ai_analyses')->where('analysis_run_id', $window->run->id->value)->where('step', 'screening')->sole();
    $result = json_decode($analysis->result, true, flags: JSON_THROW_ON_ERROR);
    if ($scenario === 'confirm_estimate') {
        expect(DB::table('prc_analysis_runs')->where('id', $window->run->id->value)->soleValue('screening_disposition'))->toBe('extract')
            ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBe(1)
            ->and($result['second_opinion']['status'] ?? null)->toBe('confirmed_estimate')
            ->and($result['second_opinion']['second_model'] ?? null)->toBe('gpt-6.1-terra');
    } else {
        expect(DB::table('prc_analysis_runs')->where('id', $window->run->id->value)->soleValue('screening_disposition'))->toBe('review')
            ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBe(0)
            ->and($result['needs_review'] ?? null)->toBeTrue()
            ->and($result['branch_reason'] ?? null)->toBe('second_opinion_conflict')
            ->and($result['second_opinion']['agreed'] ?? null)->toBeFalse();
    }
})->with([
    'без альтернативной модели' => 'no_alt',
    'вторая модель подтверждает смету' => 'confirm_estimate',
    'конфликт моделей помечается needs_review' => 'conflict',
]);

test('админка явно выделяет сомнительные документы, анализы и сметы как «Требует проверки» и фильтрует их', function (): void {
    $user = User::factory()->create();
    $user->assignRole(AnalystRole::class);
    actingAs($user);

    $platform = Platform::factory()->create(['is_public' => true]);
    $registry = Registry::factory()->for($platform)->create();
    $procurement = Procurement::factory()->for($registry)->create(['platform_id' => $platform->id]);

    $reviewRep = DocumentRepresentation::factory()->create([
        'preparation_recipe_hash' => AiFixtures::recipe()->preparationHash->hex,
        'kind' => RepresentationKind::Text,
        'mime' => 'text/plain',
        'coverage_manifest' => '{"unit":"page","source_units":1,"covered":[[0,1]],"missing":[],"complete":true}',
    ]);
    $reviewVer = $reviewRep->version;
    $reviewDoc = $reviewVer->document;
    $reviewDoc->update([
        'platform_id' => $platform->id,
        'procurement_id' => $procurement->id,
        'title' => 'Сомнительное приложение.pdf',
        'current_version_id' => $reviewVer->id,
    ]);
    $reviewRecipe = AiFixtures::recipe();
    $reviewSnap = new AnalysisRunSnapshot(
        LedgerFixtures::uuid(),
        $reviewVer->id,
        $reviewRep->id,
        new ContentHash($reviewRep->content_hash),
        $reviewRecipe,
        1,
        $reviewDoc->head_generation,
        $reviewVer->analysis_generation + 1,
        'ui test review',
    );
    app(AnalysisRepository::class)->startPreparedRunLocked(documentId: $reviewDoc->id, run: $reviewSnap);
    DB::table('prc_analysis_runs')->where('id', $reviewSnap->id->value)->update([
        'screening_result' => json_encode(['document_type' => 'unknown', 'confidence' => 0.45, 'summary' => 'Неясная таблица', 'estimate_cardinality' => 'unknown', 'tags' => []], JSON_THROW_ON_ERROR),
        'screening_result_schema_version' => 2,
        'screening_disposition' => ScreeningDisposition::Review->value,
        'publication_status' => 'unpublished',
    ]);
    $reviewRun = AnalysisRun::query()->findOrFail($reviewSnap->id->value);
    $reviewVer->update(['current_analysis_run_id' => $reviewRun->id]);

    $reviewAnalysis = Analysis::factory()->create([
        'document_version_id' => $reviewVer->id,
        'analysis_run_id' => $reviewRun->id,
        'step' => AnalysisStep::Screening,
        'document_type' => AiDocumentType::Unknown->value,
        'result' => [
            'schema_version' => 2,
            'screening' => [
                'confidence' => 0.45,
                'summary' => 'Неясная таблица',
                'estimate_cardinality' => EstimateCardinality::Unknown->value,
                'tags' => [],
                'classification_note' => null,
                'page_count_estimate' => 3,
            ],
            'decision' => [
                'disposition' => ScreeningDisposition::Review->value,
                'reason' => ScreeningDecisionReason::BorderlineConfidence->value,
                'extraction_dispatched' => false,
            ],
            'needs_review' => true,
            'branch_reason' => 'second_opinion_unavailable',
            'second_opinion' => ['status' => 'unavailable', 'reason' => 'no_alternative_target'],
        ],
    ]);

    $cleanRep = DocumentRepresentation::factory()->create([
        'preparation_recipe_hash' => $reviewRecipe->preparationHash->hex,
        'kind' => RepresentationKind::Text,
        'mime' => 'text/plain',
        'coverage_manifest' => '{"unit":"page","source_units":1,"covered":[[0,1]],"missing":[],"complete":true}',
    ]);
    $cleanVer = $cleanRep->version;
    $cleanDoc = $cleanVer->document;
    $cleanDoc->update([
        'platform_id' => $platform->id,
        'procurement_id' => $procurement->id,
        'title' => 'Чистый протокол.pdf',
        'current_version_id' => $cleanVer->id,
    ]);
    $cleanSnap = new AnalysisRunSnapshot(
        LedgerFixtures::uuid(),
        $cleanVer->id,
        $cleanRep->id,
        new ContentHash($cleanRep->content_hash),
        $reviewRecipe,
        1,
        $cleanDoc->head_generation,
        $cleanVer->analysis_generation + 1,
        'ui test clean',
    );
    app(AnalysisRepository::class)->startPreparedRunLocked(documentId: $cleanDoc->id, run: $cleanSnap);
    DB::table('prc_analysis_runs')->where('id', $cleanSnap->id->value)->update([
        'screening_result' => json_encode(['document_type' => 'protocol', 'confidence' => 0.96, 'summary' => 'Протокол комиссии', 'estimate_cardinality' => 'none', 'tags' => []], JSON_THROW_ON_ERROR),
        'screening_result_schema_version' => 2,
        'screening_disposition' => ScreeningDisposition::Ignore->value,
        'publication_status' => 'unpublished',
    ]);
    $cleanRun = AnalysisRun::query()->findOrFail($cleanSnap->id->value);
    $cleanVer->update(['current_analysis_run_id' => $cleanRun->id]);

    $cleanAnalysis = Analysis::factory()->create([
        'document_version_id' => $cleanVer->id,
        'analysis_run_id' => $cleanRun->id,
        'step' => AnalysisStep::Screening,
        'document_type' => AiDocumentType::Protocol->value,
        'result' => [
            'schema_version' => 2,
            'screening' => [
                'confidence' => 0.96,
                'summary' => 'Протокол комиссии',
                'estimate_cardinality' => EstimateCardinality::None->value,
                'tags' => [],
                'classification_note' => null,
                'page_count_estimate' => 1,
            ],
            'decision' => [
                'disposition' => ScreeningDisposition::Ignore->value,
                'reason' => ScreeningDecisionReason::IgnoreRule->value,
                'extraction_dispatched' => false,
            ],
        ],
    ]);

    $estNeedsReview = Estimate::factory()->create([
        'document_version_id' => $reviewVer->id,
        'procurement_id' => $procurement->id,
        'platform_id' => $platform->id,
        'analysis_id' => $reviewAnalysis->id,
        'validation_status' => EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
        'validation_notes' => ['needs_review' => true, 'branch_reason' => 'second_opinion_unavailable'],
        'verified_at' => null,
    ]);
    $estClean = Estimate::factory()->create([
        'document_version_id' => $cleanVer->id,
        'procurement_id' => $procurement->id,
        'platform_id' => $platform->id,
        'analysis_id' => $cleanAnalysis->id,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'validation_notes' => null,
        'verified_at' => null,
    ]);

    expect((bool) app(AnalysisRunReadRepository::class)->withFailureTelemetry(AnalysisRun::query())->findOrFail($reviewRun->id)->getAttribute('needs_operator_review'))->toBeTrue()
        ->and((bool) app(AnalysisRunReadRepository::class)->withFailureTelemetry(AnalysisRun::query())->findOrFail($cleanRun->id)->getAttribute('needs_operator_review'))->toBeFalse();

    Livewire::test(ListDocuments::class)
        ->assertTableColumnStateSet('processing_result', 'Требует проверки', record: $reviewDoc)
        ->assertTableColumnStateSet('processing_result', 'Обработан', record: $cleanDoc)
        ->filterTable('needs_review', ['isActive' => true])
        ->assertCanSeeTableRecords([$reviewDoc])
        ->assertCanNotSeeTableRecords([$cleanDoc]);

    Livewire::test(ListAnalyses::class)
        ->assertTableColumnStateSet('needs_operator_review', 'Требует проверки', record: $reviewAnalysis)
        ->filterTable('needs_review', ['isActive' => true])
        ->assertCanSeeTableRecords([$reviewAnalysis])
        ->assertCanNotSeeTableRecords([$cleanAnalysis]);

    Livewire::test(ViewAnalysis::class, ['record' => $reviewAnalysis->id])
        ->assertSuccessful()
        ->assertSee('Контроль уверенности и сверка')
        ->assertSee('Требует проверки оператором')
        ->assertSee('Нет доступной альтернативной модели для сверки');

    Livewire::test(ListEstimates::class)
        ->filterTable('needs_review', ['isActive' => true])
        ->assertCanSeeTableRecords([$estNeedsReview])
        ->assertCanNotSeeTableRecords([$estClean]);
});
