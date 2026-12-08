<?php

declare(strict_types=1);

use App\Dto\Procurement\Health\PlatformCertificateStatus;
use App\Dto\Procurement\Network\AdapterValidation\AdapterValidatedInput;
use App\Dto\Procurement\Network\AdapterValidation\AdapterValidationCall;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\TrafficClass;
use App\Models\Procurement\Platform\Platform;
use App\Services\Platforms\Eis\EisDefinition;
use App\Services\Procurement\Health\PlatformCertificateCheck;
use App\Services\Procurement\Network\Contracts\StandaloneOutbound;
use App\Services\Procurement\Process\Diagnostics\ProcessDiagnosticsInspector;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Proxyma\Contracts\Bindings\BindingCommands;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Tests\Support\ProcessCore\Http\CallerFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\StandaloneBusinessNetwork;

test('inspect отчитывается о 60d WARNING (05.01.2027) и 14d CRITICAL (20.02.2027) до стопа 06.03.2027 с точными UTC-границами', function (): void {
    $health = app(PlatformCertificateCheck::class);

    // 2027-01-04 12:00:00 UTC -> still 61 calendar days before 2027-03-06 -> still OK (no warning yet)
    $beforeWarn = $health->inspect('eis', warnDays: 60, criticalDays: 14, now: new DateTimeImmutable('2027-01-04T12:00:00Z'));
    $subCa2022Before = collect($beforeWarn)->firstWhere('fingerprintSha256', 'bbbde2103e790b999ec62bd03cf625a5a2e7c316e10afe6a490eedead8b3fd9b');
    expect($subCa2022Before)->toBeInstanceOf(PlatformCertificateStatus::class)
        ->and($subCa2022Before->daysRemaining)->toBe(61)
        ->and($subCa2022Before->expiringSoon)->toBeFalse()
        ->and($subCa2022Before->critical)->toBeFalse()
        ->and($subCa2022Before->expired)->toBeFalse()
        ->and($subCa2022Before->serialNumber)->not->toBe('')
        ->and($subCa2022Before->keyAlgorithm)->toStartWith('RSA-');

    $subCa2024 = collect($beforeWarn)->firstWhere('fingerprintSha256', '2155785036c900dbb5f1bb2a1569c80c55595bd6bf94867a29bbddbc7d88a3f2');
    expect($subCa2024)->toBeInstanceOf(PlatformCertificateStatus::class)
        ->and($subCa2024->serialNumber)->not->toBe('')
        ->and($subCa2024->serialNumber)->not->toBe($subCa2022Before->serialNumber);

    // 2027-01-05 00:00:00 UTC -> 60 days -> WARNING
    $warn = $health->inspect('eis', warnDays: 60, criticalDays: 14, now: new DateTimeImmutable('2027-01-05T00:00:00Z'));
    $subCa2022Warn = collect($warn)->firstWhere('fingerprintSha256', 'bbbde2103e790b999ec62bd03cf625a5a2e7c316e10afe6a490eedead8b3fd9b');
    expect($subCa2022Warn->daysRemaining)->toBe(60)
        ->and($subCa2022Warn->expiringSoon)->toBeTrue()
        ->and($subCa2022Warn->critical)->toBeFalse()
        ->and($subCa2022Warn->expired)->toBeFalse();

    // 2027-02-19 12:00:00 UTC -> 15 calendar days -> still WARNING, NOT CRITICAL
    $dayBeforeCritical = $health->inspect('eis', warnDays: 60, criticalDays: 14, now: new DateTimeImmutable('2027-02-19T12:00:00Z'));
    $subCa2022BeforeCrit = collect($dayBeforeCritical)->firstWhere('fingerprintSha256', 'bbbde2103e790b999ec62bd03cf625a5a2e7c316e10afe6a490eedead8b3fd9b');
    expect($subCa2022BeforeCrit->daysRemaining)->toBe(15)
        ->and($subCa2022BeforeCrit->expiringSoon)->toBeTrue()
        ->and($subCa2022BeforeCrit->critical)->toBeFalse()
        ->and($subCa2022BeforeCrit->expired)->toBeFalse();

    // 2027-02-20 00:00:00 UTC -> 14 days -> CRITICAL
    $critical = $health->inspect('eis', warnDays: 60, criticalDays: 14, now: new DateTimeImmutable('2027-02-20T00:00:00Z'));
    $subCa2022Critical = collect($critical)->firstWhere('fingerprintSha256', 'bbbde2103e790b999ec62bd03cf625a5a2e7c316e10afe6a490eedead8b3fd9b');
    expect($subCa2022Critical->daysRemaining)->toBe(14)
        ->and($subCa2022Critical->expiringSoon)->toBeTrue()
        ->and($subCa2022Critical->critical)->toBeTrue()
        ->and($subCa2022Critical->expired)->toBeFalse();

    // After 2027-03-06 11:25:19 UTC -> expired
    $expired = $health->inspect('eis', warnDays: 60, criticalDays: 14, now: new DateTimeImmutable('2027-03-06T12:00:00Z'));
    $subCa2022Expired = collect($expired)->firstWhere('fingerprintSha256', 'bbbde2103e790b999ec62bd03cf625a5a2e7c316e10afe6a490eedead8b3fd9b');
    expect($subCa2022Expired->expired)->toBeTrue()
        ->and($subCa2022Expired->critical)->toBeTrue()
        ->and($subCa2022Expired->expiringSoon)->toBeTrue();
});

test('PlatformCertificateCheck строго отклоняет сертификат с ГОСТ OID и не-RSA/EC ключом', function (): void {
    // Build a syntactically valid DER X.509 v3 CA certificate carrying GOST R 34.10-2012 OID 1.2.643.7.1.1.1.1
    $derTag = static function (int $tag, string $content): string {
        $len = strlen($content);
        if ($len < 128) {
            return chr($tag).chr($len).$content;
        }
        $lenBytes = ltrim(pack('N', $len), "\x00");

        return chr($tag).chr(0x80 | strlen($lenBytes)).$lenBytes.$content;
    };

    $gostAlgId = $derTag(0x30, "\x06\x08\x2a\x85\x03\x07\x01\x01\x01\x01\x05\x00"); // 1.2.643.7.1.1.1.1 + NULL
    $spki = $derTag(0x30, $gostAlgId."\x03\x42\x00".str_repeat("\x11", 65));
    $name = $derTag(0x30, $derTag(0x31, $derTag(0x30, "\x06\x03\x55\x04\x03\x0c\x07GOST CA")));
    $validity = $derTag(0x30, "\x17\x0d260101000000Z\x17\x0d320101000000Z");
    $basicConstraints = $derTag(0x30, "\x06\x03\x55\x1d\x13\x01\x01\xff\x04\x05\x30\x03\x01\x01\xff");
    $extensions = $derTag(0xA3, $derTag(0x30, $basicConstraints));
    $tbs = $derTag(0x30, "\xa0\x03\x02\x01\x02\x02\x01\x01".$gostAlgId.$name.$validity.$name.$spki.$extensions);
    $certDer = $derTag(0x30, $tbs.$gostAlgId."\x03\x41\x00".str_repeat("\x22", 64));
    $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($certDer), 64, "\n")."-----END CERTIFICATE-----\n";
    $sha256 = hash('sha256', $certDer);

    $tmpBundle = tempnam(sys_get_temp_dir(), 'gost-ca-');
    assert(is_string($tmpBundle));
    file_put_contents($tmpBundle, $pem);

    try {
        config([
            'outbound.http.tls_bundles' => ['gost.example.test' => $tmpBundle],
            'platforms.gost_test.readiness.certificates' => ['gost.example.test' => [$sha256]],
        ]);

        $health = app(PlatformCertificateCheck::class);
        expect(fn () => $health->inspect('gost_test'))
            ->toThrow(InvalidArgumentException::class, 'Unsupported non-RSA/EC (e.g. GOST)')
            ->and(fn () => $health->check('gost_test'))
            ->toThrow(InvalidArgumentException::class, 'Unsupported non-RSA/EC (e.g. GOST)');
    } finally {
        @unlink($tmpBundle);
    }
});

test('verifyLiveIssuerAndCrl проверяет текущий Issuer по captured chain и fallback на зеркало CRL через StandaloneOutbound', function (): void {
    StandaloneBusinessNetwork::ensureDefaultProfile();
    $platform = Platform::query()->firstOrCreate(['code' => 'eis'], ['name' => 'ЕИС', 'base_url' => 'https://zakupki.gov.ru', 'is_active' => true]);
    $requestedUrls = [];
    $owners = [];
    app()->instance(StandaloneOutbound::class, new class($requestedUrls, $owners) implements StandaloneOutbound
    {
        /**
         * @param  list<string>  $requestedUrls
         * @param  list<array{platform_id: ?int, provider_key: ?string, capability: string}>  $owners
         */
        public function __construct(private array &$requestedUrls, private array &$owners) {}

        public function validated(AdapterValidationCall $call, Closure $inspect, ?Closure $checkpoint = null): AdapterValidatedInput
        {
            throw new LogicException('Not used in CRL test.');
        }

        public function request(string $callerCode, ?int $platformId, ?ProviderKey $providerKey, string $capability,
            SafeUrl $url, TrafficClass $trafficClass, ProfileBindings $routePolicy, array $controls, int $deadlineSeconds,
            string $method = 'GET', HttpRequestPayload $payload = new HttpRequestPayload,
            IdempotencyClass $idempotency = IdempotencyClass::ReadOnly, ?Closure $checkpoint = null, ?int $sendLimit = null, ?OutboundExecutionContext $context = null): Response
        {
            $revealed = $url->reveal();
            $this->requestedUrls[] = $revealed;
            $this->owners[] = ['platform_id' => $platformId, 'provider_key' => $providerKey?->value, 'capability' => $capability];

            return match ($revealed) {
                PlatformCertificateCheck::DEFAULT_CRL_URL => new Response(new PsrResponse(503, [], '')),
                PlatformCertificateCheck::MIRROR_CRL_URL => new Response(new PsrResponse(200, [], 'crl-der-bytes')),
                default => new Response(new PsrResponse(404, [], '')),
            };
        }
    });

    $privKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    assert($privKey !== false);
    $csr = openssl_csr_new(['commonName' => 'localhost'], $privKey);
    assert($csr !== false);
    $x509 = openssl_csr_sign($csr, null, $privKey, 30, ['digest_alg' => 'sha256']);
    assert($x509 !== false);
    openssl_x509_export($x509, $certPem);

    $caFile = tempnam(sys_get_temp_dir(), 'tls-ca-');
    assert(is_string($caFile));
    file_put_contents($caFile, $certPem);

    try {
        config(['outbound.http.tls_bundles' => ['localhost' => $caFile]]);
        $result = app(PlatformCertificateCheck::class)->verifyLiveIssuerAndCrl('localhost', 443, [$certPem], platformId: $platform->id);
        expect($result['issuer_cn'])->toBe('localhost')
            ->and($result['issuer_serial'])->not->toBeNull()
            ->and($result['issuer_fingerprint_sha256'])->toMatch('/^[0-9a-f]{64}$/')
            ->and($result['crl_reachable'])->toBeTrue()
            ->and($result['crl_url'])->toBe(PlatformCertificateCheck::MIRROR_CRL_URL)
            ->and($requestedUrls)->toBe([
                PlatformCertificateCheck::DEFAULT_CRL_URL,
                PlatformCertificateCheck::MIRROR_CRL_URL,
            ])
            ->and($owners)->toBe([
                ['platform_id' => $platform->id, 'provider_key' => null, 'capability' => 'diagnostic'],
                ['platform_id' => $platform->id, 'provider_key' => null, 'capability' => 'diagnostic'],
            ]);
    } finally {
        @unlink($caFile);
    }
});

test('verifyLiveIssuerAndCrl сообщает unavailable без угадывания по локальному trust bundle при пустом peerChain', function (): void {
    $privKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    assert($privKey !== false);
    $csr = openssl_csr_new(['commonName' => 'Local CA Only'], $privKey);
    assert($csr !== false);
    $x509 = openssl_csr_sign($csr, null, $privKey, 30, ['digest_alg' => 'sha256']);
    assert($x509 !== false);
    openssl_x509_export($x509, $certPem);

    $caFile = tempnam(sys_get_temp_dir(), 'tls-bundle-');
    assert(is_string($caFile));
    file_put_contents($caFile, $certPem);

    try {
        config(['outbound.http.tls_bundles' => ['localhost' => $caFile]]);
        $result = app(PlatformCertificateCheck::class)->verifyLiveIssuerAndCrl(
            host: 'localhost',
            peerChain: [],
            crlFetcher: static fn (string $url): array => ['status' => 200, 'body' => 'crl-der-bytes'],
        );

        expect($result['issuer_cn'])->toBe('unavailable')
            ->and($result['issuer_serial'])->toBeNull()
            ->and($result['issuer_fingerprint_sha256'])->toBeNull()
            ->and($result['crl_reachable'])->toBeTrue()
            ->and($result['crl_url'])->toBe(PlatformCertificateCheck::DEFAULT_CRL_URL);
    } finally {
        @unlink($caFile);
    }
});

test('verifyLiveIssuerAndCrl маршрутизирует CRL-запрос через реальный StandaloneOutboundClient и каталог prc_source_targets', function (): void {
    PermitFixtures::clean();
    $wire = new WireFixture;
    try {
        $primaryUrl = $wire->url('/cdp/subca.crl')->reveal();
        $mirrorUrl = $wire->url('/cdp23/subca.crl', false, 'second.test')->reveal();
        config(['platforms.eis.readiness.crl_urls' => [$primaryUrl, $mirrorUrl]]);

        $registry = CallerFixtures::platform($wire);
        CallerFixtures::healthReady();
        $platformId = $registry->platform_id;
        app(BindingCommands::class)->bindPolicy(new BindSubjectPolicyCommand(
            new SubjectRef(TenantKey::system(), 'platform', (string) $platformId),
            new Uuid(ProxymaCallerFixtures::DEFAULT_PROFILE_ID),
            'fixture-caller',
            new CatalogMutationActor(new ActorRef('worker', 'fixture-caller'), 'crl diagnostic policy', 0, Uuid::random()->value),
            'agelto.acquisition',
            'diagnostic',
        ));

        $wire->respond('/cdp/subca.crl', '', 503);
        $wire->respond('/cdp23/subca.crl', 'crl-der-bytes', 200);

        $result = app(PlatformCertificateCheck::class)->verifyLiveIssuerAndCrl(
            host: 'fixture.test',
            peerChain: [],
            platformId: $platformId,
        );

        expect($result['issuer_cn'])->toBe('unavailable')
            ->and($result['issuer_serial'])->toBeNull()
            ->and($result['issuer_fingerprint_sha256'])->toBeNull()
            ->and($result['crl_reachable'])->toBeTrue()
            ->and($result['crl_url'])->toBe($mirrorUrl)
            ->and($wire->receipts())->toHaveCount(2)
            ->and(DB::table('prc_source_targets')->where('platform_id', $platformId)->where('capability', 'diagnostic')->where('canonical_origin', CanonicalOrigin::fromUrl($mirrorUrl)->value())->exists())->toBeTrue()
            ->and(DB::table('prc_outbound_operations')->where('caller_code', 'platform.certificate_crl')->where('platform_id', $platformId)->whereNull('provider_key')->where('state', 'closed')->count())->toBe(2);
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('ProcessDiagnosticsInspector::caCertificates возвращает предупреждения при истечении в окне warn_days', function (): void {
    $privKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    assert($privKey !== false);
    $cnf = tempnam(sys_get_temp_dir(), 'ca-cnf-');
    assert(is_string($cnf));
    file_put_contents($cnf, "[req]\ndistinguished_name=dn\nx509_extensions=v3_ca\n[dn]\nCN=Expiring Test CA\n[v3_ca]\nbasicConstraints=critical,CA:TRUE\n");
    $csr = openssl_csr_new(['commonName' => 'Expiring Test CA'], $privKey, ['config' => $cnf]);
    assert($csr !== false);
    $x509 = openssl_csr_sign($csr, null, $privKey, 10, ['digest_alg' => 'sha256', 'config' => $cnf, 'x509_extensions' => 'v3_ca']);
    assert($x509 !== false);
    openssl_x509_export($x509, $certPem);
    $sha256 = openssl_x509_fingerprint($x509, 'sha256');
    assert(is_string($sha256));

    $caFile = tempnam(sys_get_temp_dir(), 'exp-ca-');
    assert(is_string($caFile));
    file_put_contents($caFile, $certPem);

    try {
        config([
            'outbound.http.tls_bundles' => ['expiring.example.test' => $caFile],
            'platforms.definitions' => ['exp_diag' => EisDefinition::class],
            'platforms.exp_diag.readiness.certificates' => ['expiring.example.test' => [$sha256]],
        ]);

        $inspector = app(ProcessDiagnosticsInspector::class);
        $findings = $inspector->caCertificates();

        expect($findings)->toHaveKey('ca_cert_expiring:'.$sha256)
            ->and($findings['ca_cert_expiring:'.$sha256])
            ->toContain('CRITICAL')
            ->toContain('Expiring Test CA')
            ->toContain('serial=')
            ->toContain($sha256);
    } finally {
        @unlink($cnf);
        @unlink($caFile);
    }
});

test('verifyLiveIssuerAndCrl криптографически выбирает Sub CA 2024 при leaf-only цепочке и общем Subject DN с Sub CA 2022', function (): void {
    StandaloneBusinessNetwork::ensureDefaultProfile();
    $platform = Platform::query()->firstOrCreate(['code' => 'eis'], ['name' => 'ЕИС', 'base_url' => 'https://zakupki.gov.ru', 'is_active' => true]);
    app()->instance(StandaloneOutbound::class, new class implements StandaloneOutbound
    {
        public function validated(AdapterValidationCall $call, Closure $inspect, ?Closure $checkpoint = null): AdapterValidatedInput
        {
            throw new LogicException('Not used in CRL test.');
        }

        public function request(string $callerCode, ?int $platformId, ?ProviderKey $providerKey, string $capability,
            SafeUrl $url, TrafficClass $trafficClass, ProfileBindings $routePolicy, array $controls, int $deadlineSeconds,
            string $method = 'GET', HttpRequestPayload $payload = new HttpRequestPayload,
            IdempotencyClass $idempotency = IdempotencyClass::ReadOnly, ?Closure $checkpoint = null, ?int $sendLimit = null, ?OutboundExecutionContext $context = null): Response
        {
            return new Response(new PsrResponse(200, [], 'crl-der-bytes'));
        }
    });

    $caCnf = tempnam(sys_get_temp_dir(), 'subca-cnf-');
    assert(is_string($caCnf));
    file_put_contents($caCnf, "[req]\ndistinguished_name=dn\nx509_extensions=v3_ca\n[dn]\nCN=Shared Sub CA\n[v3_ca]\nbasicConstraints=critical,CA:TRUE\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid:always,issuer\nkeyUsage=critical,keyCertSign,cRLSign\n[v3_leaf]\nbasicConstraints=CA:FALSE\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid,issuer\nsubjectAltName=DNS:localhost\n");

    $makeKey = static function (): OpenSSLAsymmetricKey {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        assert($key !== false);

        return $key;
    };

    $rootKey = $makeKey();
    $rootCsr = openssl_csr_new(['commonName' => 'Test Root CA'], $rootKey, ['config' => $caCnf]);
    assert($rootCsr !== false);
    $rootCert = openssl_csr_sign($rootCsr, null, $rootKey, 365, ['digest_alg' => 'sha256', 'config' => $caCnf, 'x509_extensions' => 'v3_ca'], 100);
    assert($rootCert !== false);

    $sub2022Key = $makeKey();
    $sub2022Csr = openssl_csr_new(['commonName' => 'Shared Sub CA'], $sub2022Key, ['config' => $caCnf]);
    assert($sub2022Csr !== false);
    $sub2022Cert = openssl_csr_sign($sub2022Csr, $rootCert, $rootKey, 60, ['digest_alg' => 'sha256', 'config' => $caCnf, 'x509_extensions' => 'v3_ca'], 2022);
    assert($sub2022Cert !== false);

    $sub2024Key = $makeKey();
    $sub2024Csr = openssl_csr_new(['commonName' => 'Shared Sub CA'], $sub2024Key, ['config' => $caCnf]);
    assert($sub2024Csr !== false);
    $sub2024Cert = openssl_csr_sign($sub2024Csr, $rootCert, $rootKey, 365, ['digest_alg' => 'sha256', 'config' => $caCnf, 'x509_extensions' => 'v3_ca'], 2024);
    assert($sub2024Cert !== false);

    $leafKey = $makeKey();
    $leafCsr = openssl_csr_new(['commonName' => 'localhost'], $leafKey, ['config' => $caCnf]);
    assert($leafCsr !== false);
    $leafCert = openssl_csr_sign($leafCsr, $sub2024Cert, $sub2024Key, 30, ['digest_alg' => 'sha256', 'config' => $caCnf, 'x509_extensions' => 'v3_leaf'], 9999);
    assert($leafCert !== false);

    openssl_x509_export($rootCert, $rootPem);
    openssl_x509_export($sub2022Cert, $sub2022Pem);
    openssl_x509_export($sub2024Cert, $sub2024Pem);
    openssl_x509_export($leafCert, $leafPem);

    $sub2024Info = openssl_x509_parse($sub2024Cert);
    assert(is_array($sub2024Info));
    $expected2024Serial = strtolower((string) $sub2024Info['serialNumberHex']);
    $expected2024Fp = openssl_x509_fingerprint($sub2024Cert, 'sha256');
    assert(is_string($expected2024Fp));

    // Bundle puts 2022 BEFORE 2024; captured chain has ONLY the leaf cert (no intermediate in TLS chain).
    $caFile = tempnam(sys_get_temp_dir(), 'shared-dn-ca-');
    assert(is_string($caFile));
    file_put_contents($caFile, $rootPem.$sub2022Pem.$sub2024Pem);

    try {
        config(['outbound.http.tls_bundles' => ['localhost' => $caFile]]);
        $result = app(PlatformCertificateCheck::class)->verifyLiveIssuerAndCrl('localhost', 443, [$leafPem], platformId: $platform->id);
        expect($result['issuer_cn'])->toBe('Shared Sub CA')
            ->and($result['issuer_serial'])->toBe($expected2024Serial)
            ->and($result['issuer_fingerprint_sha256'])->toBe($expected2024Fp)
            ->and($result['crl_reachable'])->toBeTrue()
            ->and($result['crl_url'])->toBe(PlatformCertificateCheck::DEFAULT_CRL_URL);
    } finally {
        @unlink($caFile);
        @unlink($caCnf);
    }
});

test('routes/console.php планирует еженедельную live-проверку process:platform-readiness eis', function (): void {
    $console = file_get_contents(base_path('routes/console.php'));
    expect($console)->toContain("Schedule::command('process:platform-readiness eis')")
        ->and($console)->not->toContain("Schedule::command('process:platform-readiness eis --local')");
});
