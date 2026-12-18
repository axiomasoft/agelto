<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Screening\ScreeningComplexitySignals;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use App\Enums\Procurement\Ai\FixtureClass;
use App\Enums\Procurement\Ai\GoldSource;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\ListParsingDictionaries;
use App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Pages\ViewParsingDictionary;
use App\Guards\Admin\Permissions\Llm\PromptPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Jobs\Procurement\Analyzers\Estimate\EvalRunJob;
use App\Models\Llm\ParsingDictionary;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalResult;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Ai\PromptSuggestion;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Platform\Platform;
use App\Models\User;
use App\Repositories\Procurement\Ai\DatasetExampleReadRepository;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateToContractMapper;
use App\Services\Procurement\Analyzers\Estimate\Eval\DatasetExporter;
use App\Services\Procurement\Analyzers\Estimate\Eval\DatasetInputBuilder;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalMetrics;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalPredictionGateway;
use App\Services\Procurement\Analyzers\Estimate\Eval\GoldenEvalGateService;
use App\Services\Procurement\Analyzers\Estimate\Eval\LocalEstimateSourcePreparer;
use App\Services\Procurement\Fixture\WorkingCopyProvisioner;
use App\Services\Procurement\Gold\GoldCorpusBuilder;
use App\Services\Procurement\Tuning\PromptCritic;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Errors\OperationDenied;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\EditLlmRoutingPolicy;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\ListLlmRoutingPolicies;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\ViewLlmRoutingPolicy;
use ControLlm\Filament\Resources\Prompts\Pages\EditPrompt;
use ControLlm\Filament\Resources\Prompts\Pages\ListPrompts;
use ControLlm\Filament\Resources\Prompts\Pages\ViewPrompt;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Prompt;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Database\Factories\Llm\PromptFactory;
use Database\Seeders\LlmCatalogSeeder;
use Database\Seeders\PromptSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    StoredDocumentFixtures::reset();
    Platform::query()->firstOrCreate(['code' => Platform::TRAINING_CODE], Platform::factory()->training()->raw());
    config(['ai.fixtures.splits_path' => storage_path('framework/testing/p63-splits-'.Str::uuid().'.json')]);
});

afterEach(function (): void {
    $splitsPath = (string) config('ai.fixtures.splits_path');
    if ($splitsPath !== '' && is_file($splitsPath)) {
        File::delete($splitsPath);
    }
});

function seedLiveEvalCatalog(): array
{
    (new LlmCatalogSeeder)->run();
    app(PromptSeeder::class)->run();

    $provider = Provider::query()->where('driver', 'gemini')->firstOrFail();
    $model = LlmModel::query()->where('is_active', true)->where('vendor', 'gemini')->firstOrFail();
    app(FinancialReservationRepository::class)->configureAccount('p63-eval-budget', 'USD', 1, null, 'fixture', 'Изолированный эталонный прогон');

    $account = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'p63-eval-account',
        'budget_account_id' => 'p63-eval-budget',
        'credential_key' => 'gemini',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'credit_deposited_micros' => 50_000_000,
        'status' => 'active',
        'locally_enabled' => true,
        'is_available_remote' => true,
    ]);

    $target = ExecutionTarget::query()->create([
        'account_id' => $account->id,
        'model_id' => $model->id,
        'remote_model_id' => $model->model_key,
        'quota_group' => 'gemini_default',
        'availability' => 'ready',
        'is_available_remote' => true,
        'locally_enabled' => true,
        'priority' => 1,
    ]);

    $policy = LlmRoutingPolicy::query()->create([
        'scope_key' => AiDocumentType::Estimate->value,
        'purpose' => TaskPurpose::Rows->value,
        'complexity_tier' => ComplexityTier::Any->value,
        'priority' => 1,
        'model_id' => $model->id,
        'input_mode' => 'text',
        'service_tier' => 'standard',
        'is_active' => true,
    ]);

    return [$provider, $model, $account, $target, $policy];
}

function seedGoldenExample(
    string $code,
    string $textContent,
    array $goldEstimates,
    string $task = 'extraction',
    ?DocumentVersion $reuseVersion = null,
): DatasetExample {
    $fixture = Fixture::factory()->create([
        'code' => $code,
        'source_format' => 'xlsx',
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => 'KS2',
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => GoldSource::Deterministic->value,
        ],
    ]);

    $version = $reuseVersion ?? DocumentVersion::factory()->create([
        'filename' => "{$code}.xlsx",
        'content_hash' => hash('sha256', $code.':'.$textContent),
    ]);

    if ($reuseVersion === null) {
        $path = "documents/eval/{$version->id}.txt";
        Storage::disk('s3')->put($path, $textContent);
        DocumentRepresentation::factory()->create([
            'document_version_id' => $version->id,
            'kind' => RepresentationKind::Text,
            'storage_path' => $path,
            'disk' => 's3',
            'content_hash' => hash('sha256', $textContent),
            'size_bytes' => strlen($textContent),
            'mime' => 'text/plain',
        ]);
    }

    return DatasetExample::factory()->create([
        'document_version_id' => $version->id,
        'fixture_id' => $fixture->id,
        'task' => $task,
        'source' => GoldSource::Deterministic->value,
        'gold' => ['estimates' => $goldEstimates],
    ]);
}

function sampleGoldEstimatePayload(string $name, string $totalAmount = '1220.00', string $taxRegime = 'osno_vat_22'): array
{
    return [[
        'ordinal' => 1,
        'estimate_number' => 'ЛСР-1',
        'total_amount' => $totalAmount,
        'passport' => [
            'type' => 'local_estimate',
            'tax_regime' => $taxRegime,
        ],
        'totals' => [
            'footer' => [
                ['label' => 'Всего с НДС', 'kind' => 'grand_total', 'value' => $totalAmount],
            ],
        ],
        'rows' => [[
            'row_index' => 1,
            'row_type' => 'item',
            'name' => $name,
            'code' => 'ФЕР01-01-001-01',
            'unit' => 'м3',
            'quantity' => '10',
            'unit_price_curr' => '100.00',
            'total_price_curr' => '1000.00',
        ]],
    ]];
}

function bindFakeEvalGateway(Closure $extractionResolver): void
{
    app()->bind(EvalPredictionGateway::class, static fn (): EvalPredictionGateway => new class($extractionResolver) implements EvalPredictionGateway
    {
        public int $calls = 0;

        public function __construct(private readonly Closure $extractionResolver) {}

        public function predictExtraction(
            EvalRun $evalRun,
            DatasetExample $example,
            ResolvedExecutionTarget $target,
            ComposedPrompt $prompt,
            string $inputText,
        ): array {
            $this->calls++;

            return ($this->extractionResolver)($evalRun, $example, $target, $prompt, $inputText);
        }

        public function predictScreening(
            EvalRun $evalRun,
            DatasetExample $example,
            ResolvedExecutionTarget $target,
            ComposedPrompt $prompt,
            string $inputText,
        ): array {
            $this->calls++;

            return [
                'result' => new ScreeningResult(
                    document_type: AiDocumentType::Estimate,
                    confidence: 0.99,
                    summary: 'Смета',
                    estimate_cardinality: EstimateCardinality::Single,
                    tags: ['lsr'],
                    complexity_tier: ScreeningComplexityTier::Low,
                    complexity_signals: new ScreeningComplexitySignals(
                        has_two_level_pricing: false,
                        has_multi_row_headers: false,
                        has_multiple_estimates: false,
                        ocr_degraded: false,
                        requires_raw_pdf_vision: false,
                        estimated_positions_bucket: EstimatedPositionsBucket::Small,
                    ),
                ),
                'cost_micros' => 150,
                'prompt_tokens' => 100,
                'completion_tokens' => 25,
                'latency_ms' => 45,
            ];
        }
    });
}

test('GoldenEvalGateService выполняет live eval через SmartTargetResolver, считает BCMath-метрики и проходит gate', function (): void {
    Storage::fake('s3');
    seedLiveEvalCatalog();

    $tune = seedGoldenExample('EST-TUNE-001', 'Смета Tune', sampleGoldEstimatePayload('Разработка грунта', '1220.00', 'osno_vat_22'));
    $holdout = seedGoldenExample('EST-HOLD-001', 'Смета Holdout', sampleGoldEstimatePayload('Устройство бетона', '2440.00', 'usn_vat_5'));

    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-001'],
        'tune' => ['EST-TUNE-001'],
    ], JSON_THROW_ON_ERROR));

    bindFakeEvalGateway(static function (EvalRun $run, DatasetExample $example): array {
        $gold = $example->gold->get('estimates');

        return [
            'estimates' => $gold,
            'cost_micros' => 500,
            'prompt_tokens' => 200,
            'completion_tokens' => 80,
            'latency_ms' => 120,
        ];
    });

    $result = app(GoldenEvalGateService::class)->run(task: 'extraction', split: 'all');

    expect($result['deduplicated'])->toBeFalse()
        ->and($result['gate']['passed'])->toBeTrue()
        ->and($result['gate']['verdict'])->toBe('accept')
        ->and($result['run']->ci_status)->toBe('pass')
        ->and($result['run']->metrics->get('metrics_version'))->toBe(EvalMetrics::VERSION)
        ->and($result['run']->metrics->get('overall')['f1'])->toBe('1.0000')
        ->and($result['run']->metrics->get('overall')['exact_kopek_total_accuracy'])->toBe('1.0000')
        ->and($result['run']->metrics->get('overall')['tax_regime_match'])->toBe('1.0000')
        ->and($result['run']->metrics->get('holdout')['f1'])->toBe('1.0000')
        ->and($result['run']->metrics->get('rules_hash'))->not->toBeEmpty()
        ->and(EvalResult::query()->where('eval_run_id', $result['run']->id)->count())->toBe(2);

    // Идемпотентная дедупликация: повторный запуск с тем же отпечатком возвращает тот же EvalRun без новых LLM-вызовов.
    $second = app(GoldenEvalGateService::class)->run(task: 'extraction', split: 'all');
    expect($second['deduplicated'])->toBeTrue()
        ->and($second['run']->id)->toBe($result['run']->id)
        ->and(EvalRun::query()->count())->toBe(1);

    $legacy = EvalRun::factory()->create([
        'provider' => 'fixture', 'model' => 'fixture', 'prompt_version_set' => ['global' => 1],
        'metrics' => ['metrics_version' => 'estimate-metrics/2'],
        'document_type' => $result['run']->document_type,
        'dataset_version' => $result['run']->dataset_version,
        'task' => 'extraction', 'ci_status' => 'pass', 'finished_at' => now(),
    ]);
    EvalResult::factory()->create(['eval_run_id' => $legacy->id, 'dataset_example_id' => $holdout->id]);
    expect(fn () => app(GoldenEvalGateService::class)->run(task: 'extraction', force: true))
        ->toThrow(UnexpectedValueException::class, '--dataset-version');
    $comparison = app(GoldenEvalGateService::class)->evaluateRun($result['run'], $legacy);
    expect($comparison['passed'])->toBeFalse()
        ->and(implode(' ', $comparison['reasons']))->toContain('версии метрик');
});

test('GoldenEvalGateService закрывается fail-closed при dry-run, пустом датасете, утечке holdout и регрессии на holdout', function (): void {
    Storage::fake('s3');
    seedLiveEvalCatalog();

    $gate = app(GoldenEvalGateService::class);

    // 1. Dry-run НИКОГДА не проходит gate, даже если в БД записан ci_status = pass.
    $dryRun = EvalRun::factory()->create([
        'provider' => 'dry-run',
        'model' => 'dry-run',
        'metrics' => null,
        'ci_status' => 'pass',
    ]);
    $dryEvaluation = $gate->evaluateRun($dryRun);
    expect($dryEvaluation['passed'])->toBeFalse()
        ->and($dryEvaluation['verdict'])->toBe('reject');

    // 2. Пустой датасет отклоняется.
    $emptyResult = $gate->run(task: 'extraction', split: 'all', dryRun: false, allowDryRunStub: false);
    expect($emptyResult['gate']['passed'])->toBeFalse()
        ->and($emptyResult['run']->ci_status)->toBe('insufficient_data');

    // 3. Регрессия по exact-kopek / F1 на holdout отклоняет кандидата относительно baseline.
    $tune = seedGoldenExample('EST-TUNE-002', 'Смета Tune 2', sampleGoldEstimatePayload('Разработка грунта', '1220.00', 'osno_vat_22'));
    $holdout = seedGoldenExample('EST-HOLD-002', 'Смета Holdout 2', sampleGoldEstimatePayload('Устройство бетона', '2440.00', 'usn_vat_5'));

    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-002'],
        'tune' => ['EST-TUNE-002'],
    ], JSON_THROW_ON_ERROR));

    // Baseline (идеальное совпадение)
    bindFakeEvalGateway(static fn (EvalRun $run, DatasetExample $ex): array => [
        'estimates' => $ex->gold->get('estimates'),
        'cost_micros' => 400,
        'prompt_tokens' => 150,
        'completion_tokens' => 60,
        'latency_ms' => 100,
    ]);
    $base = app(GoldenEvalGateService::class)->run(task: 'extraction', split: 'all');
    expect($base['gate']['passed'])->toBeTrue();

    // Candidate prompt с регрессией на holdout (копейка не сошлась + налоговый режим неверен)
    $candidatePrompt = PromptFactory::new()->create([
        'scope_key' => DocumentTypeScope::Any->value,
        'key' => 'global-candidate-p63',
        'step' => EstimatePromptStep::ExtractionRows->value,
        'content' => 'Кандидатная инструкция',
        'version' => 99,
        'priority' => 50,
        'is_active' => false,
    ]);

    $submittedPrompt = null;
    bindFakeEvalGateway(static function (EvalRun $run, DatasetExample $ex, ResolvedExecutionTarget $target, ComposedPrompt $prompt) use (&$submittedPrompt): array {
        $submittedPrompt = $prompt;
        $estimates = $ex->gold->get('estimates');
        if ($ex->fixture?->code === 'EST-HOLD-002') {
            $estimates[0]['total_amount'] = '2440.01'; // ошибка в 1 копейку!
            $estimates[0]['totals']['footer'][0]['value'] = '2440.01';
            $estimates[0]['passport']['tax_regime'] = 'osno_vat_22'; // вместо usn_vat_5!
        }

        return [
            'estimates' => $estimates,
            'cost_micros' => 450,
            'prompt_tokens' => 160,
            'completion_tokens' => 70,
            'latency_ms' => 110,
        ];
    });

    $candidate = app(GoldenEvalGateService::class)->run(task: 'extraction', split: 'all', promptId: $candidatePrompt->id);
    expect($submittedPrompt?->systemPart)->toContain($candidatePrompt->content)
        ->and($submittedPrompt?->promptVersionSet[$candidatePrompt->key] ?? null)->toBe($candidatePrompt->version)
        ->and($candidatePrompt->refresh()->is_active)->toBeFalse()
        ->and($candidate['gate']['passed'])->toBeFalse()
        ->and($candidate['gate']['verdict'])->toBe('reject')
        ->and($candidate['run']->ci_status)->toBe('fail')
        ->and(implode(' ', $candidate['gate']['reasons']))->toContain('exact_kopek_total_accuracy');

    // 4. Утечка holdout через пересечение splits.json отклоняется fail-closed.
    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-002'],
        'tune' => ['EST-HOLD-002', 'EST-TUNE-002'],
    ], JSON_THROW_ON_ERROR));
    $leakEval = app(GoldenEvalGateService::class)->evaluateRun($base['run']);
    expect($leakEval['passed'])->toBeFalse()
        ->and(implode(' ', $leakEval['reasons']))->toContain('утечка holdout');
});

test('EvalRunCommand (live) и EvalRunJob выполняют GoldenEvalGateService и закрываются при отсутствии маршрутов', function (): void {
    Storage::fake('s3');
    app(PromptSeeder::class)->run();

    $holdout = seedGoldenExample('EST-HOLD-CMD', 'Текст сметы', sampleGoldEstimatePayload('Монтаж'));
    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-CMD'],
        'tune' => [],
    ], JSON_THROW_ON_ERROR));

    // Без каталога маршрутов live command завершается ошибкой fail-closed (не старой заглушкой Unsupported).
    $this->artisan('estimate:eval:run', ['--task' => 'extraction', '--split' => 'all'])
        ->assertExitCode(1);

    // С каталогом и EvalPredictionGateway live command & EvalRunJob проходят чисто.
    seedLiveEvalCatalog();
    bindFakeEvalGateway(static fn (EvalRun $run, DatasetExample $ex): array => [
        'estimates' => $ex->gold->get('estimates'),
        'cost_micros' => 250,
        'prompt_tokens' => 120,
        'completion_tokens' => 40,
        'latency_ms' => 80,
    ]);

    $this->artisan('estimate:eval:run', ['--task' => 'extraction', '--split' => 'all'])
        ->expectsOutputToContain('Вердикт: accept')
        ->assertExitCode(0);

    // EvalRunJob с --force создаёт новый прогон и записывает метрики.
    EvalRunJob::dispatchSync(task: 'extraction', split: 'all', force: true);
    expect(EvalRun::query()->where('ci_status', 'pass')->count())->toBe(2);
});

test('Filament кнопка «Прогнать на эталонах» авторизуется через AzGuard и диспатчит EvalRunJob для Prompt и ParsingDictionary', function (): void {
    Storage::fake('s3');
    app(PromptSeeder::class)->run();
    $prompt = Prompt::query()->firstOrFail();
    $dict = ParsingDictionary::factory()->create();

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    Livewire::test(ViewPrompt::class, ['record' => $prompt->getKey()])->assertForbidden();
    Livewire::test(ListPrompts::class)->assertForbidden();

    // Пользователь с правом чтения Prompt, но без AnalysisPermission::Create, не видит кнопку и не может её вызвать.
    $viewerOnly = User::factory()->create();
    $viewerOnly->guard('admin')->grantPermission(PromptPermission::ViewAny);
    $viewerOnly->guard('admin')->grantPermission(PromptPermission::View);
    actingAs($viewerOnly);

    Livewire::test(ViewPrompt::class, ['record' => $prompt->getKey()])
        ->assertSuccessful()
        ->assertDontSee('Прогнать на эталонах')
        ->assertActionHidden('runGoldenEvalGate');

    Livewire::test(ListPrompts::class)
        ->assertSuccessful()
        ->assertActionHidden('runGoldenEvalGate');

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    Queue::fake();

    Livewire::test(ViewPrompt::class, ['record' => $prompt->getKey()])
        ->assertSee('Прогнать на эталонах')
        ->assertActionVisible('runGoldenEvalGate')
        ->callAction('runGoldenEvalGate', data: [
            'task' => 'extraction',
            'split' => 'all',
            'run_in_background' => true,
            'dry_run' => false,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Прогон на эталонах поставлен в очередь (EvalRunJob)');

    Queue::assertPushed(EvalRunJob::class, static fn (EvalRunJob $job): bool => $job->promptId === $prompt->id && $job->split === 'all');

    Livewire::test(ViewParsingDictionary::class, ['record' => $dict->getKey()])
        ->assertActionVisible('runGoldenEvalGate')
        ->callAction('runGoldenEvalGate', data: [
            'task' => 'extraction',
            'split' => 'all',
            'run_in_background' => true,
            'dry_run' => false,
        ])
        ->assertHasNoActionErrors();

    Queue::assertPushed(EvalRunJob::class, static fn (EvalRunJob $job): bool => $job->dictionaryId === $dict->id);

    Livewire::test(ListPrompts::class)
        ->assertActionVisible('runGoldenEvalGate')
        ->assertTableActionVisible('runGoldenEvalGate', $prompt)
        ->callTableAction('runGoldenEvalGate', $prompt, data: [
            'task' => 'extraction',
            'split' => 'all',
            'run_in_background' => true,
            'dry_run' => false,
        ])
        ->assertHasNoTableActionErrors();

    Livewire::test(ListParsingDictionaries::class)
        ->assertTableActionVisible('runGoldenEvalGate', $dict)
        ->callTableAction('runGoldenEvalGate', $dict, data: [
            'task' => 'extraction',
            'split' => 'all',
            'run_in_background' => true,
            'dry_run' => false,
        ])
        ->assertHasNoTableActionErrors();
});

test('Filament сохраняет действие проверки в редакторах и передаёт выбранную политику в очередь', function (): void {
    [, , , , $policy] = seedLiveEvalCatalog();
    $prompt = PromptFactory::new()->create(['is_protected' => false]);
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);
    Queue::fake();

    Livewire::test(EditPrompt::class, ['record' => $prompt->getKey()])
        ->assertSee('Прогнать на эталонах')
        ->assertActionVisible('runGoldenEvalGate');
    Livewire::test(EditLlmRoutingPolicy::class, ['record' => $policy->getKey()])
        ->assertSee('Прогнать на эталонах')
        ->assertActionVisible('runGoldenEvalGate');
    Livewire::test(ListLlmRoutingPolicies::class)
        ->assertActionVisible('runGoldenEvalGate')
        ->assertTableActionVisible('runGoldenEvalGate', $policy);
    Livewire::test(ViewLlmRoutingPolicy::class, ['record' => $policy->getKey()])
        ->assertSee('Прогнать на эталонах')
        ->callAction('runGoldenEvalGate', data: [
            'task' => 'extraction',
            'split' => 'holdout',
            'run_in_background' => true,
            'dry_run' => false,
        ])
        ->assertHasNoActionErrors();
    Queue::assertPushed(EvalRunJob::class, static fn (EvalRunJob $job): bool => $job->routingPolicyId === $policy->id
        && $job->split === 'holdout' && $job->promptId === null && $job->dictionaryId === null);
});

test('DatasetInputBuilder запрещает пустой экспорт при отсутствующем блобе, а DatasetExporter шлёт DPO в схеме RowsChunkResponse', function (): void {
    Storage::fake('s3');

    $versionMissingBlob = DocumentVersion::factory()->create();
    DocumentRepresentation::factory()->create([
        'document_version_id' => $versionMissingBlob->id,
        'kind' => RepresentationKind::Text,
        'storage_path' => 'documents/missing-file.txt',
        'disk' => 's3',
        'mime' => 'text/plain',
    ]);

    $resolved = app(DatasetInputBuilder::class)->resolveInput($versionMissingBlob);
    expect($resolved)->toBe(['skip' => 'missing_representation_blob']);

    // DPO export schema matches RowsChunkResponse ({rows, incomplete_items}), not estimates[]
    $dpoVersion = DocumentVersion::factory()->create();
    $repPath = "documents/dpo/{$dpoVersion->id}.txt";
    Storage::disk('s3')->put($repPath, 'Текст сметы для DPO');
    DocumentRepresentation::factory()->create([
        'document_version_id' => $dpoVersion->id,
        'kind' => RepresentationKind::Text,
        'storage_path' => $repPath,
        'disk' => 's3',
        'mime' => 'text/plain',
    ]);

    $parent = Analysis::factory()->create([
        'document_version_id' => $dpoVersion->id,
        'step' => AnalysisStep::Extraction,
        'result' => ['estimates' => sampleGoldEstimatePayload('RAW-ROW')],
        'superseded_at' => now(),
    ]);
    $child = Analysis::factory()->create([
        'document_version_id' => $dpoVersion->id,
        'step' => AnalysisStep::Extraction,
        'parent_analysis_id' => $parent->id,
    ]);
    DatasetExample::factory()->create([
        'document_version_id' => $dpoVersion->id,
        'analysis_id' => $child->id,
        'task' => 'extraction',
        'source' => 'corrected',
        'verified_at' => now(),
        'gold' => ['estimates' => sampleGoldEstimatePayload('CHOSEN-ROW')],
    ]);

    [$stats, $stream] = app(DatasetExporter::class)->export('dpo', 'extraction', 'all', [], 'messages');
    try {
        $row = json_decode((string) stream_get_contents($stream), associative: true, flags: JSON_THROW_ON_ERROR);
    } finally {
        fclose($stream);
    }

    $chosen = json_decode($row['chosen'][0]['content'], associative: true, flags: JSON_THROW_ON_ERROR);
    $rejected = json_decode($row['rejected'][0]['content'], associative: true, flags: JSON_THROW_ON_ERROR);

    expect($chosen)->toHaveKeys(['rows', 'incomplete_items'])
        ->and($chosen)->not->toHaveKey('estimates')
        ->and($chosen['rows'][0]['name'])->toBe('CHOSEN-ROW')
        ->and($rejected)->toHaveKeys(['rows', 'incomplete_items'])
        ->and($rejected['rows'][0]['name'])->toBe('RAW-ROW');
});

test('LocalEstimateSourcePreparer не сдвигает TSV-колонки и не подставляет order_421_12, а GoldCorpusBuilder стримит файл', function (): void {
    // 1. GSFX TSV without array_filter shifting
    $gsfxPath = sys_get_temp_dir().'/p63_test_'.bin2hex(random_bytes(4)).'.gsfx';
    $zip = new ZipArchive;
    $zip->open($gsfxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('Data.xml', '<?xml version="1.0" encoding="utf-8"?><Document><Chapters><Chapter Caption="Раздел 1"><Position Number="1" Caption="Работа без шифра" Units="м2" Quantity="5"><PriceCurr Value="500"/></Position></Chapter></Chapters></Document>');
    $zip->close();

    try {
        $prepared = app(LocalEstimateSourcePreparer::class)->prepareDocument($gsfxPath, 'gsfx');
        expect($prepared['anchored'])->toContain("1\t\tРабота без шифра\tм2\t5\t500");
    } finally {
        @unlink($gsfxPath);
    }

    // 2. Empty spreadsheet throws instead of returning "order_421_12"
    $xlsxPath = sys_get_temp_dir().'/p63_empty_'.bin2hex(random_bytes(4)).'.xlsx';
    $spreadsheet = new Spreadsheet;
    $writer = new Xlsx($spreadsheet);
    $writer->save($xlsxPath);

    try {
        expect(fn () => app(LocalEstimateSourcePreparer::class)->prepareDocument($xlsxPath, 'xlsx'))
            ->toThrow(RuntimeException::class, 'Не удалось извлечь текстовую сетку из таблицы.');
    } finally {
        @unlink($xlsxPath);
    }

    // 3. GoldCorpusBuilder streams from Storage disk cleanly
    $fixturesDisk = config('ai.fixtures.disk');
    Storage::fake($fixturesDisk);
    $tmpGoldDir = sys_get_temp_dir().'/p63_gold_'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($tmpGoldDir);

    $gsfxBytes = file_get_contents(tap($gsfxPath, function (string $p): void {
        $z = new ZipArchive;
        $z->open($p, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString('Data.xml', '<?xml version="1.0" encoding="utf-8"?><Document><Chapters><Chapter Caption="Раздел 1"><Position Number="1" Code="ФЕР01-01" Caption="Позиция 1" Units="м3" Quantity="2"><PriceCurr Value="200"/></Position></Chapter></Chapters></Document>');
        $z->close();
    }));

    $fixture = Fixture::factory()->create([
        'code' => 'EST-GSFX-STREAM-001',
        'source_format' => 'gsfx',
        'storage_path' => Fixture::storagePathFor('EST-GSFX-STREAM-001', 'gsfx'),
        'sha256' => hash('sha256', (string) $gsfxBytes),
        'size_bytes' => strlen((string) $gsfxBytes),
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => 'LSR',
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => GoldSource::Deterministic->value,
        ],
    ]);
    Storage::disk($fixturesDisk)->put($fixture->storage_path, (string) $gsfxBytes);

    try {
        $report = app(GoldCorpusBuilder::class)->build(collect([$fixture]), $tmpGoldDir, $fixturesDisk, dryRun: true, manifestFixtures: []);
        expect($report['counts']['built'])->toBe(1);
    } finally {
        @unlink($gsfxPath);
        File::deleteDirectory($tmpGoldDir);
    }
});

test('WorkingCopyProvisioner и DatasetImporter выставляют current_version_id, EstimateToContractMapper сохраняет regulatory_base, PromptCritic гейтится SmartTargetResolver', function (): void {
    $fixturesDisk = config('ai.fixtures.disk');
    $documentsDisk = config('documents.disk');
    Storage::fake($fixturesDisk);
    Storage::fake($documentsDisk);

    $content = 'fixture-binary-bytes';
    $fixture = Fixture::factory()->create([
        'code' => 'EST-PROVISION-001',
        'source_format' => 'xlsx',
        'storage_path' => Fixture::storagePathFor('EST-PROVISION-001', 'xlsx'),
        'sha256' => hash('sha256', $content),
        'size_bytes' => strlen($content),
    ]);
    Storage::disk($fixturesDisk)->put($fixture->storage_path, $content);

    [$doc, $version] = app(WorkingCopyProvisioner::class)->provision($fixture, dryRun: false);
    expect($doc->fresh()->current_version_id)->toBe($version->id);

    $estimate = Estimate::factory()->create([
        'regulatory_base' => 'ФСНБ-2022 Приказ 421/пр',
        'passport' => ['type' => 'local_estimate', 'tax_regime' => 'osno_vat_22'],
    ]);
    $mapped = app(EstimateToContractMapper::class)->toContract($estimate->fresh());
    expect($mapped['regulatory_base'])->toBe('ФСНБ-2022 Приказ 421/пр');

    // PromptCritic без маршрута закрывается fail-closed через SmartTargetResolver
    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-CRITIC'],
        'tune' => ['EST-TUNE-CRITIC'],
    ], JSON_THROW_ON_ERROR));
    expect(fn () => app(PromptCritic::class)->critique(EstimatePromptStep::ExtractionRows, ['rows' => []], null, null))
        ->toThrow(OperationDenied::class, 'llm_all_routes_exhausted');
});

test('GoldenEvalGateService проверяет неактивную LlmRoutingPolicy до активации, screening-задачу и утечку document_version_id', function (): void {
    Storage::fake('s3');
    [$provider, $model, $account, $target, $activePolicy] = seedLiveEvalCatalog();

    $inactivePolicy = LlmRoutingPolicy::query()->create([
        'scope_key' => AiDocumentType::Estimate->value,
        'purpose' => TaskPurpose::Rows->value,
        'complexity_tier' => ComplexityTier::Any->value,
        'priority' => 99,
        'model_id' => $model->id,
        'pinned_account_id' => $account->id,
        'input_mode' => 'text',
        'service_tier' => 'standard',
        'is_active' => false,
    ]);

    $tune = seedGoldenExample('EST-TUNE-POL', 'Смета Tune Policy', sampleGoldEstimatePayload('Разработка грунта'));
    $holdout = seedGoldenExample('EST-HOLD-POL', 'Смета Holdout Policy', sampleGoldEstimatePayload('Устройство бетона'));

    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-POL'],
        'tune' => ['EST-TUNE-POL'],
    ], JSON_THROW_ON_ERROR));

    bindFakeEvalGateway(static fn (EvalRun $run, DatasetExample $ex): array => [
        'estimates' => $ex->gold->get('estimates'),
        'cost_micros' => 300,
        'prompt_tokens' => 110,
        'completion_tokens' => 35,
        'latency_ms' => 70,
    ]);

    $polResult = app(GoldenEvalGateService::class)->run(
        task: 'extraction',
        split: 'all',
        routingPolicyId: $inactivePolicy->id,
    );
    expect($polResult['gate']['passed'])->toBeTrue()
        ->and($polResult['run']->metrics->get('routing_policy_id'))->toBe($inactivePolicy->id);

    // Screening task через GoldenEvalGateService
    LlmRoutingPolicy::query()->updateOrCreate(
        [
            'scope_key' => DocumentTypeScope::Any->value,
            'purpose' => TaskPurpose::Screening->value,
            'complexity_tier' => ComplexityTier::Triage->value,
            'priority' => 1,
        ],
        [
            'model_id' => $model->id,
            'pinned_account_id' => $account->id,
            'input_mode' => 'text',
            'service_tier' => 'standard',
            'is_active' => true,
        ],
    );

    $screeningFixture = Fixture::factory()->create(['code' => 'EST-HOLD-SCR', 'source_format' => 'xlsx']);
    $scrVersion = DocumentVersion::factory()->create(['filename' => 'scr.xlsx']);
    Storage::disk('s3')->put('documents/eval/scr.txt', 'Сметный текст');
    DocumentRepresentation::factory()->create([
        'document_version_id' => $scrVersion->id,
        'kind' => RepresentationKind::Text,
        'storage_path' => 'documents/eval/scr.txt',
        'disk' => 's3',
        'content_hash' => hash('sha256', 'Сметный текст'),
        'size_bytes' => strlen('Сметный текст'),
        'mime' => 'text/plain',
    ]);
    $scrExample = DatasetExample::factory()->create([
        'document_version_id' => $scrVersion->id,
        'fixture_id' => $screeningFixture->id,
        'task' => 'screening',
        'source' => GoldSource::Deterministic->value,
        'gold' => ['document_type' => AiDocumentType::Estimate->value],
    ]);

    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-SCR'],
        'tune' => [],
    ], JSON_THROW_ON_ERROR));

    $scrResult = app(GoldenEvalGateService::class)->run(task: 'screening', split: 'all');
    expect($scrResult['gate']['passed'])->toBeTrue()
        ->and($scrResult['run']->ci_status)->toBe('pass');

    // Утечка holdout через общий document_version_id в другом примере
    $leakedFixture = Fixture::factory()->create(['code' => 'EST-TUNE-LEAK', 'source_format' => 'xlsx']);
    $leakedExample = DatasetExample::factory()->create([
        'document_version_id' => $holdout->document_version_id,
        'fixture_id' => $leakedFixture->id,
        'task' => 'extraction',
        'source' => GoldSource::Deterministic->value,
        'gold' => ['estimates' => sampleGoldEstimatePayload('Leak')],
    ]);
    $leakedRun = EvalRun::factory()->create([
        'provider' => 'gemini',
        'model' => 'gemini-4-neon',
        'prompt_version_set' => ['global' => 1],
        'metrics' => ['rules_hash' => 'abc', 'examples_evaluated' => 2],
    ]);
    EvalResult::factory()->create(['eval_run_id' => $leakedRun->id, 'dataset_example_id' => $holdout->id, 'metric' => 'f1', 'value' => 1.0, 'details' => ['row_coverage' => 1.0]]);
    EvalResult::factory()->create(['eval_run_id' => $leakedRun->id, 'dataset_example_id' => $leakedExample->id, 'metric' => 'f1', 'value' => 1.0, 'details' => ['row_coverage' => 1.0]]);

    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-POL'],
        'tune' => ['EST-TUNE-LEAK'],
    ], JSON_THROW_ON_ERROR));

    $leakGate = app(GoldenEvalGateService::class)->evaluateRun($leakedRun);
    expect($leakGate['passed'])->toBeFalse()
        ->and(implode(' ', $leakGate['reasons']))->toContain('Утечка holdout через общие document_version_id');
});

test('GoldenEvalGateService: явный evaluation_outcome разделяет unsupported (null F1) и measured 0.0, а tune+unsupported holdout отклоняется', function (): void {
    Storage::fake('s3');
    seedLiveEvalCatalog();

    $tune = seedGoldenExample('EST-TUNE-OUTCOME', 'Смета Tune', sampleGoldEstimatePayload('Разработка грунта', '1220.00', 'osno_vat_22'));
    // Holdout с пустым списком строк и полей: F1 в EvalMetrics = null (unsupported).
    $unsupportedGold = [[
        'ordinal' => 1,
        'estimate_number' => 'ЛСР-U',
        'total_amount' => '100.00',
        'passport' => ['type' => 'local_estimate', 'tax_regime' => 'osno_vat_22'],
        'totals' => ['footer' => [['label' => 'Всего', 'kind' => 'grand_total', 'value' => '100.00']]],
        'rows' => [],
    ]];
    $holdout = seedGoldenExample('EST-HOLD-UNSUPPORTED', 'Смета Holdout Unsupported', $unsupportedGold);

    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-UNSUPPORTED'],
        'tune' => ['EST-TUNE-OUTCOME'],
    ], JSON_THROW_ON_ERROR));

    bindFakeEvalGateway(static fn (EvalRun $run, DatasetExample $ex): array => [
        'estimates' => $ex->gold->get('estimates'),
        'cost_micros' => 200,
        'prompt_tokens' => 100,
        'completion_tokens' => 30,
        'latency_ms' => 50,
    ]);

    $gate = app(GoldenEvalGateService::class);
    $res = $gate->run(task: 'extraction', split: 'all');

    $tuneResult = EvalResult::query()->where('eval_run_id', $res['run']->id)->where('dataset_example_id', $tune->id)->firstOrFail();
    $holdResult = EvalResult::query()->where('eval_run_id', $res['run']->id)->where('dataset_example_id', $holdout->id)->firstOrFail();

    expect($res['gate']['passed'])->toBeFalse()
        ->and($res['run']->ci_status)->toBe('fail')
        ->and($tuneResult->details->get('evaluation_outcome'))->toBe('supported')
        ->and($holdResult->details->get('evaluation_outcome'))->toBe('unsupported')
        ->and($holdResult->details->get('f1'))->toBeNull()
        ->and($res['gate']['metrics']['holdout']['supported_examples'])->toBe(0)
        ->and($res['gate']['metrics']['holdout']['unsupported_examples'])->toBe(1)
        ->and($res['gate']['metrics']['holdout']['f1'])->toBeNull();

    // Отличие measured F1 = 0.0 от unsupported (null): measured 0.0 имеет evaluation_outcome='supported' и F1='0.0000'.
    $measuredZeroHold = seedGoldenExample('EST-HOLD-ZERO', 'Смета Holdout Zero', sampleGoldEstimatePayload('Работа А'));
    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-ZERO'],
        'tune' => ['EST-TUNE-OUTCOME'],
    ], JSON_THROW_ON_ERROR));
    bindFakeEvalGateway(static function (EvalRun $run, DatasetExample $ex): array {
        if ($ex->fixture?->code === 'EST-HOLD-ZERO') {
            $wrong = $ex->gold->get('estimates');
            $wrong[0]['rows'] = [[
                'row_index' => 999,
                'row_type' => 'section',
                'name' => 'Несовпадающая секция',
            ]];

            return ['estimates' => $wrong, 'cost_micros' => 100, 'prompt_tokens' => 50, 'completion_tokens' => 20, 'latency_ms' => 30];
        }

        return ['estimates' => $ex->gold->get('estimates'), 'cost_micros' => 100, 'prompt_tokens' => 50, 'completion_tokens' => 20, 'latency_ms' => 30];
    });

    $zeroRun = app(GoldenEvalGateService::class)->run(task: 'extraction', split: 'all', force: true);
    $zeroHoldResult = EvalResult::query()->where('eval_run_id', $zeroRun['run']->id)->where('dataset_example_id', $measuredZeroHold->id)->firstOrFail();

    expect($zeroHoldResult->details->get('evaluation_outcome'))->toBe('supported')
        ->and($zeroHoldResult->details->get('f1'))->toBe('0.0000')
        ->and($zeroRun['gate']['metrics']['holdout']['supported_examples'])->toBe(1)
        ->and($zeroRun['gate']['metrics']['holdout']['f1'])->toBe('0.0000')
        ->and($zeroRun['gate']['passed'])->toBeFalse()
        ->and(implode(' ', $zeroRun['gate']['reasons']))->toContain('положительный F1');
});

test('GoldenEvalGateService: tracked cache-hit связывается с canonical_eval_run_id и не ломает повторные hit и baseline для регрессии', function (): void {
    Storage::fake('s3');
    seedLiveEvalCatalog();

    seedGoldenExample('EST-TUNE-CANON', 'Смета Tune Canon', sampleGoldEstimatePayload('Разработка грунта', '1220.00', 'osno_vat_22'));
    seedGoldenExample('EST-HOLD-CANON', 'Смета Holdout Canon', sampleGoldEstimatePayload('Устройство бетона', '2440.00', 'usn_vat_5'));

    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-CANON'],
        'tune' => ['EST-TUNE-CANON'],
    ], JSON_THROW_ON_ERROR));

    bindFakeEvalGateway(static fn (EvalRun $run, DatasetExample $ex): array => [
        'estimates' => $ex->gold->get('estimates'),
        'cost_micros' => 300,
        'prompt_tokens' => 120,
        'completion_tokens' => 40,
        'latency_ms' => 60,
    ]);

    $gate = app(GoldenEvalGateService::class);
    $canonical = $gate->run(task: 'extraction', split: 'all');
    expect($canonical['gate']['passed'])->toBeTrue()
        ->and($canonical['gate']['baseline_run_id'])->toBeNull()
        ->and($canonical['run']->metrics->get('is_canonical'))->toBeTrue();

    // Tracked cache hit (queued run)
    $tracked = EvalRun::factory()->create([
        'document_type' => 'estimate',
        'task' => 'extraction',
        'provider' => 'pending',
        'model' => 'pending',
        'ci_status' => 'queued',
        'finished_at' => null,
        'metrics' => ['queued' => true],
    ]);
    $hit1 = $gate->run(task: 'extraction', split: 'all', runId: $tracked->id);
    expect($hit1['deduplicated'])->toBeTrue()
        ->and($hit1['gate']['passed'])->toBeTrue()
        ->and($hit1['gate']['baseline_run_id'])->toBeNull()
        ->and($hit1['run']->id)->toBe($tracked->id)
        ->and($hit1['run']->metrics->get('canonical_eval_run_id'))->toBe($canonical['run']->id)
        ->and($hit1['run']->metrics->get('is_canonical'))->toBeFalse()
        ->and(EvalResult::query()->where('eval_run_id', $tracked->id)->count())->toBe(0);

    // Прямой evaluateRun на tracked cache hit читает EvalResult через canonical_eval_run_id.
    $directEvalOnTracked = $gate->evaluateRun($hit1['run']);
    expect($directEvalOnTracked['passed'])->toBeTrue();

    // Повторный идентичный запрос после tracked cache hit по-прежнему находит canonical run и проходит.
    $hit2 = $gate->run(task: 'extraction', split: 'all');
    expect($hit2['deduplicated'])->toBeTrue()
        ->and($hit2['run']->id)->toBe($canonical['run']->id)
        ->and($hit2['gate']['passed'])->toBeTrue()
        ->and($hit2['gate']['baseline_run_id'])->toBeNull();

    // Регрессирующий кандидат сравнивается строго с canonical baseline (не с tracked cache-hit без EvalResult!).
    $badPrompt = PromptFactory::new()->create([
        'scope_key' => DocumentTypeScope::Any->value,
        'key' => 'canon-regress-prompt',
        'step' => EstimatePromptStep::ExtractionRows->value,
        'content' => 'Плохая инструкция',
        'version' => 77,
        'is_active' => false,
    ]);
    bindFakeEvalGateway(static function (EvalRun $run, DatasetExample $ex): array {
        $estimates = $ex->gold->get('estimates');
        if ($ex->fixture?->code === 'EST-HOLD-CANON') {
            $estimates[0]['total_amount'] = '2440.01';
            $estimates[0]['totals']['footer'][0]['value'] = '2440.01';
        }

        return ['estimates' => $estimates, 'cost_micros' => 300, 'prompt_tokens' => 120, 'completion_tokens' => 40, 'latency_ms' => 60];
    });

    $regressing = app(GoldenEvalGateService::class)->run(task: 'extraction', split: 'all', promptId: $badPrompt->id);
    expect($regressing['gate']['passed'])->toBeFalse()
        ->and($regressing['gate']['baseline_run_id'])->toBe($canonical['run']->id)
        ->and(implode(' ', $regressing['gate']['reasons']))->toContain('exact_kopek_total_accuracy');
});

test('GoldenEvalGateService: атомарная привязка fingerprint, неизменность финализированного run при redelivery, новый run для changed inputs и resume in-flight', function (): void {
    Storage::fake('s3');
    seedLiveEvalCatalog();

    $tune = seedGoldenExample('EST-TUNE-BIND', 'Смета Tune Bind', sampleGoldEstimatePayload('Работа 1'));
    $holdout = seedGoldenExample('EST-HOLD-BIND', 'Смета Holdout Bind', sampleGoldEstimatePayload('Работа 2'));

    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-BIND'],
        'tune' => ['EST-TUNE-BIND'],
    ], JSON_THROW_ON_ERROR));

    $calls = 0;
    bindFakeEvalGateway(static function (EvalRun $run, DatasetExample $ex) use (&$calls): array {
        $calls++;

        return ['estimates' => $ex->gold->get('estimates'), 'cost_micros' => 100, 'prompt_tokens' => 50, 'completion_tokens' => 20, 'latency_ms' => 25];
    });

    $gate = app(GoldenEvalGateService::class);
    $queued = EvalRun::factory()->create([
        'document_type' => 'estimate',
        'task' => 'extraction',
        'provider' => 'pending',
        'model' => 'pending',
        'ci_status' => 'queued',
        'finished_at' => null,
        'metrics' => ['queued' => true],
    ]);

    $first = $gate->run(task: 'extraction', split: 'all', runId: $queued->id);
    $boundFingerprint = $first['run']->metrics->get('run_fingerprint');
    $finishedAt = $first['run']->finished_at?->toIso8601String();
    expect($first['run']->id)->toBe($queued->id)
        ->and($first['gate']['passed'])->toBeTrue()
        ->and($boundFingerprint)->not->toBeEmpty()
        ->and($calls)->toBe(2);

    // Redelivery финализированного run (даже при force=true) возвращает сохранённый вердикт и НЕ переоткрывает его.
    $redelivered = $gate->run(task: 'extraction', split: 'all', force: true, runId: $queued->id);
    expect($redelivered['run']->id)->toBe($queued->id)
        ->and($redelivered['deduplicated'])->toBeTrue()
        ->and($redelivered['gate']['passed'])->toBeTrue()
        ->and($redelivered['run']->finished_at?->toIso8601String())->toBe($finishedAt)
        ->and($calls)->toBe(2);

    // Changed inputs на уже привязанном/финализированном runId аллоцируют новый canonical run и не трогают старый.
    $newPrompt = PromptFactory::new()->create([
        'scope_key' => DocumentTypeScope::Any->value,
        'key' => 'changed-inputs-prompt',
        'step' => EstimatePromptStep::ExtractionRows->value,
        'content' => 'Изменённый промпт',
        'version' => 10,
        'is_active' => false,
    ]);
    $changed = $gate->run(task: 'extraction', split: 'all', promptId: $newPrompt->id, runId: $queued->id);
    expect($changed['run']->id)->not->toBe($queued->id)
        ->and($changed['run']->metrics->get('is_canonical'))->toBeTrue()
        ->and($queued->fresh()->metrics->get('run_fingerprint'))->toBe($boundFingerprint);

    // Resume in-flight run после worker interruption: сперва выполняем 1 пример (slice=1), затем дозапускаем без дублей.
    $callsBeforeSlice = $calls;
    $secondPrompt = PromptFactory::new()->create([
        'scope_key' => DocumentTypeScope::Any->value,
        'key' => 'inflight-resume-prompt',
        'step' => EstimatePromptStep::ExtractionRows->value,
        'content' => 'In-flight resume промпт',
        'version' => 11,
        'is_active' => false,
    ]);
    $inFlightQueued = EvalRun::factory()->create([
        'document_type' => 'estimate',
        'task' => 'extraction',
        'provider' => 'pending',
        'model' => 'pending',
        'ci_status' => 'queued',
        'finished_at' => null,
    ]);
    $slice1 = $gate->run(task: 'extraction', split: 'all', promptId: $secondPrompt->id, runId: $inFlightQueued->id, maxExamplesPerSlice: 1);
    expect($slice1['completed'])->toBeFalse()
        ->and($slice1['run']->ci_status)->toBe('running')
        ->and($slice1['run']->finished_at)->toBeNull()
        ->and(EvalResult::query()->where('eval_run_id', $inFlightQueued->id)->count())->toBe(1)
        ->and($calls - $callsBeforeSlice)->toBe(1);

    // Новый вызов с runId=null находит и переиспользует незавершённый canonical in-flight run!
    $resumed = $gate->run(task: 'extraction', split: 'all', promptId: $secondPrompt->id);
    expect($resumed['completed'])->toBeTrue()
        ->and($resumed['run']->id)->toBe($inFlightQueued->id)
        ->and($resumed['gate']['passed'])->toBeTrue()
        ->and($calls - $callsBeforeSlice)->toBe(2);
});

test('GoldenEvalGateService: исправление overlap в splits.json меняет fingerprint и derived workload routing inputs проверяют max_pages', function (): void {
    Storage::fake('s3');
    [$provider, $model, $account, $target, $activePolicy] = seedLiveEvalCatalog();

    seedGoldenExample('EST-TUNE-SPL', 'Смета Tune Split', sampleGoldEstimatePayload('Позиция 1'));
    $holdout = seedGoldenExample('EST-HOLD-SPL', 'Смета Holdout Split', sampleGoldEstimatePayload('Позиция 2'));

    // Сначала пишем overlap -> прогон отклоняется.
    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-SPL'],
        'tune' => ['EST-HOLD-SPL', 'EST-TUNE-SPL'],
    ], JSON_THROW_ON_ERROR));

    bindFakeEvalGateway(static fn (EvalRun $run, DatasetExample $ex): array => [
        'estimates' => $ex->gold->get('estimates'),
        'cost_micros' => 100,
        'prompt_tokens' => 50,
        'completion_tokens' => 20,
        'latency_ms' => 25,
    ]);

    $gate = app(GoldenEvalGateService::class);
    $overlappingRun = $gate->run(task: 'extraction', split: 'all');
    expect($overlappingRun['gate']['passed'])->toBeFalse()
        ->and(implode(' ', $overlappingRun['gate']['reasons']))->toContain('утечка holdout');

    // Исправляем overlap (holdout-список не изменился!) -> fingerprint обязан измениться и прогон проходит!
    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-SPL'],
        'tune' => ['EST-TUNE-SPL'],
    ], JSON_THROW_ON_ERROR));

    $fixedRun = $gate->run(task: 'extraction', split: 'all');
    expect($fixedRun['deduplicated'])->toBeFalse()
        ->and($fixedRun['run']->id)->not->toBe($overlappingRun['run']->id)
        ->and($fixedRun['gate']['passed'])->toBeTrue();

    // Derived workload routing inputs: новая версия документа с 20 страницами отклоняет политику с max_pages=5.
    $largeFixture = Fixture::factory()->create(['code' => 'EST-HOLD-LARGE', 'source_format' => 'xlsx']);
    $largeVersion = DocumentVersion::factory()->create(['filename' => 'large.xlsx']);
    Storage::disk('s3')->put("documents/eval/{$largeVersion->id}-pages.txt", 'Смета на 20 страниц');
    DocumentRepresentation::factory()->create([
        'document_version_id' => $largeVersion->id,
        'kind' => RepresentationKind::Text,
        'page_count' => 20,
        'coverage_manifest' => '{"unit":"page","source_units":20,"covered":[],"missing":[[0,20]],"complete":true}',
        'storage_path' => "documents/eval/{$largeVersion->id}-pages.txt",
        'disk' => 's3',
        'mime' => 'text/plain',
    ]);
    DatasetExample::factory()->create([
        'document_version_id' => $largeVersion->id,
        'fixture_id' => $largeFixture->id,
        'task' => 'extraction',
        'source' => GoldSource::Deterministic->value,
        'gold' => ['estimates' => sampleGoldEstimatePayload('Позиция 3')],
    ]);
    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-SPL', 'EST-HOLD-LARGE'],
        'tune' => ['EST-TUNE-SPL'],
    ], JSON_THROW_ON_ERROR));

    $boundedPolicy = LlmRoutingPolicy::query()->create([
        'scope_key' => AiDocumentType::Estimate->value,
        'purpose' => TaskPurpose::Rows->value,
        'complexity_tier' => ComplexityTier::Any->value,
        'priority' => 98,
        'model_id' => $model->id,
        'pinned_account_id' => $account->id,
        'input_mode' => 'windowed_structured',
        'criteria' => ['max_pages' => 5],
        'is_active' => false,
    ]);

    expect($boundedPolicy->refresh()->maxPages())->toBe(5);
    expect(fn () => $gate->run(task: 'extraction', split: 'all', routingPolicyId: $boundedPolicy->id))
        ->toThrow(OperationDenied::class, 'llm_all_routes_exhausted');
});

test('PromptCritic отвергает отсутствующий или битый splits.json ДО вызова runner/провайдера и не создаёт предложений', function (): void {
    seedLiveEvalCatalog();

    // 1. Отсутствующий splits_path
    $missingPath = storage_path('framework/testing/missing-splits-'.Str::uuid().'.json');
    config(['ai.fixtures.splits_path' => $missingPath]);
    expect(fn () => app(PromptCritic::class)->critique(EstimatePromptStep::ExtractionRows, ['rows' => []], null, null))
        ->toThrow(OperationDenied::class, 'prompt_critic_split_evidence_invalid')
        ->and(PromptSuggestion::query()->count())->toBe(0);

    // 2. Пустой holdout в splits_path
    File::put($missingPath, json_encode(['holdout' => [], 'tune' => ['EST-1']], JSON_THROW_ON_ERROR));
    expect(fn () => app(PromptCritic::class)->critique(EstimatePromptStep::ExtractionRows, ['rows' => []], null, null))
        ->toThrow(OperationDenied::class, 'prompt_critic_split_evidence_invalid')
        ->and(PromptSuggestion::query()->count())->toBe(0);

    // 3. Битый JSON в splits_path
    File::put($missingPath, '{invalid json');
    expect(fn () => app(PromptCritic::class)->critique(EstimatePromptStep::ExtractionRows, ['rows' => []], null, null))
        ->toThrow(OperationDenied::class, 'prompt_critic_split_evidence_invalid')
        ->and(PromptSuggestion::query()->count())->toBe(0);

    File::delete($missingPath);
});

test('EvalRunJob выполняет ограниченные возобновляемые слайсы, редиспатчит остаток и failed() фиксирует прерывание на точном runId', function (): void {
    Storage::fake('s3');
    seedLiveEvalCatalog();

    seedGoldenExample('EST-TUNE-JOB', 'Смета Tune Job', sampleGoldEstimatePayload('Работа Job 1'));
    seedGoldenExample('EST-HOLD-JOB', 'Смета Holdout Job', sampleGoldEstimatePayload('Работа Job 2'));

    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['EST-HOLD-JOB'],
        'tune' => ['EST-TUNE-JOB'],
    ], JSON_THROW_ON_ERROR));

    $gatewayCalls = 0;
    bindFakeEvalGateway(static function (EvalRun $run, DatasetExample $ex) use (&$gatewayCalls): array {
        $gatewayCalls++;

        return ['estimates' => $ex->gold->get('estimates'), 'cost_micros' => 100, 'prompt_tokens' => 40, 'completion_tokens' => 15, 'latency_ms' => 20];
    });

    $tracked = EvalRun::factory()->create([
        'document_type' => 'estimate',
        'task' => 'extraction',
        'provider' => 'pending',
        'model' => 'pending',
        'ci_status' => 'queued',
        'finished_at' => null,
    ]);

    Queue::fake();
    $slice1Job = new EvalRunJob(
        task: 'extraction',
        split: 'all',
        runId: $tracked->id,
        maxExamplesPerSlice: 1,
    );
    app()->call([$slice1Job, 'handle']);

    expect($gatewayCalls)->toBe(1)
        ->and($tracked->fresh()->ci_status)->toBe('running')
        ->and($tracked->fresh()->finished_at)->toBeNull();
    Queue::assertPushed(EvalRunJob::class, static fn (EvalRunJob $next): bool => $next->runId === $tracked->id && $next->force === false);

    // Второй слайс завершает прогон без повторного вызова первого примера.
    $slice2Job = new EvalRunJob(
        task: 'extraction',
        split: 'all',
        runId: $tracked->id,
        maxExamplesPerSlice: 1,
    );
    app()->call([$slice2Job, 'handle']);

    expect($gatewayCalls)->toBe(2)
        ->and($tracked->fresh()->ci_status)->toBe('pass')
        ->and($tracked->fresh()->finished_at)->not->toBeNull();

    // failed() НЕ переоткрывает финализированный run, но фиксирует терминальное прерывание на незавершённом runId.
    $slice2Job->failed(new RuntimeException('late exception'));
    expect($tracked->fresh()->ci_status)->toBe('pass');

    $interruptedRun = EvalRun::factory()->create([
        'document_type' => 'estimate',
        'task' => 'extraction',
        'provider' => 'pending',
        'model' => 'pending',
        'ci_status' => 'running',
        'finished_at' => null,
    ]);
    $failedJob = new EvalRunJob(task: 'extraction', split: 'all', runId: $interruptedRun->id);
    $failedJob->failed(new RuntimeException('worker killed'));

    $interruptedRun->refresh();
    expect($interruptedRun->ci_status)->toBe('fail')
        ->and($interruptedRun->finished_at)->not->toBeNull()
        ->and($interruptedRun->metrics?->get('interrupted'))->toBeTrue()
        ->and($interruptedRun->metrics?->get('error'))->toBe('worker killed')
        ->and($interruptedRun->metrics?->get('gate')['passed'] ?? null)->toBeFalse();
});

test('копия holdout с другим идентификатором документа исключается из tune и блокирует допуск', function (): void {
    Storage::fake('s3');
    $gold = sampleGoldEstimatePayload('Монтаж');
    $original = seedGoldenExample('HASH-HOLD', 'Текст', $gold);
    $copy = DocumentVersion::factory()->create([
        'content_hash' => hash('sha256', 'HASH-HOLD:Текст'),
        'size_bytes' => $original->documentVersion()->firstOrFail()->size_bytes,
    ]);
    seedGoldenExample('HASH-COPY', 'Текст', $gold, reuseVersion: $copy);
    $other = seedGoldenExample('HASH-OTHER', 'Иное', $gold);
    $repository = app(DatasetExampleReadRepository::class);

    expect($repository->forTask('extraction', 'tune', ['HASH-HOLD'], null)->pluck('id')->all())
        ->toBe([$other->id])
        ->and($repository->crossSplitDocumentVersionIds([$original->document_version_id], ['HASH-HOLD']))
        ->toBe([$original->document_version_id])
        ->and($repository->crossSplitDocumentVersionIds([$copy->id], ['HASH-HOLD']))
        ->toBe([$copy->id])
        ->and($repository->crossSplitDocumentVersionIds([$other->document_version_id], ['HASH-HOLD']))
        ->toBe([]);
});

test('успешная оценка не скрывает ошибку извлечения на другом holdout', function (): void {
    Storage::fake('s3');
    $run = EvalRun::factory()->create([
        'provider' => 'fixture', 'model' => 'fixture', 'prompt_version_set' => ['global' => 1],
        'metrics' => ['rules_hash' => 'abc', 'examples_evaluated' => 1],
    ]);
    foreach (['supported', 'failed'] as $outcome) {
        $example = seedGoldenExample($outcome, $outcome, sampleGoldEstimatePayload('Монтаж'));
        EvalResult::factory()->create([
            'eval_run_id' => $run->id, 'dataset_example_id' => $example->id,
            'metric' => 'f1', 'value' => $outcome === 'failed' ? 0.0 : 1.0,
            'details' => ['evaluation_outcome' => $outcome],
        ]);
    }
    File::put((string) config('ai.fixtures.splits_path'), json_encode([
        'holdout' => ['supported', 'failed'], 'tune' => [],
    ], JSON_THROW_ON_ERROR));

    $gate = app(GoldenEvalGateService::class)->evaluateRun($run);
    expect($gate['passed'])->toBeFalse()
        ->and($gate['metrics']['holdout']['failed_examples'])->toBe(1)
        ->and(implode(' ', $gate['reasons']))->toContain('ошибки извлечения');
});
