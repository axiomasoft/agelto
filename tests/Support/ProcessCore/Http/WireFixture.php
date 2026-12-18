<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore\Http;

use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Services\Procurement\Network\UrlPolicy;
use Symfony\Component\Process\Process;
use Tests\Support\Barrier;

final class WireFixture
{
    public readonly string $root;

    /** @var array{http: int, tls: int, proxy: int, auth: int, stall_proxy: int, one?: int, two?: int, three?: int} */
    public readonly array $ports;

    private Process $process;

    /** @var array<string, list<array{status: int, headers: array<string, string>, body_base64: string, drop: bool, record_body: bool, body_contains: ?string}>> */
    private array $responses = [];

    /** @var ?array{key: string, cert: string} */
    private static ?array $cachedCertificate = null;

    public function __construct(int $tlsPort = 0, bool $authenticatedSocks = false)
    {
        if (getenv('PROCESS_CORE_TEST') !== '1' || ! app()->environment('testing')) {
            throw new \RuntimeException('Real wire tests require isolated core rig.');
        }
        $this->root = sys_get_temp_dir().'/wire-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $certPair = self::certificatePair();
        file_put_contents($this->root.'/key.pem', $certPair['key']);
        chmod($this->root.'/key.pem', 0600);
        file_put_contents($this->root.'/cert.pem', $certPair['cert']);
        // Deliberately one server per fixture: each test programs its own responses and asserts on the
        // recorded requests, so a shared server would leak state. The certificate is the cached part.
        $this->process = new Process(['python3', base_path('tests/Support/ProcessCore/Http/server.py'), $this->root, (string) $tlsPort, $authenticatedSocks ? 'socks' : 'http']);
        $this->process->setTimeout(null)->start();
        $until = hrtime(true) + Barrier::nanoseconds();
        while (! str_contains($this->process->getOutput(), "\n")) {
            if (! $this->process->isRunning() || hrtime(true) > $until) {
                $this->stop();
                throw new \RuntimeException('Local wire fixture failed to start: '.$this->process->getErrorOutput());
            }
            usleep(2_000);
        }
        $this->ports = json_decode(trim($this->process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array{key: string, cert: string} */
    private static function certificatePair(): array
    {
        if (self::$cachedCertificate !== null) {
            return self::$cachedCertificate;
        }

        $tmpDir = sys_get_temp_dir().'/wire-cert-'.bin2hex(random_bytes(8));
        mkdir($tmpDir, 0700);
        try {
            $certificate = new Process(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
                '-subj', '/CN=fixture.test', '-addext', 'subjectAltName=DNS:fixture.test',
                '-keyout', $tmpDir.'/key.pem', '-out', $tmpDir.'/cert.pem']);
            $certificate->mustRun();
            $key = file_get_contents($tmpDir.'/key.pem');
            $cert = file_get_contents($tmpDir.'/cert.pem');
            if ($key === false || $cert === false) {
                throw new \RuntimeException('Failed to read generated fixture TLS keypair.');
            }

            return self::$cachedCertificate = ['key' => $key, 'cert' => $cert];
        } finally {
            @unlink($tmpDir.'/key.pem');
            @unlink($tmpDir.'/cert.pem');
            @rmdir($tmpDir);
        }
    }

    public function url(string $path, bool $tls = false, string $host = 'fixture.test'): SafeUrl
    {
        return new SafeUrl(($tls ? 'https' : 'http').'://'.$host.':'.$this->ports[$tls ? 'tls' : 'http'].$path);
    }

    public function policy(): UrlPolicy
    {
        return new UrlPolicy([
            CanonicalOrigin::fromUrl($this->url('/')->reveal()),
            CanonicalOrigin::fromUrl($this->url('/', true)->reveal()),
            CanonicalOrigin::fromUrl($this->url('/', false, 'second.test')->reveal()),
        ], ['fixture.test' => ['127.0.0.1'], 'second.test' => ['127.0.0.1']]);
    }

    /** @param array<string, string> $headers */
    public function respond(string $path, string $body, int $status = 200, array $headers = [], string $method = 'GET', bool $replace = false, bool $drop = false, bool $recordBody = false, ?string $bodyContains = null): void
    {
        $key = $method.' '.$path;
        if ($replace) {
            $this->responses[$key] = [];
        }
        $this->responses[$key][] = ['status' => $status, 'headers' => (object) $headers, 'body_base64' => base64_encode($body), 'drop' => $drop, 'record_body' => $recordBody, 'body_contains' => $bodyContains];
        file_put_contents($this->root.'/responses.tmp', json_encode($this->responses, JSON_THROW_ON_ERROR));
        rename($this->root.'/responses.tmp', $this->root.'/responses.json');
    }

    /** @return list<array<string, mixed>> */
    public function receipts(): array
    {
        if (! is_file($this->root.'/requests.jsonl')) {
            return [];
        }

        return array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($this->root.'/requests.jsonl', FILE_IGNORE_NEW_LINES));
    }

    public function errors(): string
    {
        return $this->process->getErrorOutput();
    }

    public function stop(): void
    {
        if (isset($this->process)) {
            $this->process->stop(0.5);
        }
        foreach (glob($this->root.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->root)) {
            rmdir($this->root);
        }
    }
}
