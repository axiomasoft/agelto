<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider\Async;

use App\Enums\Llm\ExecutionVia;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\ProviderErrorKind;

final readonly class AgentHubFailurePolicy
{
    public const int MAX_NONBILLABLE_RETRY_ATTEMPTS = 3;

    public static function knownFailureReason(AgentHubWireCodec $codec, VerifiedReceipt $receipt): BlockedReason
    {
        $hubCode = AgentHubReceiptPolicy::extractHubErrorCode($receipt->body);
        if ($hubCode !== null && strtolower(trim($hubCode)) === 'ingest_invalid_input') {
            return BlockedReason::DocumentQuality;
        }
        if ($receipt->status !== 200) {
            return BlockedReason::InvalidRecipeConfiguration;
        }
        $remote = $codec->remoteReceipt($receipt);

        return in_array($remote['status'] ?? null, ['COMPLETED', 'VALIDATION_FAILED'], true)
            ? BlockedReason::AiResponseInvalid : BlockedReason::PolicyReview;
    }

    public static function isSubscriptionCliContext(PinnedLlmContext $context): bool
    {
        $billingMode = $context->billingMode ?? ($context->options['billing_mode'] ?? null);
        $executionVia = $context->options['execution_via'] ?? null;

        return $billingMode === 'subscription_quota' || $executionVia === ExecutionVia::AgentHubCli->value;
    }

    public static function isRetryBudgetExhausted(int $attemptedCalls): bool
    {
        return $attemptedCalls >= self::MAX_NONBILLABLE_RETRY_ATTEMPTS;
    }

    /**
     * Resolves an HTTP probe status & JSON body for SmartTargetResolver::handleProviderFailure(),
     * normalizing proven-$0 subscription CLI timeouts to transient 503 service_unavailable so
     * FailureDispositionHandler applies cooldown and resolves failover instead of ignoring Timeout.
     *
     * @param  array<string, string|list<string>>  $headers
     * @return array{http_status: int, body: string, hub_error_code: ?string}|null
     */
    public static function resolveFailureProbeEnvelope(
        int $receiptStatus,
        string $receiptBody,
        array $headers = [],
        bool $treatTimeoutAsServiceUnavailable = false,
    ): ?array {
        $status = $receiptStatus;
        $body = $receiptBody;
        $resolvedCode = AgentHubReceiptPolicy::extractHubErrorCode($receiptBody);

        if ($receiptStatus === 200) {
            try {
                $envelope = CanonicalJson::decodeAssocObject($receiptBody);
                $rawRemote = $envelope['receipt'] ?? null;
                if (! is_string($rawRemote)) {
                    return null;
                }
                $remote = CanonicalJson::decodeAssocObject($rawRemote);
                $attempts = is_array($remote['attempts'] ?? null) ? $remote['attempts'] : [];
                $lastKey = array_key_last($attempts);
                $lastAttempt = $lastKey !== null ? ($attempts[$lastKey] ?? null) : null;

                $resolvedCode = self::extractTerminalErrorCode($remote, $attempts);
                $rawAttemptError = is_array($lastAttempt) && is_string($lastAttempt['error'] ?? null)
                    ? $lastAttempt['error']
                    : null;

                if (is_array($lastAttempt) && is_int($lastAttempt['http_status'] ?? null)) {
                    $status = $lastAttempt['http_status'];
                } elseif ($resolvedCode !== null) {
                    $status = self::httpStatusForHubErrorCode($resolvedCode);
                } else {
                    return null;
                }

                if ($resolvedCode !== null) {
                    $payload = [
                        'error_code' => $resolvedCode,
                        'status' => is_string($remote['status'] ?? null) ? $remote['status'] : 'FAILED',
                        'attempts' => $attempts,
                    ];
                    if ($rawAttemptError !== null && $rawAttemptError !== '') {
                        $payload['error'] = $rawAttemptError;
                    }
                    $body = CanonicalJson::encode($payload);
                } elseif ($rawAttemptError !== null) {
                    $body = $rawAttemptError;
                }
            } catch (\Throwable) {
                return null;
            }
        }

        if ($treatTimeoutAsServiceUnavailable) {
            $classification = (new AgentHubReceiptPolicy)->classifyHttpError($status, $body, $headers);
            if ($classification->kind === ProviderErrorKind::Timeout) {
                $status = 503;
                $body = CanonicalJson::encode([
                    'error_code' => 'service_unavailable',
                    'original_error_code' => $resolvedCode ?? 'timeout',
                ]);
            }
        }

        return [
            'http_status' => $status,
            'body' => $body,
            'hub_error_code' => $resolvedCode,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $remote
     * @param  array<array-key, mixed>  $attempts
     */
    private static function extractTerminalErrorCode(array $remote, array $attempts): ?string
    {
        foreach (array_reverse($attempts) as $attempt) {
            if (is_array($attempt) && is_string($attempt['error_code'] ?? null) && trim($attempt['error_code']) !== '') {
                return trim($attempt['error_code']);
            }
        }

        $remoteErrorCode = is_string($remote['error_code'] ?? null) ? trim($remote['error_code']) : null;

        return ($remoteErrorCode !== null && $remoteErrorCode !== '') ? $remoteErrorCode : null;
    }

    private static function httpStatusForHubErrorCode(string $errorCode): int
    {
        return match (strtolower(trim($errorCode))) {
            'quota_budget_exceeded', 'billing_hard_limit_reached', 'payment_required', 'credit_balance_exhausted', 'insufficient_quota' => 402,
            'auth_required', 'invalid_token', 'unauthorized', 'invalid_api_key' => 401,
            'policy_denied' => 403,
            'quota_exhausted', 'rate_limit', 'rate_limit_exceeded', 'too_many_requests', 'concurrent_job_limit' => 429,
            'timeout', 'gateway_timeout', 'print_timeout' => 504,
            'pool_busy', 'route_unavailable', 'no_eligible_route', 'node_unavailable',
            'provider_error', 'service_unavailable', 'upstream_error', 'upstream_unavailable' => 503,
            'validation_failed', 'invalid_request', 'ingest_invalid_input' => 422,
            default => 502,
        };
    }
}
