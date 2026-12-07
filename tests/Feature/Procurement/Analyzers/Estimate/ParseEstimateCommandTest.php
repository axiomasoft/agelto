<?php

declare(strict_types=1);

use App\Console\Commands\Procurement\Analyzers\Estimate\ParseEstimateCommand;
use App\Dto\Llm\Requests\GenerationResponse;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Llm\Requests\ProviderUsage;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Services\Llm\Contracts\ProviderWireCodec;
use App\Services\Llm\Execution\ProviderCodecs;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Execution\ProviderWireRequest;
use App\Services\Llm\Providers\OpenAiResponsesClient;
use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use Database\Seeders\LlmCatalogSeeder;
use Database\Seeders\PromptSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\ProxymaProviderFixtures;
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
    $terra = $resolver->invoke($command, 'gpt-6.1-terra');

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
