<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use App\Enums\Llm\AgentHubErrorCode;
use App\Enums\Llm\BillingMode;
use App\Enums\Llm\ExecutionVia;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Ai\Execution\ProviderCatalogRepository;
use Closure;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Execution\AsyncReceiptPolicy;
use ControLlm\Contracts\Execution\HeaderAwareReceiptPolicy;
use ControLlm\Contracts\Execution\HttpErrorClassifier;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Domain\Dto\Requests\ProviderErrorClassification;
use ControLlm\Domain\Dto\Requests\ProviderUsage;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderErrorCode;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Override;
use Throwable;

/**
 * Receipt assessment, async limit declaration, and HTTP error classification policy for AgentHub responses.
 */
final readonly class AgentHubReceiptPolicy implements AsyncReceiptPolicy, HeaderAwareReceiptPolicy, HttpErrorClassifier
{
    public const int MAX_TERMINAL_BODY_BYTES = 37_748_736;

    private const int MAX_RETRY_AFTER_SECONDS = 86_400;

    /** @var list<string> */
    public const array CAPACITY_WAIT_CODES = [
        AgentHubErrorCode::PoolBusy->value,
        AgentHubErrorCode::ConcurrentJobLimit->value,
    ];

    /** @var list<string> */
    public const array ROUTE_UNAVAILABLE_CODES = [
        AgentHubErrorCode::RouteUnavailable->value,
        AgentHubErrorCode::NoEligibleRoute->value,
        AgentHubErrorCode::NodeUnavailable->value,
    ];

    /** @var list<string> */
    private const array TRANSIENT_SUBMIT_REJECTION_CODES = [
        AgentHubErrorCode::ConcurrentJobLimit->value,
        AgentHubErrorCode::RateLimit->value,
        AgentHubErrorCode::RateLimitExceeded->value,
        AgentHubErrorCode::TooManyRequests->value,
        AgentHubErrorCode::QuotaExhausted->value,
        AgentHubErrorCode::PoolBusy->value,
        AgentHubErrorCode::RouteUnavailable->value,
        AgentHubErrorCode::NoEligibleRoute->value,
        AgentHubErrorCode::NodeUnavailable->value,
        AgentHubErrorCode::ProviderError->value,
        AgentHubErrorCode::ServiceUnavailable->value,
    ];

    /** @var list<string> */
    private const array TRANSIENT_SUBSCRIPTION_FAILURE_CODES = [
        AgentHubErrorCode::Timeout->value,
        AgentHubErrorCode::GatewayTimeout->value,
        AgentHubErrorCode::PrintTimeout->value,
        AgentHubErrorCode::ProviderError->value,
        AgentHubErrorCode::ServiceUnavailable->value,
        AgentHubErrorCode::UpstreamError->value,
        AgentHubErrorCode::UpstreamUnavailable->value,
        AgentHubErrorCode::PoolBusy->value,
        AgentHubErrorCode::RouteUnavailable->value,
        AgentHubErrorCode::NoEligibleRoute->value,
        AgentHubErrorCode::NodeUnavailable->value,
        AgentHubErrorCode::ConcurrentJobLimit->value,
        AgentHubErrorCode::RateLimit->value,
        AgentHubErrorCode::RateLimitExceeded->value,
        AgentHubErrorCode::TooManyRequests->value,
        AgentHubErrorCode::QuotaExhausted->value,
    ];

    /** @var list<string> */
    private const array STRUCTURAL_CLIENT_REJECTION_CODES = [
        AgentHubErrorCode::IngestInvalidInput->value,
        AgentHubErrorCode::ValidationFailed->value,
        AgentHubErrorCode::InvalidRequest->value,
        AgentHubErrorCode::UnsupportedParameter->value,
    ];

    /** @param (Closure(string): ?bool)|null $thinkingIncludedLookup */
    public function __construct(
        private ?Closure $thinkingIncludedLookup = null,
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    #[Override]
    public function maxTerminalBodyBytes(): int
    {
        return self::MAX_TERMINAL_BODY_BYTES;
    }

    #[Override]
    public function isNonTerminalAsyncStatus(int $httpStatus): bool
    {
        return $httpStatus === 202;
    }

    public static function extractHubErrorCode(string $body): ?string
    {
        return self::extractErrorSignal($body);
    }

    public static function isTransientCapacityOrRouteCode(?string $code): bool
    {
        return self::transientCapacityDeferralCode($code) !== null;
    }

    public static function transientCapacityDeferralCode(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }
        $normalized = strtolower(trim($code));
        if ($normalized === '') {
            return null;
        }
        if (in_array($normalized, self::CAPACITY_WAIT_CODES, true)) {
            return DeferralReason::CapacityWait->value;
        }
        if (in_array($normalized, self::ROUTE_UNAVAILABLE_CODES, true)) {
            return DeferralReason::ProviderUnavailable->value;
        }

        return null;
    }

    /** @param numeric-string $normalizedCost */
    private static function isTransientSubscriptionReceiptFailure(
        string $status,
        bool $isSubscriptionCli,
        string $normalizedCost,
        string $body,
    ): bool {
        if ($status !== 'FAILED' || bccomp($normalizedCost, '0', 8) !== 0) {
            return false;
        }

        $signal = self::extractErrorSignal($body);
        if ($signal === null) {
            return false;
        }

        $normalized = strtolower(trim($signal));
        if (self::isTransientCapacityOrRouteCode($normalized)) {
            return true;
        }

        if (! $isSubscriptionCli) {
            return false;
        }

        return in_array($normalized, self::TRANSIENT_SUBSCRIPTION_FAILURE_CODES, true);
    }

    /** @param array<string, string|list<string>> $headers */
    #[Override]
    public function assess(OperationPurpose $purpose, int $httpStatus, string $body, array $headers = []): ReceiptAssessment
    {
        $unknown = new ReceiptAssessment(ReceiptOutcome::Unknown, null, 'agenthub/1:charge_unproven');
        if ($purpose !== OperationPurpose::Generate) {
            return $unknown;
        }
        if (self::isTransientSubmitRejection($httpStatus, $body)) {
            return new ReceiptAssessment(
                ReceiptOutcome::NonbillableRetry,
                '0',
                'agenthub/1:submit_rejected_transient',
                retryAfterSeconds: self::resolvedRetryAfterSeconds($headers),
            );
        }
        if (self::isPermanentSubmitRejection($httpStatus, $body)) {
            return new ReceiptAssessment(ReceiptOutcome::BilledError, '0', 'agenthub/1:submit_rejected');
        }
        $value = json_decode($body, true);
        if (! is_array($value)) {
            return $unknown;
        }
        $receipt = is_string($value['receipt'] ?? null) ? json_decode($value['receipt'], true) : null;
        if (! is_array($receipt)) {
            return $unknown;
        }
        $status = $receipt['status'] ?? null;
        if ($httpStatus !== 200 || ! is_string($status) || AsyncOperationStatus::fromHub($status)?->isTerminal() !== true
            || $status !== strtoupper($status) || $status === 'UNKNOWN_OUTCOME' || ($receipt['cost_confirmed'] ?? null) !== true
            || ($value['failover_policy'] ?? null) !== 'none') {
            return $unknown;
        }

        try {
            $cost = FinancialAmount::normalize(is_string($receipt['total_cost_usd'] ?? null) ? $receipt['total_cost_usd'] : '');
            $attempts = $receipt['attempts'] ?? null;
            if (! is_array($attempts) || ! array_is_list($attempts)) {
                return $unknown;
            }
            $total = '0';
            $seen = [];
            foreach ($attempts as $attempt) {
                if (! is_array($attempt)) {
                    return $unknown;
                }
                $id = $attempt['attempt_id'] ?? null;
                if (! is_string($id) || isset($seen[$id]) || ($attempt['account_id'] ?? null) !== ($receipt['actual_account_id'] ?? null)
                    || ! is_string($attempt['cost_usd'] ?? null) || ($attempt['status'] ?? null) === 'UNKNOWN_OUTCOME') {
                    return $unknown;
                }
                $seen[$id] = true;
                $total = bcadd($total, FinancialAmount::normalize($attempt['cost_usd']), 8);
            }
            if (bccomp($total, $cost, 8) !== 0
                || ! in_array($mode = $receipt['billing_mode'] ?? null, [BillingMode::SubscriptionQuota->value, BillingMode::MeteredApi->value], true)
                || ($mode === BillingMode::MeteredApi->value && $attempts === [] && ! in_array($status, ['FAILED', 'CANCELLED'], true))
                || ($mode === BillingMode::SubscriptionQuota->value && bccomp($cost, '0', 8) !== 0)) {
                return $unknown;
            }
        } catch (\InvalidArgumentException) {
            return $unknown;
        }

        $result = $value['result'] ?? null;
        $isSubscriptionCli = $mode === BillingMode::SubscriptionQuota->value
            || ($receipt['execution_via'] ?? $value['execution_via'] ?? null) === ExecutionVia::AgentHubCli->value;
        $outcome = match (true) {
            $status === 'COMPLETED' && is_string($result)
                && hash('sha256', $result) === ($receipt['result_sha256'] ?? null) => ReceiptOutcome::Success,
            self::isTransientSubscriptionReceiptFailure($status, $isSubscriptionCli, $cost, $body) => ReceiptOutcome::NonbillableRetry,
            default => ReceiptOutcome::BilledError,
        };

        $model = $receipt['reported_model'] ?? null;
        $thinkingIncludedInOutput = $this->resolveThinkingIncludedInOutput($receipt);

        return new ReceiptAssessment(
            $outcome,
            $cost,
            'agenthub/1:'.$mode,
            $this->usage($receipt['usage'] ?? null, $thinkingIncludedInOutput),
            is_string($model) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._\/:+-]{0,127}$/D', $model) === 1 ? $model : null,
            $outcome === ReceiptOutcome::Success ? 'STOP' : null,
            retryAfterSeconds: $outcome === ReceiptOutcome::NonbillableRetry
                ? self::resolvedRetryAfterSeconds($headers)
                : null,
        );
    }

    public static function isSubmitRejection(int $httpStatus, string $body): bool
    {
        return self::isTransientSubmitRejection($httpStatus, $body)
            || self::isPermanentSubmitRejection($httpStatus, $body);
    }

    private static function isPermanentSubmitRejection(int $httpStatus, string $body): bool
    {
        if ($httpStatus === 409) {
            return self::extractStructuredErrorCode($body) === 'idempotency_conflict';
        }
        if ($httpStatus < 400 || $httpStatus >= 500 || in_array($httpStatus, [408, 425, 429], true)) {
            return false;
        }

        return self::extractStructuredErrorCode($body) !== null;
    }

    public static function isTransientSubmitRejection(int $httpStatus, string $body): bool
    {
        if (! in_array($httpStatus, [429, 502, 503, 504], true)) {
            return false;
        }

        $code = self::extractStructuredErrorCode($body) ?? self::extractErrorSignal($body);
        if ($code === null) {
            return false;
        }

        $normalized = strtolower($code);
        if (self::isTransientCapacityOrRouteCode($normalized)) {
            return true;
        }

        return in_array($httpStatus, [429, 503], true)
            && in_array($normalized, self::TRANSIENT_SUBMIT_REJECTION_CODES, true);
    }

    private static function extractStructuredErrorCode(string $body): ?string
    {
        $payload = json_decode($body, true);
        $error = is_array($payload) ? ($payload['error'] ?? null) : null;
        $code = is_array($error) ? ($error['code'] ?? null) : null;

        return is_string($code) && trim($code) !== '' ? trim($code) : null;
    }

    /** @param array<string, string|list<string>> $headers */
    #[Override]
    public function assessWithHeaders(OperationPurpose $purpose, int $httpStatus, string $body, array $headers): ReceiptAssessment
    {
        return $this->assess($purpose, $httpStatus, $body, $headers);
    }

    /** @param array<string, string|list<string>> $headers */
    #[Override]
    public function classifyHttpError(int $httpStatus, string $body, array $headers = [], ?int $nowUnix = null): ProviderErrorClassification
    {
        $retryAfter = self::resolvedRetryAfterSeconds($headers, $nowUnix);
        $signal = self::extractErrorSignal($body);
        $resolved = $signal !== null ? ProviderErrorCode::tryFromSignal($signal) : null;

        if ($signal !== null) {
            $hubCode = strtolower(trim($signal));
            $mapped = match (AgentHubErrorCode::tryFrom($hubCode)) {
                AgentHubErrorCode::QuotaBudgetExceeded => ProviderErrorCode::BillingHardLimitReached,
                AgentHubErrorCode::QuotaExhausted,
                AgentHubErrorCode::RateLimit,
                AgentHubErrorCode::RateLimitExceeded,
                AgentHubErrorCode::TooManyRequests,
                AgentHubErrorCode::ConcurrentJobLimit => ProviderErrorCode::RateLimitExceeded,
                AgentHubErrorCode::AuthRequired,
                AgentHubErrorCode::InvalidToken,
                AgentHubErrorCode::Unauthorized,
                AgentHubErrorCode::InvalidApiKey => ProviderErrorCode::AuthExpired,
                AgentHubErrorCode::PoolBusy,
                AgentHubErrorCode::RouteUnavailable,
                AgentHubErrorCode::NoEligibleRoute,
                AgentHubErrorCode::NodeUnavailable,
                AgentHubErrorCode::ProviderError,
                AgentHubErrorCode::ServiceUnavailable,
                AgentHubErrorCode::UpstreamError,
                AgentHubErrorCode::UpstreamUnavailable => ProviderErrorCode::ServiceUnavailable,
                AgentHubErrorCode::Timeout, AgentHubErrorCode::GatewayTimeout, AgentHubErrorCode::PrintTimeout => ProviderErrorCode::Timeout,
                AgentHubErrorCode::ContextLengthExceeded => ProviderErrorCode::ContextLengthExceeded,
                default => $resolved,
            };

            if ($mapped !== null) {
                return new ProviderErrorClassification(
                    kind: $mapped->kind(),
                    providerCode: $hubCode,
                    retryAfterSeconds: $retryAfter,
                    pauseBillingGroup: $mapped->isBalanceExhausted(),
                    shouldFailFast: $mapped->kind()->shouldDeactivateAccount(),
                    errorCode: $mapped,
                );
            }

            if (in_array($hubCode, self::STRUCTURAL_CLIENT_REJECTION_CODES, true)) {
                return new ProviderErrorClassification(
                    kind: ProviderErrorKind::ClientRejected,
                    providerCode: $hubCode,
                    retryAfterSeconds: $retryAfter,
                );
            }
        }

        return match (true) {
            $httpStatus === 402 => new ProviderErrorClassification(
                kind: ProviderErrorKind::BalanceExhausted,
                providerCode: $signal ?? ProviderErrorCode::PaymentRequired->value,
                retryAfterSeconds: $retryAfter,
                pauseBillingGroup: true,
                shouldFailFast: true,
                errorCode: ProviderErrorCode::PaymentRequired,
            ),
            $httpStatus === 401 || $httpStatus === 403 => new ProviderErrorClassification(
                kind: ProviderErrorKind::AuthExpired,
                providerCode: $signal ?? ProviderErrorCode::AuthExpired->value,
                retryAfterSeconds: $retryAfter,
                shouldFailFast: true,
                errorCode: ProviderErrorCode::AuthExpired,
            ),
            $httpStatus === 429 => new ProviderErrorClassification(
                kind: ProviderErrorKind::TransientRateLimit,
                providerCode: $signal ?? ProviderErrorCode::RateLimitExceeded->value,
                retryAfterSeconds: $retryAfter,
                errorCode: ProviderErrorCode::RateLimitExceeded,
            ),
            $httpStatus === 408 || $httpStatus === 504 => new ProviderErrorClassification(
                kind: ProviderErrorKind::Timeout,
                providerCode: $signal ?? ProviderErrorCode::Timeout->value,
                retryAfterSeconds: $retryAfter,
                errorCode: ProviderErrorCode::Timeout,
            ),
            $httpStatus >= 500 && $httpStatus <= 599 => new ProviderErrorClassification(
                kind: ProviderErrorKind::ServiceUnavailable,
                providerCode: $signal ?? ProviderErrorCode::ServiceUnavailable->value,
                retryAfterSeconds: $retryAfter,
                errorCode: ProviderErrorCode::ServiceUnavailable,
            ),
            default => new ProviderErrorClassification(
                kind: ProviderErrorKind::Unknown,
                providerCode: $signal,
                retryAfterSeconds: $retryAfter,
            ),
        };
    }

    /** @param array<array-key, mixed> $receipt */
    private function resolveThinkingIncludedInOutput(array $receipt): bool
    {
        $candidates = [];
        foreach (['requested_model', 'reported_model'] as $field) {
            $raw = $receipt[$field] ?? null;
            if (! is_string($raw) || trim($raw) === '') {
                continue;
            }
            $normalized = str_starts_with($raw, 'models/') ? substr($raw, 7) : $raw;
            $candidates[] = $normalized;
            $base = preg_replace('/-\d{4}-\d{2}-\d{2}$/', '', $normalized);
            if (is_string($base) && $base !== '' && $base !== $normalized) {
                $candidates[] = $base;
            }
        }
        $candidates = array_values(array_unique($candidates));

        foreach ($candidates as $modelKey) {
            $resolved = $this->lookupThinkingIncludedInOutput($modelKey);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        foreach ($candidates as $modelKey) {
            if (str_starts_with(strtolower($modelKey), 'gemini-')) {
                return false;
            }
        }
        $provider = is_string($receipt['provider'] ?? null) ? strtolower($receipt['provider']) : null;
        if (in_array($provider, ['gemini', 'agy'], true)) {
            return false;
        }

        return true;
    }

    private static function extractErrorSignal(string $body): ?string
    {
        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            return null;
        }

        if (is_string($decoded['receipt'] ?? null)) {
            $inner = json_decode($decoded['receipt'], true);
            if (is_array($inner)) {
                $decoded = $inner;
            }
        }

        $attempts = $decoded['attempts'] ?? null;
        if (is_array($attempts) && $attempts !== []) {
            foreach (array_reverse($attempts) as $attempt) {
                if (is_array($attempt) && is_string($attempt['error_code'] ?? null) && trim($attempt['error_code']) !== '') {
                    return trim($attempt['error_code']);
                }
            }
        }

        foreach ([
            $decoded['error_code'] ?? null,
            is_array($decoded['error'] ?? null) ? ($decoded['error']['code'] ?? null) : null,
            is_string($decoded['error'] ?? null) ? $decoded['error'] : null,
            $decoded['code'] ?? null,
        ] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /** @param array<string, string|list<string>> $headers */
    private static function resolvedRetryAfterSeconds(array $headers, ?int $nowUnix = null): ?int
    {
        $parsed = ProviderErrorClassification::parseRetryAfterSeconds($headers, $nowUnix)
            ?? self::parseRetryAfterSeconds($headers);

        return $parsed === null ? null : min(self::MAX_RETRY_AFTER_SECONDS, max(1, $parsed));
    }

    /** @param array<string, string|list<string>> $headers */
    private static function parseRetryAfterSeconds(array $headers): ?int
    {
        foreach ($headers as $name => $value) {
            if (strtolower($name) !== 'retry-after') {
                continue;
            }
            $raw = is_array($value) ? ($value[0] ?? null) : $value;
            if (! is_string($raw) || trim($raw) === '') {
                continue;
            }
            $trimmed = trim($raw);
            if (preg_match('/^\d+$/', $trimmed) === 1) {
                if (strlen($trimmed) > 6) {
                    return self::MAX_RETRY_AFTER_SECONDS;
                }

                return min(self::MAX_RETRY_AFTER_SECONDS, max(1, (int) $trimmed));
            }
        }

        return null;
    }

    private function lookupThinkingIncludedInOutput(string $modelKey): ?bool
    {
        if ($this->thinkingIncludedLookup !== null) {
            return ($this->thinkingIncludedLookup)($modelKey);
        }

        try {
            $model = app(ProviderCatalogRepository::class)->pricing($this->options->connection, $modelKey);

            return $model?->thinkingIncludedInOutput();
        } catch (Throwable) {
            return null;
        }
    }

    private function usage(mixed $value, bool $thinkingIncludedInOutput = true): ?ProviderUsage
    {
        if (! is_array($value)) {
            return null;
        }
        $tokens = [];
        foreach (['input_tokens', 'cached_read_tokens', 'output_tokens', 'reasoning_tokens'] as $key) {
            if (! is_int($count = $value[$key] ?? null) || $count < 0 || $count > 1_000_000_000) {
                return null;
            }
            $tokens[] = $count;
        }
        [$input, $cached, $output, $thinking] = $tokens;
        $visibleOutput = $thinkingIncludedInOutput ? max(0, $output - $thinking) : $output;

        return new ProviderUsage(max(0, $input - $cached), $cached, $visibleOutput, $thinking, 0, false);
    }
}
