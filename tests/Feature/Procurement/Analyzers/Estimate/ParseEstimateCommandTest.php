<?php

declare(strict_types=1);

use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use Database\Seeders\LlmCatalogSeeder;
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
});

test('команда estimate:parse в режиме dry-run компилирует wire-запрос для openai без исходящих HTTP-вызовов', function (): void {
    $xlsxPath = sys_get_temp_dir().'/parse_estimate_'.bin2hex(random_bytes(6)).'.xlsx';
    $writer = new Writer;
    $writer->openToFile($xlsxPath);
    $writer->addRow(Row::fromValues(['№', 'Код', 'Наименование', 'Ед. изм.', 'Кол-во', 'Сумма']));
    $writer->addRow(Row::fromValues(['1', 'ФЕР01-01-001', 'Разработка грунта', '1000 м3', '2', '15000.00']));
    $writer->close();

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
            ->and($decoded['endpoint_url'])->toBe('https://api.openai.com/v1/chat/completions')
            ->and($decoded['auth_header_scheme'])->toBe('Authorization: Bearer ***')
            ->and($decoded['window_plan']['window_count'])->toBeGreaterThanOrEqual(1)
            ->and($decoded['budget_upper_bound']['currency'])->toBe('USD');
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
