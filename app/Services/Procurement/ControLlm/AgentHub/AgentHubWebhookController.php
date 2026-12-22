<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use App\Services\Procurement\Process\Infrastructure\DatabaseFailureClassifier;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Carbon\CarbonImmutable;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Async\AsyncOperationWake;
use ControLlm\Contracts\Security\CredentialResolver;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Errors\WebhookBufferUnavailableException;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use LogicException;
use PDOException;
use RedisException;

/**
 * Receives signed AgentHub job status webhooks (HMAC-SHA256, ±300s timestamp window, event_id dedup)
 * and wakes waiting host work within the same database transaction without outbound HTTP calls.
 */
final readonly class AgentHubWebhookController
{
    private const int MAX_TIMESTAMP_SKEW_SECONDS = 300;

    private const int MAX_JSON_DEPTH = 16;

    private const int MAX_BODY_BYTES = 65_536;

    public function __construct(
        private AsyncOperationRepository $operations,
        private AsyncOperationWake $wake,
        private ControLlmOptions $options = new ControLlmOptions,
        private ?AgentHubOptions $agentHubOptions = null,
        private ?CredentialResolver $credentials = null,
        private ProcessTransaction $transactions = new ProcessTransaction,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return $this->json(['error' => 'Webhook payload too large.'], 413);
        }

        $connectionId = $this->resolveRequestConnectionId($request);
        if ($connectionId === null) {
            return $this->json(['error' => 'Invalid webhook connection parameter.'], 401);
        }

        $secret = $this->resolveWebhookSecret($connectionId);
        if ($secret === null) {
            return $this->json(['error' => 'Webhook verification is not configured.'], 401);
        }

        $parsedSignature = $this->parseSignatureHeader($request->header('X-AgentHub-Signature-256'));
        if ($parsedSignature === null) {
            return $this->json(['error' => 'Missing or malformed webhook signature.'], 401);
        }

        [$timestamp, $providedV1] = $parsedSignature;
        $now = CarbonImmutable::now()->getTimestamp();
        if (abs($now - $timestamp) > self::MAX_TIMESTAMP_SKEW_SECONDS) {
            return $this->json(['error' => 'Expired webhook timestamp.'], 401);
        }

        $expectedV1 = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
        if (! hash_equals($expectedV1, $providedV1)) {
            return $this->json(['error' => 'Invalid webhook signature.'], 401);
        }

        $payload = $this->decodePayload($rawBody);
        if ($payload === null) {
            return $this->json(['error' => 'Invalid webhook payload.'], 422);
        }

        if (array_key_exists('connection_id', $payload)) {
            $signed = $payload['connection_id'];
            if (! is_string($signed) || ! self::isValidConnectionId($signed) || ! hash_equals($connectionId, $signed)) {
                return $this->json(['error' => 'Webhook connection mismatch.'], 401);
            }
        } elseif (self::requireSignedConnection($connectionId)) {
            return $this->json(['error' => 'Missing signed webhook connection_id.'], 401);
        }

        $eventId = $payload['event_id'] ?? null;
        $jobId = $payload['job_id'] ?? null;
        $status = AsyncOperationStatus::fromHub($payload['status'] ?? null);
        if (! is_string($eventId) || ! Str::isUuid($eventId)
            || ! is_string($jobId) || ! Str::isUuid($jobId)
            || $status === null || ! $status->isReportedByHub()) {
            return $this->json(['error' => 'Invalid webhook payload.'], 422);
        }
        $eventId = strtolower($eventId);
        $jobId = strtolower($jobId);

        if (! $status->isTerminal()) {
            return $this->json(['ignored' => true], 200);
        }

        $defaultConnection = DB::getDefaultConnection();
        if ($this->options->connection !== $defaultConnection) {
            throw new LogicException(sprintf(
                'AgentHub webhook requires ControLlm connection (%s) to match the default Process connection (%s).',
                $this->options->connection,
                $defaultConnection,
            ));
        }

        try {
            $response = $this->transactions->run(function () use ($connectionId, $jobId, $eventId, $status): array {
                $result = $this->operations->recordWebhook($connectionId, $jobId, $eventId, $status);

                if ($result['outcome'] === 'ignored') {
                    return ['body' => ['ignored' => true], 'status' => 200, 'headers' => []];
                }

                if ($result['outcome'] === 'duplicate') {
                    return ['body' => ['duplicate' => true], 'status' => 200, 'headers' => []];
                }

                if ($result['outcome'] === 'buffered') {
                    return ['body' => ['ok' => true, 'buffered' => true, 'work_woken' => false], 'status' => 202, 'headers' => []];
                }

                $physicalCallId = $result['physical_call_id'];
                $woken = $physicalCallId !== null && $this->wake->wakeForPhysicalCall($physicalCallId);

                return ['body' => ['ok' => true, 'work_woken' => $woken], 'status' => 200, 'headers' => []];
            });
        } catch (WebhookBufferUnavailableException|LockTimeoutException|RedisException) {
            return $this->json(
                ['error' => 'Webhook buffer temporarily unavailable.'],
                503,
                ['Retry-After' => '5'],
            );
        } catch (PDOException $failure) {
            if (! DatabaseFailureClassifier::isTransient($failure)) {
                throw $failure;
            }

            return $this->json(
                ['error' => 'Webhook storage temporarily unavailable.'],
                503,
                ['Retry-After' => '5'],
            );
        }

        return $this->json($response['body'], $response['status'], $response['headers']);
    }

    public static function isValidConnectionId(string $value): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $value) === 1;
    }

    public static function requireSignedConnection(string $connectionId): bool
    {
        $connections = config('llm.agenthub.connections');
        if (! is_array($connections)
            || ! array_key_exists($connectionId, $connections)
            || ! is_array($connections[$connectionId])) {
            return true;
        }

        return filter_var($connections[$connectionId]['webhook_require_signed_connection'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
    }

    public static function configuredSecretKey(string $connectionId): ?string
    {
        $connections = config('llm.agenthub.connections');
        if (! is_array($connections)
            || ! array_key_exists($connectionId, $connections)
            || ! is_array($connections[$connectionId])) {
            return null;
        }

        $configuredKey = $connections[$connectionId]['webhook_secret_key'] ?? null;
        if (is_string($configuredKey) && trim($configuredKey) !== '') {
            return trim($configuredKey);
        }

        return $connectionId === 'default' ? 'agenthub_webhook_secret' : null;
    }

    private function resolveRequestConnectionId(Request $request): ?string
    {
        $rawQuery = $request->server->get('QUERY_STRING', '');
        if (! is_string($rawQuery)) {
            return null;
        }
        try {
            $connection = self::queryConnection($rawQuery);
        } catch (\InvalidArgumentException) {
            return null;
        }

        // Reject discrepancies with PHP parsing or middleware normalization.
        $query = $request->query->all();
        if (array_key_exists('connection', $query) !== ($connection !== null)
            || ($query['connection'] ?? null) !== $connection) {
            return null;
        }

        return $connection ?? 'default';
    }

    /** Parse before PHP can collapse repeated keys or Laravel can trim the value. */
    public static function queryConnection(string $rawQuery): ?string
    {
        $connection = null;
        foreach (explode('&', $rawQuery) as $pair) {
            $parts = explode('=', $pair, 2);
            $key = urldecode($parts[0]);
            if ($key !== 'connection' && ! str_starts_with($key, 'connection[')) {
                continue;
            }

            $value = urldecode($parts[1] ?? '');
            if ($connection !== null || $key !== 'connection' || ! self::isValidConnectionId($value)) {
                throw new \InvalidArgumentException('Некорректный или повторный параметр connection.');
            }
            $connection = $value;
        }

        return $connection;
    }

    private function resolveWebhookSecret(string $connectionId): ?string
    {
        $secretKey = self::configuredSecretKey($connectionId);
        if ($secretKey === null) {
            return null;
        }

        $credentials = config('llm.credentials');
        $fromLlmConfig = is_array($credentials) && array_key_exists($secretKey, $credentials)
            ? $credentials[$secretKey]
            : null;
        if (is_string($fromLlmConfig) && $fromLlmConfig !== '') {
            return $fromLlmConfig;
        }

        if ($connectionId === 'default' && $this->agentHubOptions !== null && $this->agentHubOptions->webhookSecret->isPresent()) {
            $secret = $this->agentHubOptions->webhookSecret->reveal();

            return $secret !== '' ? $secret : null;
        }

        $secret = $this->credentials?->resolve($secretKey);

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /** @return array{0: int, 1: string}|null */
    private function parseSignatureHeader(?string $header): ?array
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        $timestamp = null;
        $signature = null;

        foreach (explode(',', $header) as $segment) {
            $trimmed = trim($segment);
            $parts = explode('=', $trimmed, 2);
            if (count($parts) !== 2) {
                return null;
            }
            [$key, $value] = $parts;
            if ($key === 't') {
                if ($timestamp !== null || preg_match('/^\d{1,12}$/', $value) !== 1) {
                    return null;
                }
                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                if ($signature !== null || preg_match('/^[0-9a-fA-F]{64}$/', $value) !== 1) {
                    return null;
                }
                $signature = strtolower($value);
            } else {
                return null;
            }
        }

        if ($timestamp === null || $signature === null) {
            return null;
        }

        return [$timestamp, $signature];
    }

    /** @return array<array-key, mixed>|null */
    private function decodePayload(string $rawBody): ?array
    {
        if ($rawBody === '') {
            return null;
        }

        try {
            $decoded = json_decode($rawBody, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function json(array $body, int $status, array $headers = []): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store', ...$headers]);
    }
}
