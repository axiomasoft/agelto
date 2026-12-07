<?php

declare(strict_types=1);

namespace App\Services\Procurement\Health;

use App\Dto\Procurement\Health\PlatformCertificateStatus;
use App\Services\Procurement\SourceTlsTrust;
use App\Settings\AlertingAndDiagnosticsSettings;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

final readonly class PlatformCertificateCheck
{
    public const string DEFAULT_CRL_URL = 'http://nuc-cdp.digital.gov.ru/cdp/subca_ssl_rsa2024_dv.crl';

    public const string MIRROR_CRL_URL = 'http://nuc-cdp.voskhod.ru/cdp23/subca_ssl_rsa2024_dv.crl';

    public function __construct(private SourceTlsTrust $trust) {}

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
     * Live check of peer leaf issuer and Sub CA 2024 CRL availability.
     *
     * @return array{issuer_cn: string, issuer_serial: ?string, issuer_fingerprint_sha256: ?string, crl_reachable: bool, crl_url: ?string}
     */
    public function verifyLiveIssuerAndCrl(string $host = 'zakupki.gov.ru', int $port = 443): array
    {
        $caFile = $this->trust->optionsFor($host)['verify'] ?? null;
        $sslOptions = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
            'capture_peer_cert' => true,
            'capture_peer_cert_chain' => true,
        ];
        if (is_string($caFile) && $caFile !== '') {
            $sslOptions['cafile'] = $caFile;
        }

        $context = stream_context_create(['ssl' => $sslOptions]);
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            "ssl://{$host}:{$port}",
            $errno,
            $errstr,
            10,
            STREAM_CLIENT_CONNECT,
            $context,
        );
        if (! is_resource($stream)) {
            throw new InvalidArgumentException("TLS handshake failed for {$host}:{$port} ({$errstr}).");
        }

        try {
            $params = stream_context_get_params($stream);
            $options = $params['options'];
            $sslOptions = is_array($options['ssl'] ?? null) ? $options['ssl'] : [];
            $peerCert = $sslOptions['peer_certificate'] ?? null;
            if (! $peerCert instanceof \OpenSSLCertificate) {
                throw new InvalidArgumentException("Peer certificate unavailable for {$host}:{$port}.");
            }
            $info = openssl_x509_parse($peerCert);
            if (! is_array($info)) {
                throw new InvalidArgumentException("Unreadable peer certificate for {$host}:{$port}.");
            }
            $this->assertAllowedKeyAlgorithm($peerCert, $info, $host);
            $issuerCn = is_array($info['issuer'] ?? null) && is_string($info['issuer']['CN'] ?? null)
                ? $info['issuer']['CN']
                : 'unknown';
            [$issuerSerial, $issuerFingerprint] = $this->resolveIssuingIntermediate($sslOptions['peer_certificate_chain'] ?? null, $peerCert, $info, $caFile);
        } finally {
            fclose($stream);
        }

        $crlReachable = false;
        $crlUrl = null;
        foreach ([self::DEFAULT_CRL_URL, self::MIRROR_CRL_URL] as $candidateUrl) {
            try {
                $response = Http::timeout(10)->get($candidateUrl);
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
