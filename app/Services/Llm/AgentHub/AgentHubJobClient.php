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
    public function __construct(private ?RequestRepository $requests = null) {}

    /** @param \Closure(string, string, ?string=, ?string=): Response $exchange */
    public function uploadFile(\Closure $exchange, string $name, string $bytes): string
    {
        $bytesLen = strlen($bytes);
        $bytesHash = hash('sha256', $bytes);
        [$boundary, $prefix, $suffix] = self::multipartEnvelope($name);
        $multipart = $prefix.$bytes.$suffix;
        $bytes = '';
        $response = $exchange('POST', '/v1/files', $multipart, 'multipart/form-data; boundary='.$boundary);
        $multipart = '';

        return $this->parseUploadResponse($response, $name, $bytesLen, $bytesHash);
    }

    /**
     * @param  \Closure(string, string, ?string=, ?string=): Response  $exchange
     * @param  resource  $stream
     */
    public function uploadFileStream(\Closure $exchange, string $name, mixed $stream, int $expectedBytes, string $expectedSha256): string
    {
        if (! is_resource($stream) || $expectedBytes < 0) {
            throw new \InvalidArgumentException('Readable stream resource and non-negative byte length are required.');
        }

        [$boundary, $prefix, $suffix] = self::multipartEnvelope($name);
        $hashCtx = hash_init('sha256');
        $totalBytes = 0;
        $multipart = $prefix;

        while (! feof($stream)) {
            $chunk = fread($stream, 65_536);
            if ($chunk === false) {
                $multipart = '';
                throw new OperationDenied('agenthub_upload_integrity_mismatch');
            }
            if ($chunk === '') {
                continue;
            }
            $totalBytes += strlen($chunk);
            if ($totalBytes > $expectedBytes) {
                $multipart = '';
                throw new OperationDenied('agenthub_upload_integrity_mismatch');
            }
            hash_update($hashCtx, $chunk);
            $multipart .= $chunk;
        }

        $actualSha256 = hash_final($hashCtx);
        if ($totalBytes !== $expectedBytes || ! hash_equals($expectedSha256, $actualSha256)) {
            $multipart = '';
            throw new OperationDenied('agenthub_upload_integrity_mismatch');
        }

        $multipart .= $suffix;
        $response = $exchange('POST', '/v1/files', $multipart, 'multipart/form-data; boundary='.$boundary);
        $multipart = '';

        return $this->parseUploadResponse($response, $name, $expectedBytes, $expectedSha256);
    }

    /** @return array{0: string, 1: string, 2: string} */
    private static function multipartEnvelope(string $name): array
    {
        $boundary = 'agelto-'.bin2hex(random_bytes(16));
        $safeFilename = str_replace(["\r", "\n", '"', '\\', "\0"], '_', $name);
        $prefix = "--{$boundary}\r\n"
            ."Content-Disposition: form-data; name=\"purpose\"\r\n\r\n"
            ."user_data\r\n"
            ."--{$boundary}\r\n"
            ."Content-Disposition: form-data; name=\"file\"; filename=\"{$safeFilename}\"\r\n"
            ."Content-Type: application/octet-stream\r\n\r\n";
        $suffix = "\r\n--{$boundary}--\r\n";

        return [$boundary, $prefix, $suffix];
    }

    private function parseUploadResponse(Response $response, string $name, int $expectedBytes, string $expectedSha256): string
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
            || (array_key_exists('filename', $value) && $value['filename'] !== $name)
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
