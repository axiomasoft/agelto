<?php

declare(strict_types=1);

namespace App\Services\Procurement\Health;

use App\Dto\Procurement\Health\PlatformCertificateStatus;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Enums\Procurement\Network\TrafficClass;
use App\Services\Procurement\Network\Contracts\StandaloneOutbound;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Services\Procurement\SourceTlsTrust;
use App\Settings\AlertingAndDiagnosticsSettings;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

final readonly class PlatformCertificateCheck
{
    public const string DEFAULT_CRL_URL = 'http://nuc-cdp.digital.gov.ru/cdp/subca_ssl_rsa2024_dv.crl';

    public const string MIRROR_CRL_URL = 'http://nuc-cdp.voskhod.ru/cdp23/subca_ssl_rsa2024_dv.crl';

    public function __construct(
        private SourceTlsTrust $trust,
        private ?StandaloneOutbound $outbound = null,
        private ?ProfileResolver $profiles = null,
    ) {}

    /** @return list<string> SHA-256 fingerprints of installed platform CAs */
    public function check(string $platform): array
    {
        $statuses = $this->inspect($platform);
        $installed = [];

        foreach ($statuses as $status) {
            if ($status->expired || $status->validFrom->getTimestamp() > time()) {
                throw new InvalidArgumentException("Invalid or expired CA certificate for {$status->host}.");
            }
            $installed[] = $status->fingerprintSha256;
        }

        return $installed;
    }

    /**
     * @return list<PlatformCertificateStatus>
     */
    public function inspect(
        string $platform,
        ?int $warnDays = null,
        ?int $criticalDays = null,
        ?DateTimeImmutable $now = null,
    ): array {
        $requirements = config()->array("platforms.{$platform}.readiness.certificates", []);
        [$resolvedWarnDays, $resolvedCriticalDays] = $this->resolveThresholds($warnDays, $criticalDays);
        $clock = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
        $nowTs = $clock->getTimestamp();

        $statuses = [];
        foreach ($requirements as $host => $expected) {
            if (! is_string($host) || ! is_array($expected) || $expected === [] || ! array_is_list($expected)) {
                throw new InvalidArgumentException('Malformed platform certificate policy.');
            }
            foreach ($expected as $fingerprint) {
                if (! is_string($fingerprint) || preg_match('/^[0-9a-f]{64}$/D', $fingerprint) !== 1) {
                    throw new InvalidArgumentException("Invalid certificate fingerprint for {$host}.");
                }
            }
            $path = $this->trust->optionsFor($host)['verify'] ?? null;
            if (! is_string($path) || $path === '') {
                throw new InvalidArgumentException("CA bundle unavailable for {$host}: outbound.http.tls_bundles entry is not configured.");
            }
            if (! is_file($path)) {
                throw new InvalidArgumentException("CA bundle unavailable for {$host}: file not found at {$path}.");
            }
            $pem = @file_get_contents($path, length: 1_048_577);
            if ($pem === false) {
                throw new InvalidArgumentException("CA bundle unavailable for {$host}: file unreadable at {$path}.");
            }
            if (strlen($pem) > 1_048_576) {
                throw new InvalidArgumentException("CA bundle unavailable for {$host}: file exceeds 1 MiB limit.");
            }
            $pattern = '~-----BEGIN CERTIFICATE-----[A-Za-z0-9+/=\s]+-----END CERTIFICATE-----~';
            $count = preg_match_all($pattern, $pem, $matches);
            if (! $count || trim((string) preg_replace($pattern, '', $pem)) !== '') {
                throw new InvalidArgumentException("Invalid CA bundle for {$host}.");
            }

            $found = [];
            $hostStatuses = [];
            foreach ($matches[0] as $block) {
                $certificate = openssl_x509_read($block);
                $info = $certificate === false ? false : openssl_x509_parse($certificate);
                $extensions = is_array($info) ? ($info['extensions'] ?? null) : null;
                $constraints = is_array($extensions) ? ($extensions['basicConstraints'] ?? null) : null;
                if ($certificate === false || ! is_array($info) || ! is_string($constraints) || ! str_contains($constraints, 'CA:TRUE')) {
                    throw new InvalidArgumentException("Invalid or expired CA certificate for {$host}.");
                }

                $keyAlgorithm = $this->assertAllowedKeyAlgorithm($certificate, $info, $host);
                $fingerprint = openssl_x509_fingerprint($block, 'sha256');
                if ($fingerprint === false) {
                    throw new InvalidArgumentException("Unreadable certificate for {$host}.");
                }

                $validFromTs = is_int($info['validFrom_time_t'] ?? null) ? $info['validFrom_time_t'] : 0;
                $validToTs = is_int($info['validTo_time_t'] ?? null) ? $info['validTo_time_t'] : 0;
                $validFrom = (new DateTimeImmutable('@'.$validFromTs))->setTimezone(new DateTimeZone('UTC'));
                $validTo = (new DateTimeImmutable('@'.$validToTs))->setTimezone(new DateTimeZone('UTC'));
                $nowDate = new DateTimeImmutable($clock->format('Y-m-d'), new DateTimeZone('UTC'));
                $validToDate = new DateTimeImmutable($validTo->format('Y-m-d'), new DateTimeZone('UTC'));
                $daysRemaining = (int) $nowDate->diff($validToDate)->format('%r%a');
                $expired = $validToTs <= $nowTs;
                $critical = $expired || $daysRemaining <= $resolvedCriticalDays;
                $expiringSoon = $expired || $daysRemaining <= $resolvedWarnDays;

                $subjectCn = is_array($info['subject'] ?? null) && is_string($info['subject']['CN'] ?? null)
                    ? $info['subject']['CN']
                    : 'unknown';
                $issuerCn = is_array($info['issuer'] ?? null) && is_string($info['issuer']['CN'] ?? null)
                    ? $info['issuer']['CN']
                    : 'unknown';
                $serialNumber = $this->extractSerialNumber($info);

                $found[] = $fingerprint;
                $hostStatuses[] = new PlatformCertificateStatus(
                    host: $host,
                    fingerprintSha256: $fingerprint,
                    subjectCn: $subjectCn,
                    issuerCn: $issuerCn,
                    validFrom: $validFrom,
                    validTo: $validTo,
                    daysRemaining: $daysRemaining,
                    keyAlgorithm: $keyAlgorithm,
                    expiringSoon: $expiringSoon,
                    critical: $critical,
                    expired: $expired,
                    serialNumber: $serialNumber,
                );
            }

            sort($expected);
            sort($found);
            if ($expected !== $found) {
                $missing = implode(', ', array_diff($expected, $found));
                throw new InvalidArgumentException("Installed CA fingerprints differ for {$host}. Missing SHA-256: ".($missing ?: 'none (unexpected or duplicate certificate)'));
            }

            array_push($statuses, ...$hostStatuses);
        }

        return $statuses;
    }

    /**
     * Offline X.509 issuer verification from a captured peer chain
     * plus CRL availability check routed through Proxyma StandaloneOutbound.
     *
     * When no live peer chain was supplied by the caller, the live issuer is
     * reported as unavailable instead of guessing from the local CA bundle.
     *
     * @param  list<string|\OpenSSLCertificate>  $peerChain
     * @param  (\Closure(string): array{status: int, body: string})|null  $crlFetcher
     * @param  list<string>|null  $crlUrls
     * @return array{issuer_cn: string, issuer_serial: ?string, issuer_fingerprint_sha256: ?string, crl_reachable: bool, crl_url: ?string}
     */
    public function verifyLiveIssuerAndCrl(
        string $host = 'zakupki.gov.ru',
        int $port = 443,
        array $peerChain = [],
        ?\Closure $crlFetcher = null,
        ?int $platformId = null,
        ?ProviderKey $providerKey = null,
        ?string $platformCode = null,
        ?array $crlUrls = null,
    ): array {
        if ($platformId !== null && $providerKey !== null) {
            throw new InvalidArgumentException('CRL diagnostic owner cannot specify both platformId and providerKey.');
        }

        $caFile = $this->trust->optionsFor($host)['verify'] ?? null;
        if ($peerChain !== []) {
            $parsedChain = $this->parseCapturedPeerChain($peerChain, $host, $port);
            $peerCert = $parsedChain[0];
            $info = openssl_x509_parse($peerCert);
            if (! is_array($info)) {
                throw new InvalidArgumentException("Unreadable peer certificate for {$host}:{$port}.");
            }
            $this->assertAllowedKeyAlgorithm($peerCert, $info, $host);
            $issuerCn = is_array($info['issuer'] ?? null) && is_string($info['issuer']['CN'] ?? null)
                ? $info['issuer']['CN']
                : 'unknown';
            [$issuerSerial, $issuerFingerprint] = $this->resolveIssuingIntermediate($parsedChain, $peerCert, $info, $caFile);
        } else {
            $issuerCn = 'unavailable';
            $issuerSerial = null;
            $issuerFingerprint = null;
        }

        $resolvedPlatformCode = $this->resolvePlatformCode($host, $platformId, $platformCode);
        $resolvedPlatformId = $platformId;
        if ($resolvedPlatformId === null && $providerKey === null && $resolvedPlatformCode !== null) {
            $resolvedPlatformId = $this->lookupPlatformId($resolvedPlatformCode);
        }

        $crlReachable = false;
        $crlUrl = null;
        foreach ($this->crlCandidateUrls($resolvedPlatformCode, $crlUrls) as $candidateUrl) {
            try {
                if ($crlFetcher !== null) {
                    $fetched = $crlFetcher($candidateUrl);
                    if ($fetched['status'] >= 200 && $fetched['status'] < 300 && $fetched['body'] !== '') {
                        $crlReachable = true;
                        $crlUrl = $candidateUrl;
                        break;
                    }

                    continue;
                }

                [$ownerPlatformId, $ownerProviderKey] = $this->resolveDiagnosticOwnerForUrl($candidateUrl, $resolvedPlatformId, $providerKey);
                if ($ownerPlatformId === null && $ownerProviderKey === null) {
                    throw new InvalidArgumentException('CRL diagnostic request requires a registered platformId or providerKey owner.');
                }

                $outbound = $this->outbound ?? app(StandaloneOutbound::class);
                $profiles = $this->profiles ?? app(ProfileResolver::class);
                $response = $outbound->request(
                    callerCode: 'platform.certificate_crl',
                    platformId: $ownerPlatformId,
                    providerKey: $ownerProviderKey,
                    capability: 'diagnostic',
                    url: new SafeUrl($candidateUrl),
                    trafficClass: TrafficClass::Diagnostic,
                    routePolicy: $profiles->profile(),
                    controls: ['system', 'monitoring'],
                    deadlineSeconds: 60,
                );
                if ($response->successful() && $response->body() !== '') {
                    $crlReachable = true;
                    $crlUrl = $candidateUrl;
                    break;
                }
            } catch (\Throwable) {
                // Try fallback CRL mirror.
            }
        }

        return [
            'issuer_cn' => $issuerCn,
            'issuer_serial' => $issuerSerial,
            'issuer_fingerprint_sha256' => $issuerFingerprint,
            'crl_reachable' => $crlReachable,
            'crl_url' => $crlUrl,
        ];
    }

    private function resolvePlatformCode(string $host, ?int $platformId, ?string $platformCode): ?string
    {
        if ($platformCode !== null && $platformCode !== '') {
            return $platformCode;
        }
        if ($platformId !== null) {
            try {
                if (Schema::hasTable('prc_platforms')) {
                    $code = DB::table('prc_platforms')->where('id', $platformId)->value('code');
                    if (is_string($code) && $code !== '') {
                        return $code;
                    }
                }
            } catch (QueryException) {
                // Fall back to configuration lookup.
            }
        }

        $normalizedHost = strtolower($host);
        foreach (array_keys(config()->array('platforms.definitions', [])) as $candidateCode) {
            if (! is_string($candidateCode) || $candidateCode === '') {
                continue;
            }
            $certificates = config()->array("platforms.{$candidateCode}.readiness.certificates", []);
            if (array_key_exists($normalizedHost, $certificates) || array_key_exists($host, $certificates)) {
                return $candidateCode;
            }
        }

        return null;
    }

    private function lookupPlatformId(string $platformCode): ?int
    {
        try {
            if (! Schema::hasTable('prc_platforms')) {
                return null;
            }
            $id = DB::table('prc_platforms')->where('code', $platformCode)->value('id');

            return is_int($id) ? $id : null;
        } catch (QueryException) {
            return null;
        }
    }

    /** @return array{0: ?int, 1: ?ProviderKey} */
    private function resolveDiagnosticOwnerForUrl(string $candidateUrl, ?int $platformId, ?ProviderKey $providerKey): array
    {
        if ($platformId !== null || $providerKey !== null) {
            return [$platformId, $providerKey];
        }

        try {
            if (! Schema::hasTable('prc_source_targets')) {
                return [null, null];
            }
            $origin = CanonicalOrigin::fromUrl($candidateUrl)->value();
            $rows = DB::table('prc_source_targets')
                ->where('capability', 'diagnostic')
                ->where('canonical_origin', $origin)
                ->whereNull('retired_at')
                ->limit(2)
                ->get(['platform_id', 'provider_key']);
            if ($rows->count() !== 1) {
                return [null, null];
            }
            $row = $rows->first();
            if ($row === null) {
                return [null, null];
            }
            if (is_int($row->platform_id) && $row->provider_key === null) {
                return [$row->platform_id, null];
            }
            if ($row->platform_id === null && is_string($row->provider_key) && $row->provider_key !== '') {
                return [null, new ProviderKey($row->provider_key)];
            }
        } catch (QueryException) {
            return [null, null];
        }

        return [null, null];
    }

    /**
     * @param  list<string>|null  $explicitUrls
     * @return list<string>
     */
    private function crlCandidateUrls(?string $platformCode, ?array $explicitUrls): array
    {
        if ($explicitUrls !== null) {
            $urls = array_values(array_filter(
                $explicitUrls,
                static fn (string $url): bool => $url !== '',
            ));
            if ($urls !== []) {
                return $urls;
            }
        }

        if ($platformCode !== null) {
            $configured = config("platforms.{$platformCode}.readiness.crl_urls");
            if (is_array($configured) && $configured !== []) {
                $urls = array_values(array_filter(
                    $configured,
                    static fn (mixed $url): bool => is_string($url) && $url !== '',
                ));
                if ($urls !== []) {
                    return $urls;
                }
            }
        }

        return [self::DEFAULT_CRL_URL, self::MIRROR_CRL_URL];
    }

    /**
     * @param  non-empty-list<string|\OpenSSLCertificate>  $peerChain
     * @return non-empty-list<\OpenSSLCertificate>
     */
    private function parseCapturedPeerChain(array $peerChain, string $host, int $port): array
    {
        $parsed = [];
        foreach ($peerChain as $entry) {
            $cert = $entry instanceof \OpenSSLCertificate ? $entry : @openssl_x509_read($entry);
            if (! $cert instanceof \OpenSSLCertificate) {
                throw new InvalidArgumentException("Unreadable peer certificate for {$host}:{$port}.");
            }
            $parsed[] = $cert;
        }

        return $parsed;
    }

    /**
     * @param  array<mixed, mixed>  $leafInfo
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveIssuingIntermediate(mixed $chain, \OpenSSLCertificate $leafCert, array $leafInfo, mixed $caFile): array
    {
        $issuerCert = null;
        if (is_array($chain)) {
            foreach ($chain as $index => $candidate) {
                if ($index === 0 || ! $candidate instanceof \OpenSSLCertificate) {
                    continue;
                }
                if ($this->verifiesLeafSignature($leafCert, $candidate)) {
                    $issuerCert = $candidate;
                    break;
                }
            }
        }

        if ($issuerCert === null && is_string($caFile) && is_file($caFile)) {
            $pem = @file_get_contents($caFile, length: 1_048_576);
            if (is_string($pem) && preg_match_all('~-----BEGIN CERTIFICATE-----[A-Za-z0-9+/=\s]+-----END CERTIFICATE-----~', $pem, $matches)) {
                foreach ($matches[0] as $block) {
                    $candidate = openssl_x509_read($block);
                    $candidateInfo = $candidate === false ? false : openssl_x509_parse($candidate);
                    if ($candidate !== false && is_array($candidateInfo)
                        && ($candidateInfo['subject'] ?? null) === ($leafInfo['issuer'] ?? null)
                        && $this->verifiesLeafSignature($leafCert, $candidate)) {
                        $issuerCert = $candidate;
                        break;
                    }
                }
            }
        }

        if ($issuerCert === null && ($leafInfo['subject'] ?? null) === ($leafInfo['issuer'] ?? null)
            && $this->verifiesLeafSignature($leafCert, $leafCert)) {
            $issuerCert = $leafCert;
        }

        if ($issuerCert === null) {
            return [null, null];
        }

        $issuerInfo = openssl_x509_parse($issuerCert);
        $serial = is_array($issuerInfo) ? $this->extractSerialNumber($issuerInfo) : '';
        $fingerprint = openssl_x509_fingerprint($issuerCert, 'sha256');

        return [
            $serial !== '' ? $serial : null,
            is_string($fingerprint) && $fingerprint !== '' ? $fingerprint : null,
        ];
    }

    private function verifiesLeafSignature(\OpenSSLCertificate $leafCert, \OpenSSLCertificate $candidateIssuer): bool
    {
        $publicKey = @openssl_pkey_get_public($candidateIssuer);

        return $publicKey !== false && @openssl_x509_verify($leafCert, $publicKey) === 1;
    }

    /** @param array<mixed, mixed> $info */
    private function extractSerialNumber(array $info): string
    {
        if (is_string($info['serialNumberHex'] ?? null) && $info['serialNumberHex'] !== '') {
            return strtolower($info['serialNumberHex']);
        }
        if (is_string($info['serialNumber'] ?? null) || is_int($info['serialNumber'] ?? null)) {
            return (string) $info['serialNumber'];
        }

        return '';
    }

    /**
     * @param  array<mixed, mixed>  $info
     */
    private function assertAllowedKeyAlgorithm(\OpenSSLCertificate $certificate, array $info, string $host): string
    {
        $rawSn = $info['signatureTypeSN'] ?? '';
        $rawLn = $info['signatureTypeLN'] ?? '';
        $signatureSn = strtolower(is_string($rawSn) ? $rawSn : '');
        $signatureLn = strtolower(is_string($rawLn) ? $rawLn : '');
        if (str_contains($signatureSn, 'gost')
            || str_contains($signatureLn, 'gost')
            || str_contains($signatureLn, '1.2.643.')) {
            throw new InvalidArgumentException("Unsupported non-RSA/EC (e.g. GOST) CA certificate for {$host}.");
        }

        $publicKey = @openssl_pkey_get_public($certificate);
        if ($publicKey === false) {
            throw new InvalidArgumentException("Unsupported non-RSA/EC (e.g. GOST) CA certificate for {$host}.");
        }
        $details = openssl_pkey_get_details($publicKey);
        if (! is_array($details) || ! in_array($details['type'] ?? null, [OPENSSL_KEYTYPE_RSA, OPENSSL_KEYTYPE_EC], true)) {
            throw new InvalidArgumentException("Unsupported non-RSA/EC (e.g. GOST) CA certificate for {$host}.");
        }

        $bits = is_int($details['bits'] ?? null) ? $details['bits'] : 0;

        return match ($details['type']) {
            OPENSSL_KEYTYPE_RSA => $bits > 0 ? "RSA-{$bits}" : 'RSA',
            OPENSSL_KEYTYPE_EC => $bits > 0 ? "EC-{$bits}" : 'EC',
        };
    }

    /** @return array{0: int, 1: int} */
    private function resolveThresholds(?int $warnDays, ?int $criticalDays): array
    {
        $resolvedWarn = $warnDays;
        $resolvedCritical = $criticalDays;

        if ($resolvedWarn === null || $resolvedCritical === null) {
            try {
                if (Schema::hasTable('prc_settings')) {
                    $settings = app(AlertingAndDiagnosticsSettings::class);
                    $resolvedWarn ??= $settings->ca_cert_expiry_warn_days;
                    $resolvedCritical ??= $settings->ca_cert_expiry_critical_days;
                }
            } catch (MissingSettings|QueryException) {
                // Fall back to baseline thresholds when settings table is not initialized.
            }
        }

        return [$resolvedWarn ?? 60, $resolvedCritical ?? 14];
    }
}
