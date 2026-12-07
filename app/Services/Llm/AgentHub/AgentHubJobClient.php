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
use GuzzleHttp\Psr7\MultipartStream;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class AgentHubJobClient
{
    public function __construct(private ?RequestRepository $requests = null) {}

    /** @param \Closure(string, string, ?string=, ?string=): Response $exchange */
    public function uploadFile(\Closure $exchange, string $name, string $bytes): string
    {
        $file = new MultipartStream([
            ['name' => 'purpose', 'contents' => 'user_data'],
            ['name' => 'file', 'filename' => $name, 'contents' => $bytes, 'headers' => ['Content-Type' => 'application/octet-stream']],
        ]);
        $response = $exchange('POST', '/v1/files', (string) $file, 'multipart/form-data; boundary='.$file->getBoundary());
        $status = $response->status();
        if (in_array($status, [400, 413, 415, 422], true)) {
            throw new OperationDenied('agenthub_upload_input_rejected');
        }
        if ($status >= 400 && $status < 500 && ! in_array($status, [408, 409, 425, 429], true)) {
            throw new OperationDenied('agenthub_upload_access_denied');
        }
        $value = $response->json();
        if ($status !== 201 || ! is_array($value) || ! is_string($value['id'] ?? null) || ! Str::isUuid($value['id'])
            || (array_key_exists('sha256', $value) && $value['sha256'] !== hash('sha256', $bytes))
            || (array_key_exists('bytes', $value) && $value['bytes'] !== strlen($bytes))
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
