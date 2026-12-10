<?php

declare(strict_types=1);

namespace App\Services\Llm\Providers;

use App\Dto\Llm\Cache\ContextCacheKey;
use App\Dto\Llm\Cache\FileAssetKey;
use App\Dto\Llm\Cache\ProviderFileAsset;
use App\Dto\Llm\Requests\ProviderErrorClassification;
use App\Dto\Llm\Requests\ProviderUsage;
use App\Dto\Llm\Requests\ReceiptAssessment;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Llm\ProviderErrorCode;
use App\Enums\Llm\ProviderErrorKind;
use App\Enums\Llm\ReceiptOutcome;
use App\Enums\Telemetry\LogChannel;
use App\Exceptions\Llm\OperationDenied;
use App\Models\Llm\LlmModel;
use App\Services\Llm\Execution\AssetRecoveryPolicy;
use App\Services\Llm\Execution\HeaderAwareReceiptPolicy;

final readonly class OpenAiReceiptPolicy implements AssetRecoveryPolicy, HeaderAwareReceiptPolicy
{
    /**
     * Classifies an OpenAI HTTP error response (including 429 JSON error.code and Retry-After headers)
     * for FinOps account state transitions and failover orchestration.
     *
     * @param  array<string, string|list<string>>  $headers
     */
    public function classifyHttpError(int $httpStatus, string $body, array $headers = [], ?int $nowTimestamp = null): ProviderErrorClassification
    {
        $retryAfter = ProviderErrorClassification::parseRetryAfterSeconds($headers, $nowTimestamp);
        $errorCode = null;
        $errorType = null;

        try {
            $decoded = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);
            if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
                $errorCode = is_string($decoded['error']['code'] ?? null) ? strtolower($decoded['error']['code']) : null;
                $errorType = is_string($decoded['error']['type'] ?? null) ? strtolower($decoded['error']['type']) : null;
            }
        } catch (\JsonException) {
            // Non-JSON error bodies fall back to HTTP status classification.
        }

        $signal = $errorCode ?? $errorType;
        $parsedCode = ProviderErrorCode::tryFromSignal($errorCode);
        $parsedType = ProviderErrorCode::tryFromSignal($errorType);

        if ($httpStatus === 429) {
            if ($this->isSpendLimitSignal($errorCode, $parsedCode)) {
                return new ProviderErrorClassification(
                    kind: ProviderErrorKind::SpendLimitExceeded,
                    providerCode: $errorCode,
                    retryAfterSeconds: null,
                    pauseBillingGroup: false,
                    shouldFailFast: true,
                    errorCode: $parsedCode,
                );
            }
            if ($parsedCode?->isBalanceExhausted() === true) {
                return new ProviderErrorClassification(
                    kind: ProviderErrorKind::BalanceExhausted,
                    providerCode: $parsedCode->value,
                    retryAfterSeconds: null,
                    pauseBillingGroup: false,
                    shouldFailFast: true,
                    errorCode: $parsedCode,
                );
            }
            if ($this->isSpendLimitSignal($errorType, $parsedType)) {
                return new ProviderErrorClassification(
                    kind: ProviderErrorKind::SpendLimitExceeded,
                    providerCode: $signal,
                    retryAfterSeconds: null,
                    pauseBillingGroup: false,
                    shouldFailFast: true,
                    errorCode: $parsedType,
                );
            }
            if ($parsedType?->isBalanceExhausted() === true) {
                return new ProviderErrorClassification(
                    kind: ProviderErrorKind::BalanceExhausted,
                    providerCode: $signal,
                    retryAfterSeconds: null,
                    pauseBillingGroup: false,
                    shouldFailFast: true,
                    errorCode: $parsedType,
                );
            }

            return new ProviderErrorClassification(
                kind: ProviderErrorKind::TransientRateLimit,
                providerCode: $signal ?? ProviderErrorCode::RateLimitExceeded->value,
                retryAfterSeconds: $retryAfter,
                pauseBillingGroup: false,
                shouldFailFast: false,
                errorCode: $parsedCode ?? $parsedType ?? ProviderErrorCode::RateLimitExceeded,
            );
        }

        if ($httpStatus === 402) {
            $resolved = $parsedCode ?? $parsedType ?? ProviderErrorCode::PaymentRequired;

            return new ProviderErrorClassification(
                kind: ProviderErrorKind::BalanceExhausted,
                providerCode: $signal ?? $resolved->value,
                retryAfterSeconds: null,
                pauseBillingGroup: false,
                shouldFailFast: true,
                errorCode: $resolved,
            );
        }

        if (in_array($httpStatus, [401, 403], true)) {
            $resolved = $parsedCode ?? $parsedType ?? ProviderErrorCode::AuthExpired;

            return new ProviderErrorClassification(
                kind: ProviderErrorKind::AuthExpired,
                providerCode: $signal,
                retryAfterSeconds: null,
                pauseBillingGroup: false,
                shouldFailFast: true,
                errorCode: $resolved,
            );
        }

        if ($httpStatus === 408) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::Timeout,
                providerCode: $signal ?? ProviderErrorCode::Timeout->value,
                retryAfterSeconds: $retryAfter,
                pauseBillingGroup: false,
                shouldFailFast: false,
                errorCode: ProviderErrorCode::Timeout,
            );
        }

        if ($httpStatus === 400 && ($parsedCode === ProviderErrorCode::ContextLengthExceeded || $parsedType === ProviderErrorCode::ContextLengthExceeded)) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::ContextLengthExceeded,
                providerCode: ProviderErrorCode::ContextLengthExceeded->value,
                retryAfterSeconds: null,
                pauseBillingGroup: false,
                shouldFailFast: true,
                errorCode: ProviderErrorCode::ContextLengthExceeded,
            );
        }

        if ($httpStatus === 503) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::ServiceUnavailable,
                providerCode: $signal ?? ProviderErrorCode::ServiceUnavailable->value,
                retryAfterSeconds: $retryAfter,
                pauseBillingGroup: false,
                shouldFailFast: false,
                errorCode: ProviderErrorCode::ServiceUnavailable,
            );
        }

        if (in_array($httpStatus, [400, 404, 422], true)) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::ClientRejected,
                providerCode: $signal,
                retryAfterSeconds: null,
                pauseBillingGroup: false,
                shouldFailFast: true,
                errorCode: $parsedCode ?? $parsedType,
            );
        }

        return new ProviderErrorClassification(
            kind: ProviderErrorKind::Unknown,
            providerCode: $signal,
            retryAfterSeconds: null,
            pauseBillingGroup: false,
            shouldFailFast: false,
            errorCode: $parsedCode ?? $parsedType,
        );
    }

    /** @param array<string, string|list<string>> $headers */
    public function assessWithHeaders(OperationPurpose $purpose, int $httpStatus, string $body, array $headers = []): ReceiptAssessment
    {
        return $this->assess($purpose, $httpStatus, $body, $headers);
    }

    /** @param array<string, string|list<string>> $headers */
    public function assess(OperationPurpose $purpose, int $httpStatus, string $body, array $headers = []): ReceiptAssessment
    {
        if ($httpStatus === 503) {
            $classification = $this->classifyHttpError(503, $body, $headers);

            return self::nonbillable(503, $classification->retryAfterSeconds);
        }

        if ($httpStatus === 429) {
            $classification = $this->classifyHttpError($httpStatus, $body, $headers);
            if ($classification->kind === ProviderErrorKind::BalanceExhausted) {
                $code = $classification->providerCode ?? 'credit_balance_exhausted';
                self::logClientRejection($purpose, 429, $code);

                return self::zeroBilledError("openai/2:http_429_balance_exhausted:{$code}");
            }
            if ($classification->kind === ProviderErrorKind::SpendLimitExceeded) {
                $code = $classification->providerCode ?? 'spend_limit_exceeded';
                self::logClientRejection($purpose, 429, $code);

                return self::zeroBilledError("openai/2:http_429_spend_limit_exceeded:{$code}");
            }

            return self::nonbillable(429, $classification->retryAfterSeconds);
        }

        if ($httpStatus === 402) {
            self::logClientRejection($purpose, 402, 'payment_required');

            return self::zeroBilledError('openai/2:http_402_balance_exhausted');
        }

        if ($httpStatus === 404 && in_array($purpose, [OperationPurpose::Lookup, OperationPurpose::Delete], true)) {
            return self::nonbillable(404);
        }

        $unknown = new ReceiptAssessment(
            outcome: ReceiptOutcome::Unknown,
            cost: null,
            policyEvidence: 'openai/1:charge_unproven',
            usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: 0, unknown: true),
        );

        // 500, 502, 504 MUST remain Unknown (never $0 retry) to prevent double-billing.
        if (in_array($httpStatus, [500, 502, 504], true)) {
            return $unknown;
        }

        try {
            $value = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $unknown;
        }
        if (! is_array($value)) {
            return $unknown;
        }

        if (in_array($httpStatus, [400, 401, 403, 404, 422], true)) {
            if (($value['error'] ?? null) !== null && ($value['usage'] ?? null) === null) {
                $errorCode = is_array($value['error']) && is_string($value['error']['code'] ?? null)
                    ? $value['error']['code']
                    : null;
                self::logClientRejection($purpose, $httpStatus, $errorCode);

                return self::clientRejected($httpStatus);
            }

            return $unknown;
        }

        if ($httpStatus !== 200 || ($value['error'] ?? null) !== null) {
            return $unknown;
        }

        if (in_array($purpose, [OperationPurpose::FileUpload, OperationPurpose::Lookup, OperationPurpose::Delete], true)) {
            return $this->assessFileAssetResponse($purpose, $value, $unknown);
        }

        if ($purpose === OperationPurpose::InputTokenCount) {
            return $this->assessInputTokenCountResponse($value, $unknown);
        }

        if ($this->isResponsesApiEnvelope($value)) {
            return $this->assessResponsesApiEnvelope($value, $unknown);
        }

        return $this->assessChatCompletionsEnvelope($value, $unknown);
    }

    public function assetResource(VerifiedReceipt $receipt): string
    {
        $value = json_decode($receipt->body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value) || ($value['object'] ?? null) !== 'file' || ! is_string($value['id'] ?? null)) {
            throw new OperationDenied('asset_metadata_invalid');
        }

        return OpenAiFileClient::toProviderUri($value['id']);
    }

    public function assetMetadata(FileAssetKey|ContextCacheKey $key, VerifiedReceipt $receipt): ProviderFileAsset
    {
        if (! $key instanceof FileAssetKey) {
            throw new OperationDenied('asset_metadata_invalid');
        }

        $value = json_decode($receipt->body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value) || ($value['object'] ?? null) !== 'file' || ! is_string($value['id'] ?? null)) {
            throw new OperationDenied('file_metadata_invalid');
        }

        $uri = OpenAiFileClient::toProviderUri($value['id']);
        $fileSizeBytes = is_int($value['bytes'] ?? null) && $value['bytes'] > 0 ? $value['bytes'] : null;
        if (($value['deleted'] ?? null) === true) {
            return new ProviderFileAsset($key, $uri, 'FAILED', gmdate('c', 0), $fileSizeBytes);
        }
        if ($receipt->call->purpose === OperationPurpose::Delete) {
            throw new OperationDenied('file_metadata_invalid');
        }

        $rawStatus = is_string($value['status'] ?? null) ? strtolower($value['status']) : 'processed';
        $state = match ($rawStatus) {
            'processed', 'uploaded' => 'ACTIVE',
            'pending', 'processing' => 'PROCESSING',
            'error', 'failed', 'deleted' => 'FAILED',
            default => throw new OperationDenied('file_metadata_invalid'),
        };

        $expiresAtUnix = is_int($value['expires_at'] ?? null)
            ? $value['expires_at']
            : (is_int($value['created_at'] ?? null) ? $value['created_at'] + 30 * 86400 : time() + 30 * 86400);

        return new ProviderFileAsset($key, $uri, $state, gmdate('c', $expiresAtUnix), $fileSizeBytes);
    }

    /** @param array<array-key, mixed> $value */
    private function assessFileAssetResponse(OperationPurpose $purpose, array $value, ReceiptAssessment $unknown): ReceiptAssessment
    {
        if (($value['object'] ?? null) !== 'file'
            || ! is_string($value['id'] ?? null)
            || preg_match('/^file-[a-zA-Z0-9_-]+$/D', $value['id']) !== 1) {
            return $unknown;
        }

        if (($value['deleted'] ?? null) === true) {
            return new ReceiptAssessment(
                outcome: ReceiptOutcome::Success,
                cost: '0',
                policyEvidence: 'openai/2:file_deleted',
                usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: 0, unknown: false),
            );
        }

        if ($purpose === OperationPurpose::Delete) {
            return $unknown;
        }

        return new ReceiptAssessment(
            outcome: ReceiptOutcome::Success,
            cost: '0',
            policyEvidence: 'openai/2:file_asset_metadata',
            usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: 0, unknown: false),
        );
    }

    /** @param array<array-key, mixed> $value */
    private function assessInputTokenCountResponse(array $value, ReceiptAssessment $unknown): ReceiptAssessment
    {
        $object = $value['object'] ?? null;
        $inputTokens = $value['input_tokens'] ?? null;
        if (($object !== null && $object !== 'response.input_tokens')
            || ! is_int($inputTokens)
            || $inputTokens < 0
            || $inputTokens > 1_000_000_000) {
            return $unknown;
        }

        return new ReceiptAssessment(
            outcome: ReceiptOutcome::Success,
            cost: '0',
            policyEvidence: 'openai/2:input_token_count',
            usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: 0, unknown: false),
        );
    }

    /** @param array<array-key, mixed> $value */
    private function isResponsesApiEnvelope(array $value): bool
    {
        return ($value['object'] ?? null) === 'response'
            || (array_key_exists('output', $value) && is_array($value['output']) && is_string($value['status'] ?? null));
    }

    /** @param array<array-key, mixed> $value */
    private function assessResponsesApiEnvelope(array $value, ReceiptAssessment $unknown): ReceiptAssessment
    {
        $status = $value['status'] ?? null;
        if (! in_array($status, ['completed', 'incomplete'], true)) {
            return $unknown;
        }

        $model = self::provenance($value['model'] ?? null);
        if ($model !== null && LlmModel::isBannedModelKey($model)) {
            return $unknown;
        }
        $finishReason = self::mapResponsesFinishReason($value);
        $rawUsage = $value['usage'] ?? null;

        if ($rawUsage === null) {
            return new ReceiptAssessment(
                outcome: ReceiptOutcome::Success,
                cost: null,
                policyEvidence: 'openai/2:responses_unknown_usage_conservative_bound',
                usage: $unknown->usage,
                resolvedModelVersion: $model,
                finishReason: $finishReason,
            );
        }

        $usage = self::responsesUsage($rawUsage);

        return $usage === null ? $unknown : new ReceiptAssessment(
            outcome: ReceiptOutcome::Success,
            cost: null,
            policyEvidence: 'openai/2:responses_reported_usage',
            usage: $usage,
            resolvedModelVersion: $model,
            finishReason: $finishReason,
        );
    }

    /** @param array<array-key, mixed> $value */
    private function assessChatCompletionsEnvelope(array $value, ReceiptAssessment $unknown): ReceiptAssessment
    {
        $choices = $value['choices'] ?? null;
        if (! is_array($choices)) {
            return $unknown;
        }
        $model = self::provenance($value['model'] ?? null);
        if ($model !== null && LlmModel::isBannedModelKey($model)) {
            return $unknown;
        }
        $choice = $choices[0] ?? null;
        $rawFinish = is_array($choice) ? ($choice['finish_reason'] ?? null) : null;
        $finishReason = self::mapFinishReason($rawFinish);
        $rawUsage = $value['usage'] ?? null;
        if ($rawUsage === null) {
            return new ReceiptAssessment(
                outcome: ReceiptOutcome::Success,
                cost: null,
                policyEvidence: 'openai/1:generation_unknown_usage_conservative_bound',
                usage: $unknown->usage,
                resolvedModelVersion: $model,
                finishReason: $finishReason,
            );
        }
        $usage = self::generationUsage($rawUsage);

        return $usage === null ? $unknown : new ReceiptAssessment(
            outcome: ReceiptOutcome::Success,
            cost: null,
            policyEvidence: 'openai/1:generation_reported_usage',
            usage: $usage,
            resolvedModelVersion: $model,
            finishReason: $finishReason,
        );
    }

    private function isSpendLimitSignal(?string $signal, ?ProviderErrorCode $parsed): bool
    {
        if ($parsed?->isSpendLimit() === true) {
            return true;
        }

        return $signal !== null && str_ends_with($signal, '_spend_limit_exceeded');
    }

    private static function nonbillable(int $status, ?int $retryAfterSeconds = null): ReceiptAssessment
    {
        return new ReceiptAssessment(
            outcome: ReceiptOutcome::NonbillableRetry,
            cost: '0',
            policyEvidence: "openai/1:http_{$status}_known_nonbillable_retry",
            usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: 0, unknown: false),
            retryAfterSeconds: $retryAfterSeconds,
        );
    }

    private static function clientRejected(int $status): ReceiptAssessment
    {
        return self::zeroBilledError("openai/1:http_{$status}_client_rejected");
    }

    private static function zeroBilledError(string $policyEvidence): ReceiptAssessment
    {
        return new ReceiptAssessment(
            outcome: ReceiptOutcome::BilledError,
            cost: '0',
            policyEvidence: $policyEvidence,
            usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: 0, unknown: false),
        );
    }

    private static function logClientRejection(OperationPurpose $purpose, int $status, ?string $errorCode = null): void
    {
        try {
            LogChannel::Process->warning('llm.provider_client_rejected', [
                'provider' => 'openai',
                'purpose' => $purpose->value,
                'http_status' => $status,
                'error_code' => $errorCode,
            ]);
        } catch (\Throwable) {
        }
    }

    private static function responsesUsage(mixed $value): ?ProviderUsage
    {
        if (! is_array($value)) {
            return null;
        }
        $input = $value['input_tokens'] ?? null;
        $inputDetails = $value['input_tokens_details'] ?? [];
        if (! is_array($inputDetails)) {
            return null;
        }
        $cached = $inputDetails['cached_tokens'] ?? 0;
        $reportedWrites = $inputDetails['cache_write_tokens'] ?? null;
        $cacheWrite = is_int($reportedWrites)
            ? ($inputDetails['cache_write_tokens_details'] ?? [])
            : ($reportedWrites ?? $inputDetails['cache_write_tokens_details'] ?? []);
        if (! is_array($cacheWrite)) {
            return null;
        }
        $write30m = $cacheWrite['ttl_30m_tokens'] ?? 0;
        $write12h = $cacheWrite['ttl_12h_tokens'] ?? 0;

        $output = $value['output_tokens'] ?? null;
        $outputDetails = $value['output_tokens_details'] ?? [];
        if (! is_array($outputDetails)) {
            return null;
        }
        $reasoning = $outputDetails['reasoning_tokens'] ?? 0;

        if (! is_int($input) || ! is_int($cached) || ! is_int($write30m) || ! is_int($write12h)
            || ! is_int($output) || ! is_int($reasoning)
            || (is_int($reportedWrites) && $reportedWrites !== $write30m + $write12h)
            || min($input, $cached, $write30m, $write12h, $output, $reasoning) < 0
            || max($input, $cached, $write30m, $write12h, $output, $reasoning) > 1_000_000_000
            || ($cached + $write30m + $write12h) > $input
            || $reasoning > $output) {
            return null;
        }

        return new ProviderUsage(
            uncachedInput: max(0, $input - $cached - $write30m - $write12h),
            cachedInput: $cached,
            output: max(0, $output - $reasoning),
            thinking: $reasoning,
            cacheStorageTokenHours: 0,
            unknown: false,
            cacheWrite30m: $write30m,
            cacheWrite12h: $write12h,
        );
    }

    private static function generationUsage(mixed $value): ?ProviderUsage
    {
        if (! is_array($value)) {
            return null;
        }
        $prompt = $value['prompt_tokens'] ?? null;
        $promptDetails = $value['prompt_tokens_details'] ?? [];
        $cached = is_array($promptDetails) ? ($promptDetails['cached_tokens'] ?? 0) : null;
        $completion = $value['completion_tokens'] ?? null;
        $completionDetails = $value['completion_tokens_details'] ?? [];
        $reasoning = is_array($completionDetails) ? ($completionDetails['reasoning_tokens'] ?? 0) : null;
        if (! is_int($prompt) || ! is_int($cached) || ! is_int($completion) || ! is_int($reasoning)
            || min($prompt, $cached, $completion, $reasoning) < 0
            || max($prompt, $cached, $completion, $reasoning) > 1_000_000_000) {
            return null;
        }

        return new ProviderUsage(
            uncachedInput: max(0, $prompt - $cached),
            cachedInput: $cached,
            output: max(0, $completion - $reasoning),
            thinking: $reasoning,
            cacheStorageTokenHours: 0,
            unknown: false,
        );
    }

    /** @param array<array-key, mixed> $value */
    private static function mapResponsesFinishReason(array $value): ?string
    {
        $status = $value['status'] ?? null;
        if ($status === 'incomplete') {
            $details = is_array($value['incomplete_details'] ?? null) ? $value['incomplete_details'] : [];
            $reason = $details['reason'] ?? null;

            return match ($reason) {
                'max_output_tokens' => 'MAX_TOKENS',
                'content_filter' => 'SAFETY',
                default => self::provenance($reason),
            };
        }

        $output = $value['output'] ?? [];
        if (is_array($output)) {
            foreach ($output as $item) {
                if (! is_array($item) || ($item['type'] ?? null) !== 'message' || ! is_array($item['content'] ?? null)) {
                    continue;
                }
                foreach ($item['content'] as $part) {
                    if (is_array($part) && ($part['type'] ?? null) === 'refusal') {
                        return 'REFUSAL';
                    }
                }
            }
        }

        return $status === 'completed' ? 'STOP' : self::provenance($status);
    }

    private static function mapFinishReason(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        return match ($raw) {
            'stop' => 'STOP',
            'length' => 'MAX_TOKENS',
            'content_filter' => 'SAFETY',
            default => self::provenance($raw),
        };
    }

    private static function provenance(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._\/:+-]{0,127}$/D', $value) === 1 ? $value : null;
    }
}
