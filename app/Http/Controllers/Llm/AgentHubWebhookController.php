<?php

declare(strict_types=1);

namespace App\Http\Controllers\Llm;

use App\Enums\Llm\AsyncOperationStatus;
use App\Repositories\Llm\Async\AsyncOperationRepository;
use App\Services\Llm\AgentHub\AgentHubWebhookWake;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Receives signed AgentHub job status webhooks (HMAC-SHA256) and wakes waiting
 * Process Core work within the same database transaction without outbound HTTP calls.
 */
final readonly class AgentHubWebhookController
{
    private const int MAX_TIMESTAMP_SKEW_SECONDS = 300;

    private const int MAX_JSON_DEPTH = 16;

    public function __construct(
        private AsyncOperationRepository $operations,
        private AgentHubWebhookWake $wake,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $rawConnection = $request->query('connection');
        $connectionId = is_string($rawConnection) && $rawConnection !== '' ? $rawConnection : 'default';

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

        $rawBody = $request->getContent();
        $expectedV1 = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
        if (! hash_equals($expectedV1, $providedV1)) {
            return $this->json(['error' => 'Invalid webhook signature.'], 401);
        }

        $payload = $this->decodePayload($rawBody);
        if ($payload === null) {
            return $this->json(['error' => 'Invalid webhook payload.'], 422);
        }

        [$eventId, $jobId, $status] = $payload;

        if (! $status->isTerminal()) {
            return $this->json(['ignored' => true], 200);
        }

        $response = DB::transaction(function () use ($connectionId, $jobId, $eventId, $status): array {
            $result = $this->operations->recordWebhook($connectionId, $jobId, $eventId, $status);

            if ($result['outcome'] === 'ignored') {
                return ['body' => ['ignored' => true], 'status' => 200];
            }

            if ($result['outcome'] === 'duplicate') {
                return ['body' => ['duplicate' => true], 'status' => 200];
            }

            if ($result['outcome'] === 'buffered') {
                return ['body' => ['ok' => true, 'buffered' => true, 'work_woken' => false], 'status' => 202];
            }

            $physicalCallId = $result['physical_call_id'];
            $woken = $physicalCallId !== null && $this->wake->wakeForPhysicalCall($physicalCallId);

            return ['body' => ['ok' => true, 'work_woken' => $woken], 'status' => 200];
        });

        return $this->json($response['body'], $response['status']);
    }

    private function resolveWebhookSecret(string $connectionId): ?string
    {
        $configuredKey = config("llm.agenthub.connections.{$connectionId}.webhook_secret_key");
        $secretKey = is_string($configuredKey) && $configuredKey !== '' ? $configuredKey : 'agenthub_webhook_secret';
        $secret = config("llm.credentials.{$secretKey}");

        if (! is_string($secret) || $secret === '') {
            return null;
        }

        return $secret;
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

    /** @return array{0: string, 1: string, 2: AsyncOperationStatus}|null */
    private function decodePayload(string $rawBody): ?array
    {
        if ($rawBody === '') {
            return null;
        }

        try {
            $decoded = json_decode($rawBody, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $eventId = $decoded['event_id'] ?? null;
        $jobId = $decoded['job_id'] ?? null;
        $status = AsyncOperationStatus::fromHub($decoded['status'] ?? null);

        if (! is_string($eventId) || ! Str::isUuid($eventId)
            || ! is_string($jobId) || ! Str::isUuid($jobId)
            || $status === null || ! $status->isReportedByHub()) {
            return null;
        }

        return [strtolower($eventId), strtolower($jobId), $status];
    }

    /** @param array<string, mixed> $body */
    private function json(array $body, int $status): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
