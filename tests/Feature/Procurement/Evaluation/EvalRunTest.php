<?php

declare(strict_types=1);

use App\Console\Commands\Procurement\Analyzers\Estimate\EvalRunCommand;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\FixtureClass;
use App\Enums\Procurement\Ai\GoldSource;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Jobs\Procurement\Analyzers\Estimate\EvalRunJob;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalResult;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Ai\DatasetExampleReadRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalPredictionGateway;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalSplitPlanner;
use App\Services\Procurement\Analyzers\Estimate\Eval\GoldenEvalGateService;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Database\Seeders\LlmCatalogSeeder;
use Database\Seeders\PromptSeeder;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * `estimate:eval:run`: dry-run/пустой путь без единого LLM-вызова и планирование split tune/holdout.
 */
function evalRunFixturePath(): string
{
    return resource_path('corpus/estimates/samples/EST-PDF-PAGES-001.pdf');
}

function seedEvalRunDocumentVersion(Document $document, string $salt = ''): DocumentVersion
{
    $content = file_get_contents(evalRunFixturePath()).$salt;
    $hash = hash('sha256', $content);
    $storagePath = "documents/{$hash}";

    Storage::disk('s3')->put($storagePath, $content);

    return DocumentVersion::factory()->create([
        'document_id' => $document->id,
        'content_hash' => $hash,
        'size_bytes' => strlen($content),
        'filename' => 'estimate.pdf',
        'extension' => 'pdf',
        'mime' => 'application/pdf',
        'storage_path' => $storagePath,
        'downloaded_at' => now(),
    ]);
}

/**
 * Заводит эталон (реестр `prc_ai_fixtures`) + пример датасета extraction, привязанный к нему через
 * `fixture_id` ( — фильтр `--split` резолвит подвыборку по коду ЭТОГО эталона).
 */
function evalRunSeedFixtureExample(string $code, string $form = 'KS2', string $sourceFormat = 'xlsx', GoldSource $goldSource = GoldSource::Deterministic): DatasetExample
{
    $fixture = Fixture::factory()->create([
        'code' => $code,
        'source_format' => $sourceFormat,
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => $form,
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => $goldSource->value,
        ],
    ]);

    $document = Document::factory()->create(['procurement_id' => null]);
    $documentVersion = seedEvalRunDocumentVersion($document, $code);

    return DatasetExample::factory()->create([
        'document_version_id' => $documentVersion->id,
        'fixture_id' => $fixture->id,
        'task' => 'extraction',
        'gold' => evalRunGold(),
    ]);
}

/**
 * Файл разбиения `resources/corpus/estimates/eval-splits.json` в ИЗОЛИРОВАННОМ временном пути (config-override,
 * ) — тесты не трогают committed-файл корпуса.
 *
 * @param  list<string>  $holdout
 * @param  list<string>  $tune
 */
function evalRunWriteSplitsFile(array $holdout, array $tune = []): void
{
    $path = storage_path('framework/testing/eval-splits-'.uniqid().'.json');

    file_put_contents($path, json_encode([
        'generated_at' => '2026-07-28T00:00:00+00:00',
        'rule' => 'test-fixture',
        'holdout' => $holdout,
        'tune' => $tune,
    ], JSON_UNESCAPED_UNICODE));

    config(['ai.fixtures.splits_path' => $path]);
}

/**
 * @return array<string, mixed>
 */
function evalRunGold(): array
{
    return [
        'estimates' => [
            [
                'estimate_number' => '1',
                'rows' => [
                    [
                        'row_index' => 1,
                        'row_type' => 'item',
                        'name' => 'Позиция 1',
                        'code' => null,
                        'unit' => null,
                        'quantity' => null,
                        'total_price' => null,
                    ],
                ],
            ],
        ],
    ];
}

test('пустой датасет без --dry-run фиксирует insufficient_data и завершается ненулевым кодом без LLM-вызова', function () {
    $this->artisan('estimate:eval:run', ['--task' => 'extraction'])->assertExitCode(1);

    expect(EvalRun::query()->count())->toBe(1);

    $run = EvalRun::query()->firstOrFail();

    expect($run->provider)->toBe('none')
        ->and($run->model)->toBe('none')
        ->and($run->ci_status)->toBe('insufficient_data')
        ->and($run->metrics?->get('insufficient_data'))->toBeTrue();
});

test('--dry-run пропускает реальные LLM-вызовы даже с непустым датасетом, фиксирует dry_run и возвращает код 1', function () {
    // Ни один провайдер не заведён — `--dry-run` прерывает команду ДО обращения к LLM-инфраструктуре.
    DatasetExample::factory()->create(['task' => 'extraction']);

    $this->artisan('estimate:eval:run', ['--task' => 'extraction', '--dry-run' => true])->assertExitCode(1);

    expect(EvalRun::query()->count())->toBe(1)
        ->and(EvalRun::query()->firstOrFail()->provider)->toBe('dry-run')
        ->and(EvalRun::query()->firstOrFail()->ci_status)->toBe('dry_run')
        ->and(EvalResult::query()->count())->toBe(0);
});

test('--split=tune берёт коды датасета, которых НЕТ в holdout, включая код, отсутствующий в ключе tune файла', function () {
    Storage::fake('s3');

    // Ключ `tune` файла называет только один код — второй tune-код появился в датасете уже ПОСЛЕ
    // генерации файла и в ключе `tune` не значится, но обязан попасть в `--split=tune` по семантике
    // дополнения, а не по буквальному списку.
    evalRunWriteSplitsFile(holdout: ['EST-XLSX-HOLD-002'], tune: ['EST-XLSX-TUNE-002']);

    evalRunSeedFixtureExample('EST-XLSX-HOLD-002');
    evalRunSeedFixtureExample('EST-XLSX-TUNE-002');
    evalRunSeedFixtureExample('EST-XLSX-EXTRA-002');

    $planner = app(EvalSplitPlanner::class);
    $examples = app(DatasetExampleReadRepository::class)->forTask('extraction', 'tune', $planner->loadHoldoutCodes(), null);
    $processedCodes = $examples->map(fn ($example) => $example->fixture?->code)->sort()->values()->all();
    expect($processedCodes)->toBe(['EST-XLSX-EXTRA-002', 'EST-XLSX-TUNE-002']);

});

test('--write-splits: единственный носитель формата уходит в tune, следующий кандидат — в holdout (инвариант source_format)', function () {
    evalRunWriteSplitsFile(holdout: [], tune: []); // задаёт временный splits_path для этого теста

    Fixture::factory()->create([
        'code' => 'EST-GSFX-AAA-001',
        'source_format' => 'gsfx',
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => 'AAA',
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => GoldSource::Deterministic->value,
        ],
    ]);
    Fixture::factory()->create([
        'code' => 'EST-XLSX-AAA-002',
        'source_format' => 'xlsx',
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => 'AAA',
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => GoldSource::Deterministic->value,
        ],
    ]);
    Fixture::factory()->create([
        'code' => 'EST-XLSX-BBB-001',
        'source_format' => 'xlsx',
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => 'BBB',
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => GoldSource::Deterministic->value,
        ],
    ]);

    $this->artisan('estimate:eval:run', ['--write-splits' => true])->assertExitCode(0);

    $written = json_decode((string) file_get_contents((string) config('ai.fixtures.splits_path')), associative: true);

    expect($written['holdout'])->toBe(['EST-XLSX-AAA-002'])
        ->and($written['tune'])->toBe(['EST-GSFX-AAA-001', 'EST-XLSX-BBB-001']);
});

test('--queue даёт distinct pending exit code при асинхронной постановке, код 1 при --gate и 0 только при sync pass', function () {
    Queue::fake();

    $this->artisan('estimate:eval:run', ['--task' => 'extraction', '--queue' => true])
        ->expectsOutputToContain('pending')
        ->assertExitCode(EvalRunCommand::EXIT_PENDING);

    $queued = EvalRun::query()->latest('id')->firstOrFail();
    expect($queued->ci_status)->toBe('queued')
        ->and($queued->finished_at)->toBeNull();
    Queue::assertPushed(EvalRunJob::class, static fn (EvalRunJob $job): bool => $job->runId === $queued->id);

    $this->artisan('estimate:eval:run', ['--task' => 'extraction', '--queue' => true, '--gate' => true])
        ->expectsOutputToContain('режим --gate требует завершённого pass-вердикта')
        ->assertExitCode(1);
});

test('--queue на sync-очереди возвращает 1 при провале и 0 только при pass', function () {
    config(['queue.default' => 'sync']);

    // Пустой датасет -> insufficient_data != pass -> exit code 1.
    $this->artisan('estimate:eval:run', ['--task' => 'extraction', '--queue' => true])
        ->assertExitCode(1);

    $syncFailed = EvalRun::query()->latest('id')->firstOrFail();
    expect($syncFailed->ci_status)->toBe('insufficient_data')
        ->and($syncFailed->finished_at)->not->toBeNull();
});

test('--queue --gate --run-id отклоняет старый pass при конфликте входов или отсутствии массива gate', function () {
    Queue::fake();

    $oldPass = EvalRun::factory()->create([
        'task' => 'extraction',
        'dataset_version' => 'v1',
        'ci_status' => 'pass',
        'finished_at' => now(),
        'metrics' => [
            'prompt_id' => 10,
            'gate' => ['verdict' => 'accept', 'passed' => true, 'reasons' => []],
        ],
    ]);

    // 1. Другой prompt_id -> FAILURE (не 0) и без постановки в очередь.
    $this->artisan('estimate:eval:run', [
        '--task' => 'extraction',
        '--dataset-version' => 'v1',
        '--prompt-id' => '11',
        '--queue' => true,
        '--gate' => true,
        '--run-id' => (string) $oldPass->id,
    ])->assertExitCode(1);

    // 2. Другой dataset_version -> FAILURE (не 0).
    $this->artisan('estimate:eval:run', [
        '--task' => 'extraction',
        '--dataset-version' => 'v2',
        '--prompt-id' => '10',
        '--queue' => true,
        '--gate' => true,
        '--run-id' => (string) $oldPass->id,
    ])->assertExitCode(1);

    // 3. Уже завершённый pass без массива gate -> FAILURE (не 0).
    $passWithoutGate = EvalRun::factory()->create([
        'task' => 'extraction',
        'dataset_version' => 'v1',
        'ci_status' => 'pass',
        'finished_at' => now(),
        'metrics' => ['precision' => 0.9, 'recall' => 0.9, 'f1' => 0.9],
    ]);

    $this->artisan('estimate:eval:run', [
        '--task' => 'extraction',
        '--dataset-version' => 'v1',
        '--queue' => true,
        '--gate' => true,
        '--run-id' => (string) $passWithoutGate->id,
    ])->assertExitCode(1);

    // 4. Незавершённый queued-run с совпадающими параметрами, которому не дошёл gate при sync-завершении -> FAILURE.
    $queuedNoGate = EvalRun::factory()->create([
        'task' => 'extraction',
        'dataset_version' => 'v1',
        'ci_status' => 'queued',
        'finished_at' => null,
        'metrics' => ['queued' => true],
    ]);
    $fakeDispatcher = Mockery::mock(Dispatcher::class);
    $fakeDispatcher->shouldReceive('dispatch')->once()->andReturnUsing(static function () use ($queuedNoGate): int {
        $queuedNoGate->update([
            'ci_status' => 'pass',
            'finished_at' => now(),
            'metrics' => ['precision' => 1.0],
        ]);

        return 0;
    });
    app()->instance(Dispatcher::class, $fakeDispatcher);

    $this->artisan('estimate:eval:run', [
        '--task' => 'extraction',
        '--dataset-version' => 'v1',
        '--queue' => true,
        '--gate' => true,
        '--run-id' => (string) $queuedNoGate->id,
    ])->assertExitCode(1);

    Queue::assertNothingPushed();
});

test('--queue переводит новую queued-запись в fail при сбое dispatch', function () {
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')
        ->once()
        ->andThrow(new RuntimeException('queue_broker_unavailable'));
    app()->instance(Dispatcher::class, $dispatcher);

    $this->artisan('estimate:eval:run', [
        '--task' => 'extraction',
        '--dataset-version' => 'v1',
        '--queue' => true,
    ])
        ->expectsOutputToContain('queue_broker_unavailable')
        ->assertExitCode(1);

    $failedRun = EvalRun::query()->latest('id')->firstOrFail();
    expect($failedRun->ci_status)->toBe('fail')
        ->and($failedRun->finished_at)->not->toBeNull()
        ->and($failedRun->metrics?->get('dispatch_failed'))->toBeTrue()
        ->and($failedRun->metrics?->get('error'))->toBe('queue_broker_unavailable');
});

test('slicing с maxExamplesPerSlice=1 пропускает уже failed первый пример и завершает второй с точными счётчиками', function () {
    Storage::fake('s3');
    (new LlmCatalogSeeder)->run();
    app(PromptSeeder::class)->run();

    $provider = Provider::query()->where('driver', 'gemini')->firstOrFail();
    $model = LlmModel::query()->where('is_active', true)->where('vendor', 'gemini')->firstOrFail();
    app(FinancialReservationRepository::class)->configureAccount('eval-slice-budget', 'USD', 1, null, 'fixture', 'Slice test');
    $account = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'eval-slice-account',
        'budget_account_id' => 'eval-slice-budget',
        'credential_key' => 'gemini',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'credit_deposited_micros' => 50_000_000,
        'status' => 'active',
        'locally_enabled' => true,
        'is_available_remote' => true,
    ]);
    ExecutionTarget::query()->create([
        'account_id' => $account->id,
        'model_id' => $model->id,
        'remote_model_id' => $model->model_key,
        'quota_group' => 'gemini_default',
        'availability' => 'ready',
        'is_available_remote' => true,
        'locally_enabled' => true,
        'priority' => 1,
    ]);
    LlmRoutingPolicy::query()->create([
        'scope_key' => AiDocumentType::Estimate->value,
        'purpose' => TaskPurpose::Rows->value,
        'complexity_tier' => ComplexityTier::Any->value,
        'priority' => 1,
        'model_id' => $model->id,
        'input_mode' => 'text',
        'service_tier' => 'standard',
        'is_active' => true,
    ]);

    evalRunWriteSplitsFile(holdout: ['EST-SLICE-HOLD-002'], tune: ['EST-SLICE-FAIL-001']);
    $failingExample = evalRunSeedFixtureExample('EST-SLICE-FAIL-001');
    $passingExample = evalRunSeedFixtureExample('EST-SLICE-HOLD-002');
    foreach ([$failingExample, $passingExample] as $example) {
        $text = 'Смета '.$example->id;
        $path = "documents/eval-slice/{$example->document_version_id}.txt";
        Storage::disk('s3')->put($path, $text);
        DocumentRepresentation::factory()->create([
            'document_version_id' => $example->document_version_id,
            'kind' => RepresentationKind::Text,
            'storage_path' => $path,
            'disk' => 's3',
            'content_hash' => hash('sha256', $text),
            'size_bytes' => strlen($text),
            'mime' => 'text/plain',
        ]);
    }

    $calls = [];
    app()->bind(EvalPredictionGateway::class, static function () use (&$calls, $failingExample): EvalPredictionGateway {
        return new class($calls, $failingExample->id) implements EvalPredictionGateway
        {
            /** @param list<int> $calls */
            public function __construct(private array &$calls, private readonly int $failingExampleId) {}

            public function predictExtraction(
                EvalRun $evalRun,
                DatasetExample $example,
                ResolvedExecutionTarget $target,
                ComposedPrompt $prompt,
                string $inputText,
            ): array {
                $this->calls[] = $example->id;
                if ($example->id === $this->failingExampleId) {
                    throw new RuntimeException('simulated_example_failure');
                }

                return [
                    'estimates' => $example->gold?->get('estimates') ?? [],
                    'cost_micros' => 120,
                    'prompt_tokens' => 45,
                    'completion_tokens' => 15,
                    'latency_ms' => 30,
                ];
            }

            public function predictScreening(
                EvalRun $evalRun,
                DatasetExample $example,
                ResolvedExecutionTarget $target,
                ComposedPrompt $prompt,
                string $inputText,
            ): array {
                throw new RuntimeException('not_used');
            }
        };
    });

    $tracked = EvalRun::factory()->create([
        'document_type' => 'estimate',
        'task' => 'extraction',
        'dataset_version' => (string) config('ai.eval.dataset_version', 'v1'),
        'provider' => 'pending',
        'model' => 'pending',
        'ci_status' => 'queued',
        'finished_at' => null,
        'metrics' => ['queued' => true],
    ]);

    Queue::fake();
    $slice1 = new EvalRunJob(task: 'extraction', split: 'all', runId: $tracked->id, maxExamplesPerSlice: 1);
    app()->call([$slice1, 'handle']);

    $tracked->refresh();
    expect($calls)->toBe([$failingExample->id])
        ->and($tracked->ci_status)->toBe('running')
        ->and($tracked->finished_at)->toBeNull()
        ->and($tracked->metrics?->get('examples_failed'))->toBe(1);

    Queue::assertPushed(EvalRunJob::class, static fn (EvalRunJob $job): bool => $job->runId === $tracked->id);

    $slice2 = new EvalRunJob(task: 'extraction', split: 'all', runId: $tracked->id, maxExamplesPerSlice: 1);
    app()->call([$slice2, 'handle']);

    $tracked->refresh();
    expect($calls)->toBe([$failingExample->id, $passingExample->id])
        ->and($tracked->finished_at)->not->toBeNull()
        ->and($tracked->metrics?->get('examples_total'))->toBe(2)
        ->and($tracked->metrics?->get('examples_failed'))->toBe(1)
        ->and($tracked->metrics?->get('examples_evaluated'))->toBe(1)
        ->and($tracked->metrics?->get('cost_micros'))->toBe(120)
        ->and($tracked->metrics?->get('prompt_tokens'))->toBe(45)
        ->and($tracked->metrics?->get('completion_tokens'))->toBe(15)
        ->and((float) $tracked->metrics?->get('avg_latency_ms'))->toBe(15.0);

    // Сравниваем с однопроходным прогоном (force=true, без slicing).
    $calls = [];
    $singlePass = app(GoldenEvalGateService::class)->run(task: 'extraction', split: 'all', force: true);
    expect($singlePass['completed'])->toBeTrue()
        ->and($singlePass['run']->metrics?->get('examples_total'))->toBe(2)
        ->and($singlePass['run']->metrics?->get('examples_failed'))->toBe(1)
        ->and($singlePass['run']->metrics?->get('examples_evaluated'))->toBe(1)
        ->and($singlePass['run']->metrics?->get('cost_micros'))->toBe(120)
        ->and((float) $singlePass['run']->metrics?->get('avg_latency_ms'))->toBe(15.0);
});
