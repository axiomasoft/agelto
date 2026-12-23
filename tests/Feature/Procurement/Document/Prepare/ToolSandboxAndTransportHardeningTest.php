<?php

declare(strict_types=1);

use App\Dto\Procurement\Parsing\Primitives\RegexPattern;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Enums\Procurement\Parsing\AutoHealMode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Models\Procurement\Platform\Platform;
use App\Services\Procurement\Document\Download\DownloadContext;
use App\Services\Procurement\Parsing\Healing\ParsingRuleAutoHealer;
use App\Services\Procurement\Parsing\ParsingRuleManager;
use App\Services\Procurement\Parsing\Validation\SafeRegex;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Screening\PdfPageSlicer;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Time\Monotonic;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\SQLiteConnection;
use Proxyma\Application\Execution\ProxyResolver;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Execution\ProxyDestination;
use Proxyma\Domain\Execution\ResponseProfile;
use Proxyma\Domain\Execution\SealedWire;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Http\CurlTransferState;
use Proxyma\Infrastructure\Http\DnsResolver;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;

test('tool_supervisor.py блокирует запись в /dev/shm, socket(AF_NETLINK), чтение /proc/<ppid>/environ и запрещённый --ro-dir', function (): void {
    $dir = storage_path('app/testing/phase3-sbx-'.bin2hex(random_bytes(6)));
    mkdir($dir, 0700, true);
    $probe = $dir.'/probe.py';
    file_put_contents($probe, <<<'PY'
import os, socket, sys

results = {}

# 1. /dev/shm write blocked
try:
    p = f"/dev/shm/agelto_probe_{os.getpid()}"
    with open(p, "w") as f:
        f.write("x")
    os.unlink(p)
    results["shm"] = "ALLOWED"
except PermissionError:
    results["shm"] = "BLOCKED"

# 2. AF_NETLINK socket blocked
try:
    s = socket.socket(socket.AF_NETLINK, socket.SOCK_RAW)
    s.close()
    results["netlink"] = "ALLOWED"
except PermissionError:
    results["netlink"] = "BLOCKED"

# 3. /proc/<ppid>/environ blocked
ppid = os.getppid()
try:
    with open(f"/proc/{ppid}/environ", "rb") as f:
        f.read(16)
    results["environ"] = "ALLOWED"
except PermissionError:
    results["environ"] = "BLOCKED"

print(results["shm"], results["netlink"], results["environ"])
PY);

    try {
        $stdout = (new BoundedToolProcess)->run(
            command: ['python3', $probe],
            directory: $dir,
            execution: null,
            deadline: Monotonic::seconds() + 10.0,
            roDirs: [base_path('app')],
        );
        expect(trim($stdout))->toBe('BLOCKED BLOCKED BLOCKED');

        $rejected = null;
        try {
            (new BoundedToolProcess)->run(
                command: ['python3', '-c', 'print("nope")'],
                directory: $dir,
                execution: null,
                deadline: Monotonic::seconds() + 10.0,
                roDirs: ['/run'],
            );
        } catch (ToolFailed $e) {
            $rejected = $e;
        }
        expect($rejected)->toBeInstanceOf(ToolFailed::class)
            ->and($rejected?->reason)->toBe('invalid_ro_dir');
    } finally {
        @unlink($probe);
        @rmdir($dir);
    }
});

test('PdfPageSlicer, TextGridRenderer и SpreadsheetPdfConverter выполняются внутри BoundedToolProcess', function (): void {
    $slicer = new PdfPageSlicer;
    $pdfInput = resource_path('corpus/estimates/samples/EST-PDF-PAGES-001.pdf');
    expect($slicer->pageCount($pdfInput))->toBe(10);
    $sliced = $slicer->slice($pdfInput, 2);
    try {
        expect($slicer->pageCount($sliced))->toBe(2);
    } finally {
        @unlink($sliced);
    }

    $xlsxInput = resource_path('corpus/estimates/samples/EST-XLSX-GRID-001.xlsx');
    $rendered = app(TextGridRenderer::class)->render($xlsxInput, 'xlsx');
    expect($rendered)->toBeArray()
        ->and($rendered['sheets'])->toBeGreaterThanOrEqual(1);

    $dir = storage_path('app/testing/phase3-xlsx-'.bin2hex(random_bytes(6)));
    mkdir($dir, 0700, true);
    $pdfOut = $dir.'/out.pdf';
    try {
        $tools = new BoundedToolProcess;
        $source = $tools->inputPath($xlsxInput);
        $tools->inWorkspace('phase3_xlsx_', function (string $workDir) use ($tools, $source, $pdfOut): void {
            $workOut = $workDir.'/output.pdf';
            $script = 'require $argv[1]; exit(\App\Services\Procurement\Prepare\Tools\SpreadsheetPdfConverter::convertFile($argv[2], $argv[3], 20000) ? 0 : 1);';
            $tools->run(
                command: [
                    PHP_BINARY,
                    '-d', 'allow_url_fopen=0',
                    '-d', 'memory_limit=512M',
                    '-r', $script,
                    '--',
                    base_path('vendor/autoload.php'),
                    $source,
                    $workOut,
                ],
                directory: $workDir,
                execution: null,
                deadline: Monotonic::seconds() + 30.0,
                inputPath: $source,
                roDirs: [base_path('app'), base_path('vendor')],
            );
            $tools->copyOutput($workOut, $pdfOut);
        });
        expect((string) file_get_contents($pdfOut))->toStartWith('%PDF');
    } finally {
        @unlink($pdfOut);
        @rmdir($dir);
    }
});

test('PhysicalHttpTransport относит CONNECT 502/503/504 к ProxyConnect, CURLE_SSL_CONNECT_ERROR (verify=0) к Connect, а ProxyResolver блокирует RFC 9637/9780/6890 адреса', function (): void {
    $transport = app(PhysicalTransport::class);
    expect($transport)->toBeInstanceOf(PhysicalHttpTransport::class);
    $method = new ReflectionMethod($transport, 'classifyFailure');

    $wire = (new ReflectionClass(SealedWire::class))->newInstanceWithoutConstructor();
    $proxy = (new ReflectionClass(ProxyDestination::class))->newInstanceWithoutConstructor();
    $wireRef = new ReflectionProperty(SealedWire::class, 'proxy');
    $wireRef->setValue($wire, $proxy);

    $directWire = (new ReflectionClass(SealedWire::class))->newInstanceWithoutConstructor();
    $wireRef->setValue($directWire, null);

    $state = new CurlTransferState(new ResponseProfile, app(ConnectionScope::class), 65536);

    foreach ([502, 503, 504] as $proxyStatus) {
        expect($method->invoke($transport, $state, $wire, null, CURLE_RECV_ERROR, $proxyStatus))
            ->toBe(TransportFailure::ProxyConnect);
    }
    expect($method->invoke($transport, $state, $wire, null, CURLE_RECV_ERROR, 200))
        ->toBe(TransportFailure::Connect);

    expect($method->invoke($transport, $state, $directWire, null, CURLE_SSL_CONNECT_ERROR, 0, 0))
        ->toBe(TransportFailure::Connect)
        ->and($method->invoke($transport, $state, $wire, null, CURLE_SSL_CONNECT_ERROR, 200, 0))
        ->toBe(TransportFailure::Connect)
        ->and($method->invoke($transport, $state, $wire, null, CURLE_SSL_CONNECT_ERROR, 0, 0))
        ->toBe(TransportFailure::ProxyConnect)
        ->and($method->invoke($transport, $state, $directWire, null, CURLE_SSL_CONNECT_ERROR, 0, 20))
        ->toBe(TransportFailure::Tls);

    $noTxScope = new ConnectionScope(new SQLiteConnection(new PDO('sqlite::memory:')), app(DatabaseTransactionsManager::class));

    foreach (['3fff::1', '100:0:0:1::1', '2001::1'] as $deniedIp) {
        $resolver = new ProxyResolver(new DnsResolver($noTxScope, static fn (): array => [$deniedIp]));
        $endpoint = new Endpoint(Uuid::random(), TenantKey::system(), ProxyProtocol::Http, 'proxy.example.test', 8080);
        expect(fn () => $resolver->validatedAddress($endpoint, 500))
            ->toThrow(RuntimeException::class, 'Proxy address denied.');
    }
});

test('без немедленной эскалации в браузер DownloadHandler переводит Anubis HTML в Defer(TargetCooldown), а не в вечный PolicyReview', function (): void {
    ProxymaFixtures::clean();
    // Immediate browser escalation is the default and is covered in DownloadHandlerTest.
    $settings = app(DocumentAcquisitionSettings::class);
    $settings->eis_anubis_immediate_browser_fallback = false;
    app()->instance(DocumentAcquisitionSettings::class, $settings);
    $definition = app(PlatformRegistry::class)->get(new PlatformCode('eis'));
    $policy = DownloadContext::acquisitionSettings($definition);
    expect($policy['challengeImmediate'])->toBeFalse();
    $wire = new WireFixture;
    try {
        $wire->respond('/document', '<!doctype html><html><head><title>Making sure you\'re not a bot!</title></head><body><script id="anubis_challenge"></script></body></html>', status: 200, headers: ['Content-Type' => 'text/html; charset=utf-8']);
        $f = new DownloadFixtures($wire);
        [$input, , $context] = $f->running();
        ProxymaCallerFixtures::install($wire);

        $outcome = $f->handler(ProxymaCallerFixtures::gate($f->network->routeId->value), acquisitionSettings: $policy)
            ->execute($input, $context);
        expect($outcome)->toBeInstanceOf(StageDeferred::class)
            ->and($outcome->reason)->toBe(DeferralReason::TargetCooldown);
    } finally {
        $wire->stop();
        ProxymaFixtures::clean();
    }
});

test('SafeRegex применяет встроенные лимиты PCRE2 без мутации ini_get', function (): void {
    $beforeBacktrack = ini_get('pcre.backtrack_limit');
    $beforeRecursion = ini_get('pcre.recursion_limit');

    $pattern = RegexPattern::fromString('/(?<code_num>\d+)-([a-z]+)/u', 2);
    $matches = [];
    expect(SafeRegex::match($pattern, '123-abc', $matches))->toBeTrue()
        ->and($matches['code_num'])->toBe('123')
        ->and($matches[2])->toBe('abc')
        ->and(SafeRegex::replace($pattern, '$1:$2', '123-abc'))->toBe('123:abc')
        ->and(ini_get('pcre.backtrack_limit'))->toBe($beforeBacktrack)
        ->and(ini_get('pcre.recursion_limit'))->toBe($beforeRecursion);
});

test('ParsingRuleAutoHealer отклоняет Anubis и 503 страницы при поиске кандидатов', function (): void {
    $platform = Platform::factory()->create();
    $manager = app(ParsingRuleManager::class);
    $healer = app(ParsingRuleAutoHealer::class);

    $active = $manager->publish(
        platformId: $platform->id,
        stage: StageCode::Detail,
        rules: [
            'format' => 'html',
            'dom' => [
                'section_selectors' => ['common_info' => ['.info-section']],
                'field_rows_selectors' => ['.info-row'],
                'label_selectors' => ['.info-label'],
                'value_selectors' => ['.info-value'],
            ],
            'documents' => [
                'container_selectors' => ['.docs'],
                'item_selectors' => ['.doc-item'],
                'title_selectors' => ['a'],
                'url_selectors' => ['a'],
            ],
            'event_journal' => [
                'row_selectors' => ['.events tr'],
                'date_selectors' => ['td.d'],
                'description_selectors' => ['td.t'],
                'classifications' => [],
            ],
        ],
        changeSummary: 'Initial detail',
        autoHealMode: AutoHealMode::Propose,
    );
    $ruleSet = $active->ruleSet->fresh();

    $anubisHtml = '<html><head><title>Making sure you\'re not a bot!</title></head><body><script id="anubis_challenge"></script><a href="/filestore/1">doc</a></body></html>';
    $maintenanceHtml = '<html><body><h1>503 Service Temporarily Unavailable</h1></body></html>';

    expect($healer->discoverCandidates($ruleSet, $anubisHtml, 'documents'))->toBeNull()
        ->and($healer->discoverCandidates($ruleSet, $maintenanceHtml, 'documents'))->toBeNull();
});
