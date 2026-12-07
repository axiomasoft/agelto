<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Http;

use App\Support\Time\Monotonic;
use Closure;
use InvalidArgumentException;
use Proxyma\Infrastructure\Database\ConnectionScope;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final readonly class DnsResolver
{
    private const float CACHE_TTL_SECONDS = 30.0;

    private const int CACHE_MAX_ENTRIES = 128;

    public function __construct(private ConnectionScope $scope, private ?Closure $fixture = null) {}

    /** @return list<string> */
    public function resolve(string $host, int $timeoutMs): array
    {
        $this->scope->assertOutsideTransaction();
        if ($timeoutMs < 1) {
            throw new InvalidArgumentException('DNS timeout must be positive.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if ($this->fixture !== null) {
            return ($this->fixture)($host, $timeoutMs);
        }

        /** @var array<string, array{addresses: list<string>, expires_at: float}> $cache */
        static $cache = [];
        $now = Monotonic::seconds();
        $cached = $cache[$host] ?? null;
        if ($cached !== null && $cached['expires_at'] > $now) {
            return $cached['addresses'];
        }

        $script = <<<'PHP'
$records = dns_get_record($argv[1], DNS_A | DNS_AAAA);
if ($records === false) { exit(1); }
$addresses = [];
foreach ($records as $record) { if (isset($record['ip'])) $addresses[] = $record['ip']; if (isset($record['ipv6'])) $addresses[] = $record['ipv6']; }
echo json_encode($addresses, JSON_THROW_ON_ERROR);
PHP;
        $process = new Process([PHP_BINARY, '-d', 'display_errors=0', '-r', $script, '--', $host]);
        $process->setTimeout($timeoutMs / 1000);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new RuntimeException('DNS resolution timed out.');
        }
        if (! $process->isSuccessful()) {
            throw new RuntimeException('DNS resolution failed.');
        }
        $result = json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($result) || ! array_is_list($result)) {
            throw new RuntimeException('Invalid DNS response.');
        }
        if ($result === []) {
            throw new RuntimeException('DNS resolution returned no addresses.');
        }
        /** @var list<string> $addresses */
        $addresses = array_values(array_filter($result, static fn (mixed $item): bool => is_string($item)));
        if ($addresses === []) {
            throw new RuntimeException('DNS resolution returned no addresses.');
        }
        if (count($cache) >= self::CACHE_MAX_ENTRIES) {
            $cache = array_filter($cache, static fn (array $entry): bool => $entry['expires_at'] > $now);
            if (count($cache) >= self::CACHE_MAX_ENTRIES) {
                $cache = [];
            }
        }
        $cache[$host] = ['addresses' => $addresses, 'expires_at' => $now + self::CACHE_TTL_SECONDS];

        return $addresses;
    }
}
