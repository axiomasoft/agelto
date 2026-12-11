<?php

declare(strict_types=1);

use App\Console\Commands\Procurement\Analyzers\Estimate\ParseEstimateCommand;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderUsage;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\DiscoveredPage;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use ControLlm\Domain\Enums\OperationPurpose;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Network\ResponseKind;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Contracts\Providers\ProviderWireCodec;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\OpenAiResponsesClient;
use ControLlm\Application\Schema\CanonicalJson;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Support\Numbers\EstimateBcMath;
use Database\Seeders\LlmCatalogSeeder;
use Database\Seeders\PromptSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProxymaProviderFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;
use Tests\Support\ProcessCore\StubPdfTools;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->seed(LlmCatalogSeeder::class);
    app(PromptSeeder::class)->run();
});

test('команда estimate:parse в режиме dry-run компилирует wire-запрос для openai без исходящих HTTP-вызовов', function (): void {
    $xlsxPath = sys_get_temp_dir().'/parse_estimate_'.bin2hex(random_bytes(6)).'.xlsx';
    $writer = new Writer;
    $writer->openToFile($xlsxPath);
    $writer->addRow(Row::fromValues(['№', 'Код', 'Наименование', 'Ед. изм.', 'Кол-во', 'Сумма']));
    $writer->addRow(Row::fromValues(['1', 'ФЕР01-01-001', 'Разработка грунта', '1000 м3', '2', '15000.00']));
    $writer->close();

    $capturedBodies = [];
    $codecs = ProviderCodecs::default();
    $responses = new OpenAiResponsesClient;
    $codecs->register('openai', new class($responses, $capturedBodies) implements ProviderWireCodec
    {
        /** @param list<string> $capturedBodies */
        public function __construct(private OpenAiResponsesClient $inner, private array &$capturedBodies) {}

        public function compileGeneration(ProviderOperationPlan $plan, string $origin): ProviderWireRequest
        {
            $wire = $this->inner->compileGeneration($plan, $origin);
            $this->capturedBodies[] = $wire->body;

            return $wire;
        }

        public function decodeGeneration(VerifiedReceipt $receipt): GenerationResponse
        {
            return $this->inner->decodeGeneration($receipt);
        }

        public function isUncachedGenerationBody(string $body): bool
        {
            return $this->inner->isUncachedGenerationBody($body);
        }
    });
    app()->instance(ProviderCodecs::class, $codecs);

    try {
        $exitCode = Artisan::call('estimate:parse', [
            'source' => $xlsxPath,
            '--profile' => 'openai',
            '--dry-run' => true,
            '--json' => true,
        ]);
        $output = Artisan::output();
        expect($exitCode)->toBe(0, $output);
        $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        expect($decoded['mode'])->toBe('dry-run')
            ->and($decoded['provider'])->toBe('openai')
            ->and($decoded['model'])->toBe('gpt-6-luna')
            ->and($decoded['endpoint_url'])->toBe('https://api.openai.com/v1/responses')
            ->and($decoded['auth_header_scheme'])->toBe('Authorization: Bearer ***')
            ->and($decoded['window_plan']['window_count'])->toBeGreaterThanOrEqual(1)
            ->and($decoded['budget_upper_bound']['currency'])->toBe('USD')
            ->and($capturedBodies)->toHaveCount(1);

        $wirePayload = json_decode($capturedBodies[0], true, flags: JSON_THROW_ON_ERROR);
        expect($wirePayload['model'])->toBe('gpt-6-luna')
            ->and($wirePayload['store'])->toBeFalse();
    } finally {
        app()->forgetInstance(ProviderCodecs::class);
        @unlink($xlsxPath);
    }
});

test('ParseEstimateCommand и AnalysisConfiguration сохраняют v2-поля тарифов Terra (300 000 plain tokens = $0.60 при 2x long-context)', function (): void {
    $command = app(ParseEstimateCommand::class);
    $resolver = new ReflectionMethod($command, 'resolveDryRunProfile');
    /** @var array{context: PinnedLlmContext, pricing: PricingSnapshot, origin: string} $terra */
    $terra = $resolver->invoke($command, 'gpt-6.1-terra', new LocalAnalysisInput(RepresentationKind::Text, 1, 0, '{}'));

    $usage300k = new ProviderUsage(300_000, 0, 0, 0, 0, false);
    expect($terra['pricing']->schemaVersion)->toBe(2)
        ->and($terra['pricing']->longContextThresholdTokens)->toBe(272_000)
        ->and($terra['pricing']->longContextInputMultiplier)->toBe('2.0')
        ->and($terra['pricing']->cacheWrite30mPerMillion)->toBe(1_250_000)
        ->and($terra['pricing']->cacheWrite12hPerMillion)->toBe(2_500_000)
        ->and($terra['pricing']->calculateActualCost($usage300k))->toBe('0.60000000');

    // AnalysisConfiguration direct JSON profile also accepts and preserves v2 pricing fields
    $context = new PinnedLlmContext('openai', 'openai-direct', 'v1', 'gpt-6.1-terra', 'catalog/2', ['max_output_tokens' => 16384], ['effort' => 'low']);
    $profile = [
        'context' => json_decode($context->json, flags: JSON_THROW_ON_ERROR),
        'origin' => 'https://api.openai.com',
        'period_id' => '',
        'credential_key' => 'openai',
        'pricing' => [
            'currency' => 'USD',
            'version' => 'catalog/2',
            'schema_version' => 2,
            'input_max_tokens' => 1_050_000,
            'output_max_tokens' => 16_384,
            'thinking_max_tokens' => 16_384,
            'thinking_included_in_output' => true,
            'input_per_million' => 1_000_000,
            'cached_input_per_million' => 50_000,
            'cache_write_30m_per_million' => 1_250_000,
            'cache_write_12h_per_million' => 2_500_000,
            'long_context_threshold_tokens' => 272_000,
            'long_context_input_multiplier' => '2.0',
            'long_context_output_multiplier' => '1.5',
            'output_per_million' => 5_000_000,
            'thinking_per_million' => 5_000_000,
            'fixed_charge' => 0,
            'bound_evidence' => 'direct:terra',
            'valid_until' => '2027-12-31T23:59:59Z',
        ],
    ];
    config([
        'llm.credentials.openai' => 'sk-test-direct',
        'llm.profiles_json' => json_encode(['terra_direct' => $profile], JSON_THROW_ON_ERROR),
    ]);
    $direct = (new AnalysisConfiguration)->connections['terra_direct'];
    expect($direct->pricing->longContextThresholdTokens)->toBe(272_000)
        ->and($direct->pricing->calculateActualCost($usage300k))->toBe('0.60000000');
});

test('estimate:parse dry-run без --profile выбирает цель маршрутизацией, а явный --profile остаётся явным', function (): void {
    $xlsxPath = sys_get_temp_dir().'/parse_estimate_'.bin2hex(random_bytes(6)).'.xlsx';
    $writer = new Writer;
    $writer->openToFile($xlsxPath);
    $writer->addRow(Row::fromValues(['№', 'Наименование', 'Ед. изм.', 'Кол-во', 'Сумма']));
    $writer->addRow(Row::fromValues(['1', 'Разработка грунта', '1000 м3', '2', '15000.00']));
    $writer->close();

    $routed = new PinnedLlmContext('openai', 'routed-account', 'v1', 'routed-model', 'route/1', ['max_output_tokens' => 4096], []);
    $profile = new RequestProfile('fixture.routed', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $pricing = new PricingSnapshot(
        currency: 'USD',
        version: 'route/1',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 128_000,
        outputMaxTokens: 4096,
        thinkingMaxTokens: 4096,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1_000_000,
        outputPerMillion: 5_000_000,
        thinkingPerMillion: 5_000_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:routed-model',
        validUntil: '2027-12-31T23:59:59Z',
    );
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($routed, 'https://api.openai.com', $pricing, '', $profile, 'fixture-secret'),
        name: 'routed',
    );
    $seen = new ArrayObject;
    $this->app->instance(AnalysisTargetSelector::class, new readonly class($routed, $seen) implements AnalysisTargetSelector
    {
        /** @param ArrayObject<int, LocalAnalysisInput> $seen */
        public function __construct(private PinnedLlmContext $context, private ArrayObject $seen) {}

        public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
        {
            return $this->context;
        }

        public function selectForLocalInput(LocalAnalysisInput $input): PinnedLlmContext
        {
            $this->seen[] = $input;

            return $this->context;
        }
    });

    try {
        $exitCode = Artisan::call('estimate:parse', ['source' => $xlsxPath, '--dry-run' => true, '--json' => true]);
        $output = Artisan::output();
        expect($exitCode)->toBe(0, $output);
        $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        expect($decoded['model'])->toBe('routed-model')
            ->and($seen)->toHaveCount(1)
            ->and($seen[0]->kind)->toBe(RepresentationKind::Text);

        $explicitExit = Artisan::call('estimate:parse', ['source' => $xlsxPath, '--profile' => 'openai', '--dry-run' => true, '--json' => true]);
        $explicitOutput = Artisan::output();
        expect($explicitExit)->toBe(0, $explicitOutput);
        $explicit = json_decode($explicitOutput, true, flags: JSON_THROW_ON_ERROR);
        expect($explicit['model'])->toBe('gpt-6-luna')
            ->and($seen)->toHaveCount(1);
    } finally {
        @unlink($xlsxPath);
    }
});

test('команда estimate:parse поддерживает gsfx и pdf в режиме dry-run по умолчанию', function (): void {
    $gsfxPath = sys_get_temp_dir().'/parse_estimate_'.bin2hex(random_bytes(6)).'.gsfx';
    $zip = new ZipArchive;
    $zip->open($gsfxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('Properties.txt', "Caption=Тестовая смета\n");
    $zip->addFromString('Data.xml', '<?xml version="1.0" encoding="utf-8"?><Document><Chapters><Chapter Caption="Раздел 1"><Position Number="1" Code="ФЕР01" Caption="Работа" Units="шт" Quantity="1" /></Chapter></Chapters></Document>');
    $zip->close();

    $pdfPath = sys_get_temp_dir().'/parse_estimate_'.bin2hex(random_bytes(6)).'.pdf';
    file_put_contents($pdfPath, "%PDF-1.4\n%stub\n");
    app()->instance(PdfPreparationTools::class, new StubPdfTools(count: 3));

    try {
        $gsfxExit = Artisan::call('estimate:parse', [
            'source' => $gsfxPath,
            '--profile' => 'openai',
            '--json' => true,
        ]);
        $gsfxDecoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        expect($gsfxExit)->toBe(0)
            ->and($gsfxDecoded['format'])->toBe('gsfx')
            ->and($gsfxDecoded['provider'])->toBe('openai');

        $pdfExit = Artisan::call('estimate:parse', [
            'source' => $pdfPath,
            '--profile' => 'openai',
            '--json' => true,
        ]);
        $pdfOutput = Artisan::output();
        expect($pdfExit)->toBe(0, $pdfOutput);
        $pdfDecoded = json_decode($pdfOutput, true, flags: JSON_THROW_ON_ERROR);

        expect($pdfDecoded['format'])->toBe('pdf')
            ->and($pdfDecoded['page_count'])->toBe(3);
    } finally {
        @unlink($gsfxPath);
        @unlink($pdfPath);
    }
});

test('команда estimate:parse в режиме live отклоняет запуск без явного --cap', function (): void {
    $gsfxPath = sys_get_temp_dir().'/parse_estimate_live_'.bin2hex(random_bytes(6)).'.gsfx';
    $zip = new ZipArchive;
    $zip->open($gsfxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('Properties.txt', "Caption=Тестовая смета\n");
    $zip->addFromString('Data.xml', '<?xml version="1.0" encoding="utf-8"?><Document><Chapters><Chapter Caption="Раздел 1"><Position Number="1" Code="ФЕР01" Caption="Работа" /></Chapter></Chapters></Document>');
    $zip->close();

    try {
        $this->artisan('estimate:parse', [
            'source' => $gsfxPath,
            '--profile' => 'openai',
            '--live' => true,
        ])
            ->assertExitCode(1);
    } finally {
        @unlink($gsfxPath);
    }
});

test('явный пробный режим исключает платный запуск даже при указанном бюджете', function (): void {
    $this->artisan('estimate:parse', [
        'source' => 'unused.pdf',
        '--dry-run' => true,
        '--live' => true,
        '--cap' => '1',
    ])->expectsOutputToContain('Выберите один режим разбора')->assertExitCode(1);
});

test('команда estimate:parse в режиме dry-run для профиля gemini компилирует thinkingLevel без ошибки кодека', function (): void {
    $gsfxPath = sys_get_temp_dir().'/parse_estimate_gemini_'.bin2hex(random_bytes(6)).'.gsfx';
    $zip = new ZipArchive;
    $zip->open($gsfxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('Properties.txt', "Caption=Тестовая смета\n");
    $zip->addFromString('Data.xml', '<?xml version="1.0" encoding="utf-8"?><Document><Chapters><Chapter Caption="Раздел 1"><Position Number="1" Code="ФЕР01" Caption="Работа" /></Chapter></Chapters></Document>');
    $zip->close();

    try {
        $exitCode = Artisan::call('estimate:parse', [
            'source' => $gsfxPath,
            '--profile' => 'gemini',
            '--dry-run' => true,
            '--json' => true,
        ]);
        $output = Artisan::output();
        expect($exitCode)->toBe(0, $output);
        $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        expect($decoded['mode'])->toBe('dry-run')
            ->and($decoded['provider'])->toBe('gemini')
            ->and($decoded['model'])->toBe('gemini-4-hydrogen')
            ->and($decoded['endpoint_url'])->toBe('https://generativelanguage.googleapis.com/v1/models/gemini-4-hydrogen:generateContent');
    } finally {
        @unlink($gsfxPath);
    }
});

test('estimate:parse dry-run для каталожной модели gpt-6.1-terra применяет множители long-context выше 272k токенов', function (): void {
    $gsfxPath = sys_get_temp_dir().'/parse_estimate_terra_'.bin2hex(random_bytes(6)).'.gsfx';
    $zip = new ZipArchive;
    $zip->open($gsfxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('Properties.txt', "Caption=Тестовая смета\n");
    $zip->addFromString('Data.xml', '<?xml version="1.0" encoding="utf-8"?><Document><Chapters><Chapter Caption="Раздел 1"><Position Number="1" Code="ФЕР01" Caption="Работа" /></Chapter></Chapters></Document>');
    $zip->close();

    try {
        $exitCode = Artisan::call('estimate:parse', [
            'source' => $gsfxPath,
            '--profile' => 'gpt-6.1-terra',
            '--dry-run' => true,
            '--json' => true,
        ]);
        $output = Artisan::output();
        expect($exitCode)->toBe(0, $output);
        $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        // 1_050_000 (> 272_000) * 1.0 USD/1M * 2.0 + 16_384 * 5.0 USD/1M * 1.5 = 2.1 + 0.12288 = 2.22288000
        expect($decoded['model'])->toBe('gpt-6.1-terra')
            ->and($decoded['budget_upper_bound']['per_call'])->toBe('2.22288000');
    } finally {
        @unlink($gsfxPath);
    }
});

test('shipped config с LLM_ANALYSIS_PROFILE=openai провиженит каталог в sync-analysis и live-резолвере estimate:parse', function (): void {
    FinancialFixtures::reset();
    $this->seed(LlmCatalogSeeder::class);
    app(PromptSeeder::class)->run();
    config([
        'llm.profiles_json' => '{}',
        'llm.analysis_profile' => 'openai',
        'llm.credentials' => ['openai' => 'fixture-openai-key'],
    ]);
    app()->forgetInstance(AnalysisConfiguration::class);
    app()->forgetInstance(AnalysisProviderConnections::class);

    $dates = DB::selectOne("SELECT (clock_timestamp()-interval '1 hour')::text AS start,(clock_timestamp()+interval '1 hour')::text AS stop");
    $this->artisan('process:sync-analysis', [
        '--period-start' => $dates->start,
        '--period-end' => $dates->stop,
        '--cap' => '5.00000000',
        '--reason' => 'Shipped catalog live check',
    ])->assertSuccessful();

    $targetId = DB::table('prc_source_targets')->where('provider_key', 'openai')->soleValue('id');
    ProxymaProviderFixtures::installTarget($targetId, 'https://api.openai.com', 'openai');

    $gsfxPath = sys_get_temp_dir().'/parse_estimate_live_cap_'.bin2hex(random_bytes(6)).'.gsfx';
    $zip = new ZipArchive;
    $zip->open($gsfxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('Properties.txt', "Caption=Тестовая смета\n");
    $zip->addFromString('Data.xml', '<?xml version="1.0" encoding="utf-8"?><Document><Chapters><Chapter Caption="Раздел 1"><Position Number="1" Code="ФЕР01" Caption="Работа" /></Chapter></Chapters></Document>');
    $zip->close();

    $exitCode = Artisan::call('estimate:parse', [
        'source' => $gsfxPath,
        '--profile' => 'openai',
        '--live' => true,
        '--stage' => 'screening',
        '--cap' => '0.01',
    ]);
    $output = Artisan::output();

    try {
        expect($exitCode)->toBe(1, $output)
            ->and($output)->toContain('Превышен --cap=');
    } finally {
        @unlink($gsfxPath);
    }
});

test('estimate:parse --profile=<model_key> переиспользует уже зарегистрированное соединение при LLM_ANALYSIS_PROFILE=openai', function (): void {
    FinancialFixtures::reset();
    $this->seed(LlmCatalogSeeder::class);
    app(PromptSeeder::class)->run();
    config([
        'llm.profiles_json' => '{}',
        'llm.analysis_profile' => 'openai',
        'llm.credentials' => ['openai' => 'fixture-openai-key'],
    ]);
    app()->forgetInstance(AnalysisConfiguration::class);
    app()->forgetInstance(AnalysisProviderConnections::class);

    $dates = DB::selectOne("SELECT (clock_timestamp()-interval '1 hour')::text AS start,(clock_timestamp()+interval '1 hour')::text AS stop");
    $this->artisan('process:sync-analysis', [
        '--period-start' => $dates->start,
        '--period-end' => $dates->stop,
        '--cap' => '5.00000000',
        '--reason' => 'Reuse existing connection context check',
    ])->assertSuccessful();

    $targetId = DB::table('prc_source_targets')->where('provider_key', 'openai')->soleValue('id');
    ProxymaProviderFixtures::installTarget($targetId, 'https://api.openai.com', 'openai');

    $gsfxPath = sys_get_temp_dir().'/parse_estimate_reuse_'.bin2hex(random_bytes(6)).'.gsfx';
    $zip = new ZipArchive;
    $zip->open($gsfxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('Properties.txt', "Caption=Тестовая смета\n");
    $zip->addFromString('Data.xml', '<?xml version="1.0" encoding="utf-8"?><Document><Chapters><Chapter Caption="Раздел 1"><Position Number="1" Code="ФЕР01" Caption="Работа" /></Chapter></Chapters></Document>');
    $zip->close();

    $exitCode = Artisan::call('estimate:parse', [
        'source' => $gsfxPath,
        '--profile' => 'gpt-6-luna',
        '--live' => true,
        '--stage' => 'screening',
        '--cap' => '0.01',
    ]);
    $output = Artisan::output();

    try {
        expect($exitCode)->toBe(1, $output)
            ->and($output)->toContain('Превышен --cap=')
            ->and($output)->not->toContain('Duplicate immutable provider connection');
    } finally {
        @unlink($gsfxPath);
    }
});

function openAiResponsesFixtureEnvelope(string $modelJson): string
{
    return json_encode([
        'id' => 'resp_'.bin2hex(random_bytes(4)),
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [
                    ['type' => 'output_text', 'text' => $modelJson],
                ],
            ],
        ],
        'usage' => [
            'input_tokens' => 120,
            'output_tokens' => 45,
            'input_tokens_details' => ['cached_tokens' => 0],
            'output_tokens_details' => ['reasoning_tokens' => 0],
        ],
    ], JSON_THROW_ON_ERROR);
}

/**
 * @return array{server: WireFixture, pdfPath: string}
 */
function setupLiveCliOpenAiFixture(string $finalPositionTotal): array
{
    FinancialFixtures::reset();
    app(LlmCatalogSeeder::class)->run();
    app(PromptSeeder::class)->run();

    $server = new WireFixture;
    $origin = CanonicalOrigin::fromUrl($server->url('/')->reveal())->value();

    Provider::query()->updateOrCreate(
        ['code' => 'openai'],
        ['driver' => 'openai', 'transport_kind' => 'direct_api', 'base_url' => $origin, 'is_active' => true],
    );

    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('acct-cli-live', 'USD', 1, null, 'cli-test', 'live cli test');
    $periodId = $finance->openPeriod('acct-cli-live', 'USD', '2026-01-01T00:00:00Z', '2027-12-31T23:59:59Z', '50.00000000');

    $profile = new RequestProfile('provider.analysis', 5, 180, 240, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
        new ProviderKey('openai'),
        [new SourceTargetDefinition('provider:openai:cli', 'provider', CanonicalOrigin::fromUrl($origin), [$profile], new OriginBudgetPolicy(600, 1, 2))],
    ));
    $targetId = (string) DB::table('prc_source_targets')->where('provider_key', 'openai')->soleValue('id');
    ProxymaProviderFixtures::installTarget($targetId, $origin, providerCode: 'openai');

    $context = new PinnedLlmContext('openai', 'acct-cli-live', 'v1', 'gpt-6-luna', 'catalog/2', ['max_output_tokens' => 4096], ['effort' => 'low']);
    $pricing = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 128_000,
        outputMaxTokens: 4096,
        thinkingMaxTokens: 4096,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1_000_000,
        outputPerMillion: 5_000_000,
        thinkingPerMillion: 5_000_000,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:gpt-6-luna:cli',
        validUntil: '2027-12-31T23:59:59Z',
    );
    app()->forgetInstance(AnalysisProviderConnections::class);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($context, $origin, $pricing, $periodId, $profile, 'sk-cli-fixture', $server->policy()),
        preferred: true,
        name: 'cli-openai-fixture',
    );

    $pdfPath = sys_get_temp_dir().'/parse_estimate_live_e2e_'.bin2hex(random_bytes(6)).'.pdf';
    file_put_contents($pdfPath, "%PDF-1.4\n%stub\n");
    app()->instance(PdfPreparationTools::class, new StubPdfTools(count: 12));

    $screeningJson = ScreeningRuntimeFixtures::raw();
    $discoveryJson = CanonicalJson::encode((new PageDiscoveryOutput(
        pages: array_map(static fn (int $p): DiscoveredPage => new DiscoveredPage($p, 1), range(0, 11)),
        ambiguous_pages: [],
    ))->toArray());

    $window1Json = CanonicalJson::encode((new PageExtractionOutputV2(
        rows: [
            new AnchoredEstimateRow(
                1,
                'page:0:line:0',
                0,
                new EstimateRow(0, RowType::Item, 'Позиция окна 1', unit: 'шт', quantity: '1', unit_price_curr: '100.00', total_price_curr: '100.00', source_position_number: '1'),
            ),
        ],
        totals: [],
        covered_pages: range(0, 9),
        estimate_number: 'ЛСР-CLI-01',
    ))->toArray());

    $window2Json = CanonicalJson::encode((new PageExtractionOutputV2(
        rows: [
            new AnchoredEstimateRow(
                1,
                'page:10:line:0',
                10,
                new EstimateRow(1_000_000, RowType::Item, 'Позиция окна 2', unit: 'шт', quantity: '2', unit_price_curr: '100.00', total_price_curr: '200.00', source_position_number: '2'),
            ),
        ],
        totals: [
            new FlatTotalNode(1, 'pos_total', null, 'page:11:line:0', 'Итого по позициям', $finalPositionTotal),
        ],
        covered_pages: [10, 11],
        estimate_number: 'ЛСР-CLI-01',
    ))->toArray());

    foreach ([$screeningJson, $discoveryJson, $window1Json, $window2Json] as $payload) {
        $server->respond('/v1/responses', openAiResponsesFixtureEnvelope($payload), 200, ['Content-Type' => 'application/json'], method: 'POST', recordBody: true);
    }

    return ['server' => $server, 'pdfPath' => $pdfPath];
}

test('estimate:parse --live проходит AnalysisProviderSendGate до settlement и сшивает многооконную смету', function (): void {
    ['server' => $server, 'pdfPath' => $pdfPath] = setupLiveCliOpenAiFixture('300.00');

    try {
        $exitCode = Artisan::call('estimate:parse', [
            'source' => $pdfPath,
            '--profile' => 'cli-openai-fixture',
            '--live' => true,
            '--stage' => 'all',
            '--cap' => '25.00',
            '--json' => true,
        ]);
        $output = Artisan::output();
        expect($exitCode)->toBe(0, $output);
        $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        expect($decoded['mode'])->toBe('live')
            ->and($decoded['provider'])->toBe('openai')
            ->and($decoded['model'])->toBe('gpt-6-luna')
            ->and($decoded['estimates'])->toHaveCount(1)
            ->and($decoded['estimates'][0]['estimate_number'])->toBe('ЛСР-CLI-01')
            ->and($decoded['estimates'][0]['rows'])->toHaveCount(2)
            ->and($decoded['estimates'][0]['totals'])->toHaveCount(1)
            ->and($decoded['estimates'][0]['totals'][0]['value'])->toBe('300.00')
            ->and($server->receipts())->toHaveCount(4);

        expect(DB::table('prc_analysis_runs')->count())->toBe(1)
            ->and(DB::table('prc_analysis_windows')->where('state', 'complete')->count())->toBe(2)
            ->and(DB::table('prc_analysis_chunks')->count())->toBe(2)
            ->and(DB::table('prc_analysis_llm_requests')->count())->toBe(4)
            ->and(DB::table('prc_analysis_llm_requests')->where('recovery_active', true)->count())->toBe(0)
            ->and(DB::table('llm_provider_calls')->where('outcome', 'success')->count())->toBe(4)
            ->and(DB::table('llm_budget_reservations')->whereNotNull('settled_amount')->count())->toBe(4);
    } finally {
        $server->stop();
        @unlink($pdfPath);
    }
});

test('estimate:parse --live фиксирует grand_total_mismatch, когда финальный итог расходится с суммой позиций ранних окон', function (): void {
    ['server' => $server, 'pdfPath' => $pdfPath] = setupLiveCliOpenAiFixture('999.00');

    try {
        $exitCode = Artisan::call('estimate:parse', [
            'source' => $pdfPath,
            '--profile' => 'cli-openai-fixture',
            '--live' => true,
            '--stage' => 'all',
            '--cap' => '25.00',
            '--json' => true,
        ]);
        $output = Artisan::output();
        $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        expect($exitCode)->toBe(0, $output)
            ->and($decoded['verification']['status'] ?? null)->toBe('arithmetic_discrepancy_flagged')
            ->and($decoded['verification']['diagnostic_codes'] ?? [])->toContain('grand_total_mismatch')
            ->and($decoded['verification']['delta'] ?? null)->toBe('699.00')
            ->and($decoded['verification']['reask_reason'] ?? null)->toBe('discrepancy_ratio_exceeded')
            ->and($decoded['verification']['reask_decision']['should_reask'] ?? null)->toBeFalse()
            ->and($server->receipts())->toHaveCount(4);
    } finally {
        $server->stop();
        @unlink($pdfPath);
    }
});

test('estimate:parse --live --stage=screening фиксирует авторизацию стадии/лимита и закрывает все CLI work-записи', function (): void {
    ['server' => $server, 'pdfPath' => $pdfPath] = setupLiveCliOpenAiFixture('300.00');

    try {
        $exitCode = Artisan::call('estimate:parse', [
            'source' => $pdfPath,
            '--profile' => 'cli-openai-fixture',
            '--live' => true,
            '--stage' => 'screening',
            '--cap' => '12.50',
            '--json' => true,
        ]);
        $output = Artisan::output();
        expect($exitCode)->toBe(0, $output);

        $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        expect($decoded['mode'] ?? null)->toBe('live')
            ->and($decoded['estimates'] ?? null)->toBe([])
            ->and($server->receipts())->toHaveCount(1);

        $authSetting = DB::table('prc_analysis_run_states')->where('namespace', 'cli_live_authorization')->first();
        expect($authSetting)->not->toBeNull();
        $authPayload = json_decode((string) $authSetting->payload, true, flags: JSON_THROW_ON_ERROR);
        expect($authPayload['stage'] ?? null)->toBe('screening')
            ->and((string) ($authPayload['cap_usd'] ?? ''))->toBe('12.50000000')
            ->and((string) DB::table('prc_analysis_runs')->value('requested_reason'))->toContain('stage=screening cap=12.50')
            ->and(DB::table('prc_process_work')->whereNotIn('state', ['succeeded', 'cancelled', 'failed'])->count())->toBe(0)
            ->and(DB::table('prc_process_work')->whereNotNull('lease_until')->count())->toBe(0);
    } finally {
        $server->stop();
        @unlink($pdfPath);
    }
});

test('estimate:parse --live отклоняет превышение CLI --cap на допуске и очищает work-записи в finally', function (): void {
    ['server' => $server, 'pdfPath' => $pdfPath] = setupLiveCliOpenAiFixture('300.00');

    try {
        $exitCode = Artisan::call('estimate:parse', [
            'source' => $pdfPath,
            '--profile' => 'cli-openai-fixture',
            '--live' => true,
            '--stage' => 'all',
            '--cap' => '0.0001',
            '--json' => true,
        ]);
        $output = Artisan::output();

        expect($exitCode)->toBe(1, $output)
            ->and(DB::table('prc_process_work')->whereNotIn('state', ['succeeded', 'cancelled', 'failed'])->count())->toBe(0)
            ->and(DB::table('prc_process_work')->whereNotNull('lease_until')->count())->toBe(0);
    } finally {
        $server->stop();
        @unlink($pdfPath);
    }
});

test('ParseEstimateCommand::verifyExtractedChunks сшивает перекрывающиеся окна через ChunkStitcher, маппит все поля и запускает ReaskPolicy', function (): void {
    $command = app(ParseEstimateCommand::class);
    $method = new ReflectionMethod(ParseEstimateCommand::class, 'verifyExtractedChunks');

    // Окно 0 ([0..2]) и окно 1 ([1..3]) разделяют общую страницу 1 (row_index=100001).
    // Без ChunkStitcher позиция на странице 1 задвоилась бы (500 + 500 + 500 + 300 = 1800 != 1300)!
    $chunk0 = [
        'rows' => [
            [
                'estimate_ordinal' => 1,
                'page_index' => 0,
                'source_anchor' => 'page:0:line:1',
                'row' => [
                    'row_index' => 1,
                    'row_type' => 'item',
                    'name' => 'Позиция 1 (стр. 0)',
                    'unit' => 'шт',
                    'quantity' => '1',
                    'unit_price_curr' => '500.00',
                    'total_price_curr' => '500.00',
                    'attributes' => [
                        'is_deductible' => false,
                        'modifiers' => [['name' => 'К=1.00', 'code' => 'К=1.00', 'value' => '1.00', 'kind' => 'correction']],
                    ],
                ],
            ],
            [
                'estimate_ordinal' => 1,
                'page_index' => 1,
                'source_anchor' => 'page:1:line:1',
                'row' => [
                    'row_index' => 100001,
                    'row_type' => 'item',
                    'name' => 'Общая позиция на overlap-странице 1',
                    'unit' => 'шт',
                    'quantity' => '1',
                    'unit_price_curr' => '500.00',
                    'total_price_curr' => '500.00',
                    'attributes' => [
                        'equipment_transport_cost' => '0.00',
                        'equipment_zsr_cost' => '0.00',
                    ],
                ],
            ],
        ],
        'totals' => [],
        'covered_pages' => [0, 1],
    ];

    $chunk1 = [
        'rows' => [
            [
                'estimate_ordinal' => 1,
                'page_index' => 1,
                'source_anchor' => 'page:1:line:1',
                'row' => [
                    'row_index' => 100001,
                    'row_type' => 'item',
                    'name' => 'Общая позиция на overlap-странице 1',
                    'unit' => 'шт',
                    'quantity' => '1',
                    'unit_price_curr' => '500.00',
                    'total_price_curr' => '500.00',
                    'attributes' => [
                        'equipment_transport_cost' => '0.00',
                        'equipment_zsr_cost' => '0.00',
                    ],
                ],
            ],
            [
                'estimate_ordinal' => 1,
                'page_index' => 2,
                'source_anchor' => 'page:2:line:1',
                'row' => [
                    'row_index' => 200001,
                    'row_type' => 'item',
                    'name' => 'Позиция 3 (стр. 2)',
                    'unit' => 'шт',
                    'quantity' => '1',
                    'unit_price_curr' => '300.00',
                    'total_price_curr' => '300.00',
                ],
            ],
        ],
        'totals' => [
            [
                'node_id' => 't_grand',
                'parent_id' => null,
                'label' => 'Всего по смете',
                'kind' => 'grand_total',
                'rate' => null,
                'value' => '1300.00',
                'chapter_number' => null,
                'estimate_ordinal' => 1,
                'page_index' => 2,
                'source_anchor' => 'page:2:line:2',
            ],
        ],
        'covered_pages' => [1, 2],
    ];

    $manifest = new PageSourceManifest(
        ContentHash::of('cli-stitch-test'),
        3,
        [
            'page:0' => 0,
            'page:1' => 1,
            'page:2' => 2,
            'page:0:line:1' => 0,
            'page:1:line:1' => 1,
            'page:2:line:1' => 2,
            'page:2:line:2' => 2,
        ],
        [],
    );

    $stitchedResult = $method->invoke(
        $command,
        [$chunk0, $chunk1],
        ['estimate_type' => 'local_estimate', 'tax_regime' => 'vat_exempt_no_compensation', 'unit_scale_rub' => 1],
        $manifest,
        [new PageRange(0, 2), new PageRange(1, 3)],
        null,
        '1.00',
    );
    expect($stitchedResult['status'])->toBe('valid')
        ->and($stitchedResult['rows_count'])->toBe(3)
        ->and($stitchedResult['reask_decision']['should_reask'])->toBeFalse();

    // Проверка передачи VOR / KS-3 / ReaskPolicy: КС-3 с нарушением баланса col6=300 vs footer=350 (<= 35%) активирует ReaskPolicy!
    $ks3Chunk = [
        'passport' => [
            'estimate_type' => 'ks3',
            'tax_regime' => 'vat_exempt_no_compensation',
            'frsn_date' => '2026-10-20',
            'unit_scale_rub' => 1,
        ],
        'total_amount' => '350.00',
        'rows' => [
            [
                'estimate_ordinal' => 1,
                'page_index' => 0,
                'source_anchor' => 'page:0:line:1',
                'row' => [
                    'row_index' => 1,
                    'row_type' => 'item',
                    'name' => 'Позиция КС-3',
                    'attributes' => [
                        'amount_since_start' => '1000.00',
                        'amount_since_year_start' => '700.00',
                        'amount_reporting_period' => '300.00',
                    ],
                ],
            ],
        ],
        'totals' => [
            [
                'node_id' => 't1',
                'parent_id' => null,
                'label' => 'Итого без НДС',
                'kind' => 'subtotal_no_vat',
                'rate' => null,
                'value' => '350.00',
                'chapter_number' => null,
                'estimate_ordinal' => 1,
                'page_index' => 0,
                'source_anchor' => 'page:0:line:2',
            ],
        ],
        'covered_pages' => [0],
    ];
    $ks3Notes = $method->invoke($command, [$ks3Chunk], null, null, null, null, '1.00', 0, '0.00000000', '0.10000000');
    expect($ks3Notes['non_additive_with_estimates'] ?? null)->toBeTrue()
        ->and($ks3Notes['diagnostic_codes'])->toContain('ks3_period_balance_violation')
        ->and($ks3Notes['reask_decision']['should_reask'])->toBeTrue()
        ->and($ks3Notes['reask_decision']['prompt_step'])->toBe('extraction:repair');
});

test('ParseEstimateCommand сохраняет точную BCMath шкалу --cap, заменяет только целевое окно 2 и финализирует summary на всех аварийных выходах', function (): void {
    // 1. Точный BCMath парсинг --cap=99999999.12345678 без потери знаков через float:
    $exactCap = '99999999.12345678';
    $parsedCap = EstimateBcMath::parse($exactCap);
    expect($parsedCap)->toBe('99999999.12345678')
        ->and(bcadd($parsedCap, '0', 8))->toBe('99999999.12345678');

    // 2. Конвертация 1-based PageRange -> 0-based строго 1 раз и точечная замена только окна 2:
    $command = app(ParseEstimateCommand::class);
    $resolveRange = (new ReflectionClass($command))->getMethod('resolveRepairRange');
    $resolveRange->setAccessible(true);
    $applyRepaired = (new ReflectionClass($command))->getMethod('applyRepairedChunk');
    $applyRepaired->setAccessible(true);

    $window1 = new PageRange(0, 2);
    $window2 = new PageRange(2, 4);
    $targetInWindow2 = (new SectionRepairTarget(
        sectionId: 'Раздел 2',
        pageRange: '3-4',
        missingPositionNumbers: [],
        declaredSubtotal: '200.00',
        computedSubtotal: '150.00',
        delta: '-50.00',
        estimateOrdinal: 1,
        sectionIdentity: 'estimate:1:Раздел 2',
        pageStart: 3,
        pageEnd: 4,
    ))->toArray();

    $selectedRange = $resolveRange->invoke($command, [$targetInWindow2], [$window1, $window2]);
    expect($selectedRange)->toEqual($window2);

    $updatedChunks = $applyRepaired->invoke(
        $command,
        [['rows' => [['name' => 'window-1-untouched']]], ['rows' => [['name' => 'window-2-broken']]]],
        [$window1, $window2],
        $selectedRange,
        ['rows' => [['name' => 'window-2-repaired']]],
    );
    expect($updatedChunks[0]['rows'][0]['name'])->toBe('window-1-untouched')
        ->and($updatedChunks[1]['rows'][0]['name'])->toBe('window-2-repaired');

    // 3. Финализация CLI summary на аварийных выходах (cap / send denied / failed receipt / invalid repair response):
    $finalizeSummary = (new ReflectionClass($command))->getMethod('finalizeTerminalCliSummary');
    $finalizeSummary->setAccessible(true);
    $initialStaleSummary = [
        'status' => 'arithmetic_discrepancy_flagged',
        'reask_attempts' => 0,
        'reask_reason' => 'repair_target_approved',
        'reask_decision' => [
            'should_reask' => true,
            'reason' => 'repair_target_approved',
        ],
    ];
    foreach (['live_cap_exceeded', 'repair_send_denied', 'repair_receipt_failed', 'repair_response_invalid'] as $idx => $reason) {
        $finalized = $finalizeSummary->invoke($command, $initialStaleSummary, $idx, '0.05000000', $reason);
        expect($finalized['status'])->toBe('arithmetic_discrepancy_flagged')
            ->and($finalized['reask_attempts'])->toBe($idx)
            ->and($finalized['reask_reason'])->toBe($reason)
            ->and($finalized['cumulative_reask_cost_usd'])->toBe('0.05000000')
            ->and($finalized['reask_decision']['should_reask'])->toBeFalse()
            ->and($finalized['reask_decision']['reason'])->toBe($reason);
    }

    // 4. Строка с ошибочной арифметикой при валидной структуре НЕ падает как InvalidSemantics,
    //    проходит semantic validator и доходит до ReaskPolicy / flagged status:
    $verifyChunks = (new ReflectionClass($command))->getMethod('verifyExtractedChunks');
    $verifyChunks->setAccessible(true);
    $badArithChunk = [
        'rows' => [[
            'estimate_ordinal' => 1,
            'page_index' => 0,
            'source_anchor' => 'page:0:line:1',
            'row' => [
                'row_index' => 1,
                'row_type' => 'item',
                'name' => 'Позиция с неверной суммой',
                'unit' => 'шт',
                'quantity' => '2',
                'unit_price_curr' => '500.00',
                'total_price_curr' => '900.00', // 2 * 500 = 1000 != 900
                'source_location' => 'page:0:line:1',
            ],
        ]],
        'totals' => [
            ['node_id' => 't1', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_anchor' => 'page:0:line:2', 'page_index' => 0, 'estimate_ordinal' => 1],
        ],
        'covered_pages' => [0],
    ];
    $semValidator = new ExtractionSemanticValidator(
        expected: new PageRange(0, 1),
        estimateOrdinal: 1,
        sourceAnchors: ['page:0:line:1' => 0, 'page:0:line:2' => 0],
        checkPositionTotals: true,
        arithmetic: new ExtractionArithmeticPolicy('0.01', '0.01'),
    );
    $pageOut = PageExtractionOutput::from($badArithChunk);
    expect($semValidator->errors($pageOut))->toBe([])
        ->and($semValidator->warnings($pageOut))->toContain('totals_arithmetic');

    $afterRepairExhausted = $verifyChunks->invoke(
        $command,
        [$badArithChunk],
        ['tax_regime' => 'vat_exempt_no_compensation', 'unit_scale_rub' => 1],
        null,
        [new PageRange(0, 1)],
        null,
        '1.00',
        1,
        '0.10000000',
        '0.10000000',
    );
    expect($afterRepairExhausted['status'])->toBe('arithmetic_discrepancy_flagged')
        ->and($afterRepairExhausted['reask_reason'])->toBe('reask_exhausted')
        ->and($afterRepairExhausted['reask_decision']['should_reask'])->toBeFalse();
});
