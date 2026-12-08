<?php

declare(strict_types=1);

namespace App\Services\Llm\AgentHub;

use App\Dto\Llm\Requests\AuthorizedProviderOperation;
use App\Exceptions\Llm\OperationDenied;
use App\Repositories\Llm\Request\RequestRepository;
use App\Services\Llm\Execution\ProviderSendGate;
use App\Services\Llm\Execution\ProviderTransportOutcome;
use App\Services\Llm\Execution\ProviderWireRequest;
use App\Services\Llm\Execution\SendClaimResult;
use App\Support\Database\TransactionGuard;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class AgentHubJobClient
{
    public const int MAX_MULTIPART_BYTES = 53_477_376;

    public function __construct(private ?RequestRepository $requests = null) {}

    /** @param \Closure(string, string, mixed=, ?string=, ?string=, ?int=): Response $exchange */
    public function uploadFile(\Closure $exchange, string $name, string $bytes): string
    {
        $bytesLen = strlen($bytes);
        $bytesHash = hash('sha256', $bytes);
        [$boundary, $safeFilename, $prefix, $suffix] = self::multipartEnvelope($name);
        if ($bytesLen > self::MAX_MULTIPART_BYTES - strlen($prefix) - strlen($suffix)) {
            throw new OperationDenied('agenthub_upload_input_rejected');
        }
        $multipart = $prefix.$bytes.$suffix;
        $bytes = '';
        $response = $exchange('POST', '/v1/files', $multipart, 'multipart/form-data; boundary='.$boundary);
        $multipart = '';

        return $this->parseUploadResponse($response, $safeFilename, $bytesLen, $bytesHash);
    }

    /**
     * Streams RFC 7578 multipart payload through a disk-backed temporary spool (O(1) RAM)
     * while incrementally verifying byte count, 51 MiB wire ceiling, and SHA-256 digest before sending.
     *
     * @param  \Closure(string, string, mixed=, ?string=, ?string=, ?int=): Response  $exchange
     * @param  resource  $stream
     */
    public function uploadFileStream(\Closure $exchange, string $name, mixed $stream, int $expectedBytes, string $expectedSha256): string
    {
        if (! is_resource($stream) || $expectedBytes < 0) {
            throw new \InvalidArgumentException('Readable stream resource and non-negative byte length are required.');
        }

        [$boundary, $safeFilename, $prefix, $suffix] = self::multipartEnvelope($name);
        $envelopeOverhead = strlen($prefix) + strlen($suffix);
        if ($expectedBytes > self::MAX_MULTIPART_BYTES - $envelopeOverhead) {
            throw new OperationDenied('agenthub_upload_input_rejected');
        }

        $spool = tmpfile();
        if (! is_resource($spool)) {
            throw new OperationDenied('provider_upload_unavailable');
        }

        try {
            $fileHashCtx = hash_init('sha256');
            $multipartHashCtx = hash_init('sha256');
            $totalBytes = 0;

            self::writeAll($spool, $prefix);
            hash_update($multipartHashCtx, $prefix);

            while (! feof($stream)) {
                $chunk = fread($stream, 65_536);
                if ($chunk === false) {
                    throw new OperationDenied('agenthub_upload_integrity_mismatch');
                }
                if ($chunk === '') {
                    continue;
                }
                $totalBytes += strlen($chunk);
                if ($totalBytes > self::MAX_MULTIPART_BYTES - $envelopeOverhead) {
                    throw new OperationDenied('agenthub_upload_input_rejected');
                }
                if ($totalBytes > $expectedBytes) {
                    throw new OperationDenied('agenthub_upload_integrity_mismatch');
                }
                hash_update($fileHashCtx, $chunk);
                hash_update($multipartHashCtx, $chunk);
                self::writeAll($spool, $chunk);
            }

            $actualSha256 = hash_final($fileHashCtx);
            if ($totalBytes !== $expectedBytes || ! hash_equals($expectedSha256, $actualSha256)) {
                throw new OperationDenied('agenthub_upload_integrity_mismatch');
            }

            self::writeAll($spool, $suffix);
            hash_update($multipartHashCtx, $suffix);
            if (! fflush($spool) || ! rewind($spool)) {
                throw new OperationDenied('provider_upload_unavailable');
            }

            $multipartSha256 = hash_final($multipartHashCtx);
            $multipartBytes = $envelopeOverhead + $totalBytes;
            if ($multipartBytes > self::MAX_MULTIPART_BYTES) {
                throw new OperationDenied('agenthub_upload_input_rejected');
            }

            $response = $exchange(
                'POST',
                '/v1/files',
                $spool,
                'multipart/form-data; boundary='.$boundary,
                $multipartSha256,
                $multipartBytes,
            );
        } finally {
            fclose($spool);
        }

        return $this->parseUploadResponse($response, $safeFilename, $expectedBytes, $expectedSha256);
    }

    public static function sanitizeFilename(string $name): string
    {
        return str_replace(["\r", "\n", '"', '\\', "\0"], '_', $name);
    }

    /** @param resource $target */
    private static function writeAll(mixed $target, string $data): void
    {
        $length = strlen($data);
        $writtenTotal = 0;
        while ($writtenTotal < $length) {
            $written = fwrite($target, substr($data, $writtenTotal));
            if ($written === false || $written === 0) {
                throw new OperationDenied('provider_upload_unavailable');
            }
            $writtenTotal += $written;
        }
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private static function multipartEnvelope(string $name): array
    {
        $boundary = 'agelto-'.bin2hex(random_bytes(16));
        $safeFilename = self::sanitizeFilename($name);
        $prefix = "--{$boundary}\r\n"
            ."Content-Disposition: form-data; name=\"purpose\"\r\n\r\n"
            ."user_data\r\n"
            ."--{$boundary}\r\n"
            ."Content-Disposition: form-data; name=\"file\"; filename=\"{$safeFilename}\"\r\n"
            ."Content-Type: application/octet-stream\r\n\r\n";
        $suffix = "\r\n--{$boundary}--\r\n";

        return [$boundary, $safeFilename, $prefix, $suffix];
    }

    private function parseUploadResponse(Response $response, string $safeFilename, int $expectedBytes, string $expectedSha256): string
    {
        $status = $response->status();
        if (in_array($status, [400, 413, 415, 422], true)) {
            throw new OperationDenied('agenthub_upload_input_rejected');
        }
        if ($status >= 400 && $status < 500 && ! in_array($status, [408, 409, 425, 429], true)) {
            throw new OperationDenied('agenthub_upload_access_denied');
        }
        $value = $response->json();
        if ($status !== 201 || ! is_array($value) || ! is_string($value['id'] ?? null) || ! Str::isUuid($value['id'])
            || (array_key_exists('sha256', $value) && $value['sha256'] !== $expectedSha256)
            || (array_key_exists('bytes', $value) && $value['bytes'] !== $expectedBytes)
            || (array_key_exists('filename', $value) && $value['filename'] !== $safeFilename)
            || (! isset($value['sha256']) && (! isset($value['bytes']) || ! isset($value['filename'])))) {
            throw new OperationDenied('provider_unavailable');
        }

        return $value['id'];
    }

    public function submitJob(AuthorizedProviderOperation $operation, ProviderWireRequest $wire, ProviderSendGate $gate): SendClaimResult|ProviderTransportOutcome
    {
        TransactionGuard::forbidActive('AgentHub submit');
        $claim = $gate->claimSend($operation, $wire);
        if ($claim->transport === null) {
            return $claim;
        }
        try {
            $response = $claim->transport->sendOnce($wire);
        } catch (\Throwable $failure) {
            $requests = $this->requests ?? app(RequestRepository::class);
            DB::transaction(fn () => $requests->interruptLocked($requests->get($operation->physicalCallId)));

            throw $failure;
        }
        try {
            $gate->recordTransportOutcome($operation->physicalCallId, $response);
        } catch (\Throwable $failure) {
            report($failure);
        }

        return $response;
    }

    /** @param \Closure(string, string, ?string=, ?string=): Response $exchange */
    public function getJob(\Closure $exchange, string $id): Response
    {
        return $exchange('GET', $this->jobPath($id));
    }

    /** @param \Closure(string, string, ?string=, ?string=): Response $exchange */
    public function lookupByIdempotencyKey(\Closure $exchange, string $key): Response
    {
        return $exchange('GET', '/v1/jobs/by-idempotency/'.self::uuid($key));
    }

    /** @param \Closure(string, string, ?string=, ?string=): Response $exchange */
    public function getReceipt(\Closure $exchange, string $id): Response
    {
        return $exchange('GET', $this->jobPath($id).'/receipt');
    }

    /** @param \Closure(string, string, ?string=, ?string=): Response $exchange */
    public function getResult(\Closure $exchange, string $id): Response
    {
        return $exchange('GET', $this->jobPath($id).'/result');
    }

    /** @param \Closure(string, string, ?string=, ?string=): Response $exchange */
    public function cancelJob(\Closure $exchange, string $id): Response
    {
        return $exchange('POST', $this->jobPath($id).'/cancel');
    }

    private function jobPath(string $id): string
    {
        return '/v1/jobs/'.self::uuid($id);
    }

    private static function uuid(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new \InvalidArgumentException('Invalid AgentHub resource ID.');
        }

        return $id;
    }
}
