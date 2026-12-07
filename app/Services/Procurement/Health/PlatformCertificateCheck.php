<?php

declare(strict_types=1);

namespace App\Services\Procurement\Health;

use App\Services\Procurement\SourceTlsTrust;
use InvalidArgumentException;

final readonly class PlatformCertificateCheck
{
    public function __construct(private SourceTlsTrust $trust) {}

    /** @return list<string> SHA-256 fingerprints of installed platform CAs */
    public function check(string $platform): array
    {
        $requirements = config()->array("platforms.{$platform}.readiness.certificates", []);
        $installed = [];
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
            $now = time();
            foreach ($matches[0] as $block) {
                $certificate = openssl_x509_read($block);
                $info = $certificate === false ? false : openssl_x509_parse($certificate);
                $extensions = is_array($info) ? ($info['extensions'] ?? null) : null;
                $constraints = is_array($extensions) ? ($extensions['basicConstraints'] ?? null) : null;
                if (! is_array($info) || $info['validFrom_time_t'] > $now || $info['validTo_time_t'] <= $now
                    || ! is_string($constraints) || ! str_contains($constraints, 'CA:TRUE')) {
                    throw new InvalidArgumentException("Invalid or expired CA certificate for {$host}.");
                }
                $fingerprint = openssl_x509_fingerprint($block, 'sha256');
                if ($fingerprint === false) {
                    throw new InvalidArgumentException("Unreadable certificate for {$host}.");
                }
                $found[] = $fingerprint;
            }
            sort($expected);
            sort($found);
            if ($expected !== $found) {
                $missing = implode(', ', array_diff($expected, $found));
                throw new InvalidArgumentException("Installed CA fingerprints differ for {$host}. Missing SHA-256: ".($missing ?: 'none (unexpected or duplicate certificate)'));
            }
            array_push($installed, ...$found);
        }

        return $installed;
    }
}
