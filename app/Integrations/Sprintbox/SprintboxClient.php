<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox;

use App\Integrations\Sprintbox\Dto\TaskStatusDto;
use App\Integrations\Sprintbox\Exceptions\SprintboxApiException;
use App\Integrations\Sprintbox\Exceptions\SprintboxException;
use App\Integrations\Sprintbox\Resources\BackupsResource;
use App\Integrations\Sprintbox\Resources\BoxesResource;
use App\Integrations\Sprintbox\Resources\CatalogResource;
use App\Integrations\Sprintbox\Resources\TasksResource;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class SprintboxClient
{
    public function __construct(
        private readonly SprintboxConfig $config,
    ) {}

    public static function fromConfig(): self
    {
        return new self(SprintboxConfig::fromConfig());
    }

    public function boxes(): BoxesResource
    {
        return new BoxesResource($this);
    }

    public function backups(): BackupsResource
    {
        return new BackupsResource($this);
    }

    public function catalog(): CatalogResource
    {
        return new CatalogResource($this);
    }

    public function tasks(): TasksResource
    {
        return new TasksResource($this);
    }

    /**
     * Выполнить POST-запрос к Sprintbox Customer API и вернуть поле `data`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(string $endpoint, array $payload = []): array
    {
        $normalized = ltrim($endpoint, '/');
        $url = $this->config->baseUrl.'/'.$normalized;
        $secrets = [$this->config->apiKey, $this->config->login];

        try {
            $response = $this->newRequest()->post($url, $payload);
        } catch (Throwable $e) {
            throw new SprintboxException(
                sprintf('Sprintbox request failed on %s: %s', $normalized, $e->getMessage()),
                (int) $e->getCode(),
                $e,
                $secrets,
            );
        }

        return $this->decodeResponse($normalized, $response, $secrets);
    }

    /**
     * Дождаться завершения асинхронной задачи (`status/show`).
     */
    public function waitForTask(
        string $taskId,
        int $timeoutSeconds = 180,
        int $pollIntervalSeconds = 3,
    ): TaskStatusDto {
        $deadline = microtime(true) + max(1, $timeoutSeconds);

        while (true) {
            $status = $this->tasks()->status($taskId);

            if ($status->isFinished() || $status->isFailed()) {
                return $status;
            }

            if (microtime(true) >= $deadline) {
                throw new SprintboxException(
                    sprintf('Timed out waiting for Sprintbox task %s (last status: %s)', $taskId, $status->status),
                );
            }

            if ($pollIntervalSeconds > 0) {
                sleep($pollIntervalSeconds);
            }
        }
    }

    private function newRequest(): PendingRequest
    {
        return Http::asJson()
            ->acceptJson()
            ->timeout($this->config->timeout)
            ->withHeaders([
                'AUTH-LOGIN' => $this->config->login,
                'AUTH-KEY' => $this->config->apiKey,
            ])
            ->retry(
                $this->config->retryTimes,
                $this->config->retrySleepMs,
                static function (Throwable $exception): bool {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    if ($exception instanceof RequestException) {
                        return $exception->response->serverError();
                    }

                    return false;
                },
                throw: false,
            );
    }

    /**
     * @param  list<string>  $secrets
     * @return array<string, mixed>
     */
    private function decodeResponse(string $endpoint, Response $response, array $secrets): array
    {
        $decoded = $response->json();
        /** @var array<string, mixed>|null $body */
        $body = is_array($decoded) ? $decoded : null;

        $errorBlock = is_array($body) && isset($body['error']) ? $body['error'] : null;
        $hasError = $errorBlock !== null && $errorBlock !== false && $errorBlock !== '';

        if ($response->failed() || $hasError) {
            [$errorCode, $errorDescription] = $this->extractError($errorBlock, $response);

            throw new SprintboxApiException(
                endpoint: $endpoint,
                httpStatus: $response->status(),
                apiErrorCode: $errorCode,
                apiErrorDescription: $errorDescription,
                responseBody: $body,
                secrets: $secrets,
            );
        }

        if (! is_array($body)) {
            throw new SprintboxException(
                sprintf('Invalid JSON response from Sprintbox on %s (HTTP %d)', $endpoint, $response->status()),
                $response->status(),
                null,
                $secrets,
            );
        }

        $data = $body['data'] ?? [];
        if (! is_array($data)) {
            return ['value' => $data];
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private function extractError(mixed $errorBlock, Response $response): array
    {
        if (is_array($errorBlock)) {
            $code = isset($errorBlock['code']) && (is_string($errorBlock['code']) || is_int($errorBlock['code']))
                ? (string) $errorBlock['code']
                : null;
            $desc = isset($errorBlock['description']) && is_string($errorBlock['description'])
                ? $errorBlock['description']
                : (isset($errorBlock['message']) && is_string($errorBlock['message'])
                    ? $errorBlock['message']
                    : json_encode($errorBlock, JSON_UNESCAPED_UNICODE));

            return [$code, (string) $desc];
        }

        if (is_string($errorBlock) && $errorBlock !== '') {
            return [null, $errorBlock];
        }

        $rawBody = trim($response->body());

        return [null, $rawBody !== '' ? mb_substr($rawBody, 0, 300) : 'HTTP '.$response->status()];
    }
}
