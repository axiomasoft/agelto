<?php

declare(strict_types=1);

use App\Dto\Procurement\Health\PlatformCertificateStatus;
use App\Services\Platforms\Eis\EisDefinition;
use App\Services\Procurement\Health\PlatformCertificateCheck;
use App\Services\Procurement\Process\Diagnostics\ProcessDiagnosticsInspector;
use Illuminate\Support\Facades\Http;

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

test('verifyLiveIssuerAndCrl проверяет текущий Issuer и fallback на зеркало CRL', function (): void {
    // Fake CRL endpoints: primary fails, mirror succeeds
    Http::fake([
        PlatformCertificateCheck::DEFAULT_CRL_URL => Http::response('', 503),
        PlatformCertificateCheck::MIRROR_CRL_URL => Http::response('crl-der-bytes', 200),
    ]);

    // Spin up a local TLS server using an RSA cert with CN=localhost so verifyLiveIssuerAndCrl tests real TLS + CRL logic offline
    $privKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    assert($privKey !== false);
    $csr = openssl_csr_new(['commonName' => 'localhost'], $privKey);
    assert($csr !== false);
    $x509 = openssl_csr_sign($csr, null, $privKey, 30, ['digest_alg' => 'sha256']);
    assert($x509 !== false);
    openssl_x509_export($x509, $certPem);
    openssl_pkey_export($privKey, $keyPem);

    $pemFile = tempnam(sys_get_temp_dir(), 'tls-srv-');
    assert(is_string($pemFile));
    file_put_contents($pemFile, $certPem.$keyPem);
    $caFile = tempnam(sys_get_temp_dir(), 'tls-ca-');
    assert(is_string($caFile));
    file_put_contents($caFile, $certPem);

    // Spawn an isolated PHP TLS server subprocess (avoid pcntl_fork so parent PDO sockets stay intact)
    $portFile = tempnam(sys_get_temp_dir(), 'tls-port-');
    assert(is_string($portFile));
    @unlink($portFile);
    $serverScript = <<<'PHP'
        $pemFile = $argv[1];
        $portFile = $argv[2];
        $ctx = stream_context_create(['ssl' => ['local_cert' => $pemFile, 'passphrase' => '', 'allow_self_signed' => true, 'verify_peer' => false]]);
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
        $name = stream_socket_get_name($server, false);
        $port = substr($name, strrpos($name, ':') + 1);
        file_put_contents($portFile, $port);
        $conn = @stream_socket_accept($server, 5);
        if (is_resource($conn)) {
            @stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
            @fclose($conn);
        }
        @fclose($server);
        PHP;
    $proc = proc_open(
        ['php', '-r', $serverScript, $pemFile, $portFile],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    assert(is_resource($proc));
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $port = 0;
    for ($i = 0; $i < 50; $i++) {
        if (is_file($portFile)) {
            $rawPort = trim((string) file_get_contents($portFile));
            if ($rawPort !== '' && ctype_digit($rawPort)) {
                $port = (int) $rawPort;
                break;
            }
        }
        usleep(20_000);
    }
    expect($port)->toBeGreaterThan(0);

    try {
        config(['outbound.http.tls_bundles' => ['localhost' => $caFile]]);
        $result = app(PlatformCertificateCheck::class)->verifyLiveIssuerAndCrl('localhost', $port);
        expect($result['issuer_cn'])->toBe('localhost')
            ->and($result['issuer_serial'])->not->toBeNull()
            ->and($result['issuer_fingerprint_sha256'])->toMatch('/^[0-9a-f]{64}$/')
            ->and($result['crl_reachable'])->toBeTrue()
            ->and($result['crl_url'])->toBe(PlatformCertificateCheck::MIRROR_CRL_URL);
    } finally {
        proc_close($proc);
        @unlink($portFile);
        @unlink($pemFile);
        @unlink($caFile);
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
    Http::fake([
        PlatformCertificateCheck::DEFAULT_CRL_URL => Http::response('crl-der-bytes', 200),
    ]);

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
    openssl_pkey_export($leafKey, $leafKeyPem);

    $sub2024Info = openssl_x509_parse($sub2024Cert);
    assert(is_array($sub2024Info));
    $expected2024Serial = strtolower((string) $sub2024Info['serialNumberHex']);
    $expected2024Fp = openssl_x509_fingerprint($sub2024Cert, 'sha256');
    assert(is_string($expected2024Fp));

    // Bundle puts 2022 BEFORE 2024; server sends ONLY the leaf cert (no intermediate in TLS chain).
    $pemFile = tempnam(sys_get_temp_dir(), 'leaf-only-srv-');
    $caFile = tempnam(sys_get_temp_dir(), 'shared-dn-ca-');
    $portFile = tempnam(sys_get_temp_dir(), 'tls-port-');
    assert(is_string($pemFile) && is_string($caFile) && is_string($portFile));
    file_put_contents($pemFile, $leafPem.$leafKeyPem);
    file_put_contents($caFile, $rootPem.$sub2022Pem.$sub2024Pem);
    @unlink($portFile);

    $serverScript = <<<'PHP'
        $pemFile = $argv[1];
        $portFile = $argv[2];
        $ctx = stream_context_create(['ssl' => ['local_cert' => $pemFile, 'passphrase' => '', 'verify_peer' => false]]);
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
        $name = stream_socket_get_name($server, false);
        file_put_contents($portFile, substr($name, strrpos($name, ':') + 1));
        $conn = @stream_socket_accept($server, 5);
        if (is_resource($conn)) {
            @stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
            @fclose($conn);
        }
        @fclose($server);
        PHP;
    $proc = proc_open(['php', '-r', $serverScript, $pemFile, $portFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    assert(is_resource($proc));
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $port = 0;
    for ($i = 0; $i < 50; $i++) {
        if (is_file($portFile)) {
            $rawPort = trim((string) file_get_contents($portFile));
            if ($rawPort !== '' && ctype_digit($rawPort)) {
                $port = (int) $rawPort;
                break;
            }
        }
        usleep(20_000);
    }
    expect($port)->toBeGreaterThan(0);

    try {
        config(['outbound.http.tls_bundles' => ['localhost' => $caFile]]);
        $result = app(PlatformCertificateCheck::class)->verifyLiveIssuerAndCrl('localhost', $port);
        expect($result['issuer_cn'])->toBe('Shared Sub CA')
            ->and($result['issuer_serial'])->toBe($expected2024Serial)
            ->and($result['issuer_fingerprint_sha256'])->toBe($expected2024Fp);
    } finally {
        proc_close($proc);
        @unlink($portFile);
        @unlink($pemFile);
        @unlink($caFile);
        @unlink($caCnf);
    }
});

test('routes/console.php планирует еженедельную live-проверку process:platform-readiness eis', function (): void {
    $console = file_get_contents(base_path('routes/console.php'));
    expect($console)->toContain("Schedule::command('process:platform-readiness eis')")
        ->and($console)->not->toContain("Schedule::command('process:platform-readiness eis --local')");
});
