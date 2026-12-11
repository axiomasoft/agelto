<?php

declare(strict_types=1);

namespace App\Services\Llm\Providers;

use App\Dto\Llm\Cache\ContextCacheAsset;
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

final readonly class GeminiAssetReceiptPolicy implements AssetRecoveryPolicy, HeaderAwareReceiptPolicy
{
    public const string PREPAY_402_CODE = 'gemini_prepay_402';

    public const string PREPAY_402_POLICY_EVIDENCE = 'gemini-assets/2:http_402_prepay_balance_exhausted';

    /**
     * Classifies a Gemini HTTP error response (including HTTP 402 Prepay exhaustion with
     * pauseBillingGroup=true, 429 PerDay/limit:0 QuotaFailure, 400 FAILED_PRECONDITION file processing)
     * so P2.4 SmartTargetResolver can pause billing_group_id and trigger immediate failover.
     *
     * @param  array<string, string|list<string>>  $headers
     */
    public function classifyHttpError(int $httpStatus, string $body, array $headers = [], ?int $nowTimestamp = null): ProviderErrorClassification
    {
        $retryAfter = ProviderErrorClassification::parseRetryAfterSeconds($headers, $nowTimestamp);

        if ($httpStatus === 402) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::BalanceExhausted,
                providerCode: self::PREPAY_402_CODE,
                retryAfterSeconds: null,
                pauseBillingGroup: true,
                shouldFailFast: true,
                errorCode: ProviderErrorCode::GeminiPrepayBalanceExhausted,
            );
        }

        $error = null;
        try {
            $decoded = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);
            if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
                $error = $decoded['error'];
            }
        } catch (\JsonException) {
            // Non-JSON bodies fall back to HTTP status classification.
        }

        $grpcStatus = is_array($error) && is_string($error['status'] ?? null) ? $error['status'] : null;
        $message = is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : '';

        if ($httpStatus === 429) {
            $dailyQuotaId = is_array($error) ? self::detectDailyOrZeroQuotaViolation($error) : null;
            if ($dailyQuotaId !== null) {
                return new ProviderErrorClassification(
                    kind: ProviderErrorKind::DailyQuotaExhausted,
                    providerCode: $dailyQuotaId,
                    retryAfterSeconds: null,
                    pauseBillingGroup: false,
                    shouldFailFast: true,
                    errorCode: ProviderErrorCode::DailyQuotaExhausted,
                );
            }

            return new ProviderErrorClassification(
                kind: ProviderErrorKind::TransientRateLimit,
                providerCode: $grpcStatus ?? 'RESOURCE_EXHAUSTED',
                retryAfterSeconds: $retryAfter,
                pauseBillingGroup: false,
                shouldFailFast: false,
                errorCode: ProviderErrorCode::RateLimitExceeded,
            );
        }

        if ($httpStatus === 503) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::ServiceUnavailable,
                providerCode: $grpcStatus ?? 'UNAVAILABLE',
                retryAfterSeconds: $retryAfter,
                pauseBillingGroup: false,
                shouldFailFast: false,
                errorCode: ProviderErrorCode::ServiceUnavailable,
            );
        }

        if (in_array($httpStatus, [401, 403], true)) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::AuthExpired,
                providerCode: $grpcStatus,
                retryAfterSeconds: null,
                pauseBillingGroup: false,
                shouldFailFast: true,
                errorCode: ProviderErrorCode::AuthExpired,
            );
        }

        if ($httpStatus === 400 && $grpcStatus === 'FAILED_PRECONDITION'
            && preg_match('/\b(?:PROCESSING|not in an ACTIVE state)\b/i', $message) === 1) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::FileProcessing,
                providerCode: 'FAILED_PRECONDITION',
                retryAfterSeconds: 3,
                pauseBillingGroup: false,
                shouldFailFast: false,
            );
        }

        if (in_array($httpStatus, [400, 404], true)) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::ClientRejected,
                providerCode: $grpcStatus,
                retryAfterSeconds: null,
                pauseBillingGroup: false,
                shouldFailFast: true,
            );
        }

        return new ProviderErrorClassification(
            kind: ProviderErrorKind::Unknown,
            providerCode: $grpcStatus,
            retryAfterSeconds: null,
            pauseBillingGroup: false,
            shouldFailFast: false,
        );
    }

    public function assetResource(VerifiedReceipt $receipt): string
    {
        $value = json_decode($receipt->body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        $metadata = is_array($value) && $receipt->call->purpose === OperationPurpose::FileUpload ? ($value['file'] ?? null) : $value;
        if (! is_array($metadata) || ! is_string($metadata['name'] ?? null)) {
            throw new OperationDenied('asset_metadata_invalid');
        }
        $resource = str_starts_with($metadata['name'], 'files/') ? ($metadata['uri'] ?? null) : $metadata['name'];
        if (! is_string($resource) || $resource === '') {
            throw new OperationDenied('asset_metadata_invalid');
        }

        return $resource;
    }

    /** @param array<string, string|list<string>> $headers */
    public function assessWithHeaders(OperationPurpose $purpose, int $httpStatus, string $body, array $headers = []): ReceiptAssessment
    {
        return $this->assess($purpose, $httpStatus, $body, $headers);
    }

    /** @param array<string, string|list<string>> $headers */
    public function assess(OperationPurpose $purpose, int $httpStatus, string $body, array $headers = []): ReceiptAssessment
    {
        // HTTP 402 Payment Required: Gemini Prepay exhaustion stops all API keys in billing_group_id immediately.
        if ($httpStatus === 402) {
            try {
                LogChannel::Process->warning('llm.gemini_prepay_exhausted', [
                    'provider' => 'gemini',
                    'purpose' => $purpose->value,
                    'http_status' => 402,
                    'provider_code' => self::PREPAY_402_CODE,
                    'pause_billing_group' => true,
                ]);
            } catch (\Throwable) {
            }

            return new ReceiptAssessment(
                outcome: ReceiptOutcome::BilledError,
                cost: '0',
                policyEvidence: self::PREPAY_402_POLICY_EVIDENCE,
                usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: 0, unknown: false),
            );
        }

        if ($httpStatus === 429) {
            $classification = $this->classifyHttpError(429, $body, $headers);
            if ($classification->kind === ProviderErrorKind::DailyQuotaExhausted) {
                try {
                    LogChannel::Process->warning('llm.provider_client_rejected', [
                        'provider' => 'gemini',
                        'purpose' => $purpose->value,
                        'http_status' => 429,
                        'quota_id' => $classification->providerCode,
                    ]);
                } catch (\Throwable) {
                }

                return new ReceiptAssessment(
                    outcome: ReceiptOutcome::BilledError,
                    cost: '0',
                    policyEvidence: 'gemini-assets/2:http_429_daily_quota_exhausted',
                    usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: 0, unknown: false),
                );
            }

            return self::nonbillable(ReceiptOutcome::NonbillableRetry, 429, $classification->retryAfterSeconds);
        }

        if ($httpStatus === 503 || ($httpStatus === 404 && $purpose === OperationPurpose::Lookup)) {
            $retryAfter = $httpStatus === 503 ? $this->classifyHttpError(503, $body, $headers)->retryAfterSeconds : null;

            return self::nonbillable(ReceiptOutcome::NonbillableRetry, $httpStatus, $retryAfter);
        }

        $unknown = new ReceiptAssessment(
            outcome: ReceiptOutcome::Unknown,
            cost: null,
            policyEvidence: 'gemini-assets/2:charge_unproven',
            usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: 0, unknown: true),
        );

        // 500, 502, 504 remain Unknown to protect against double-billing.
        if (in_array($httpStatus, [500, 502, 504], true)) {
            return $unknown;
        }

        try {
            $value = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $unknown;
        }
        if (! is_array($value) || $purpose === OperationPurpose::CacheStorage) {
            return $unknown;
        }
        if ($httpStatus !== 200) {
            return self::assessError(purpose: $purpose, status: $httpStatus, value: $value) ?? $unknown;
        }
        if (($value['error'] ?? null) !== null) {
            return $unknown;
        }
        if ($purpose === OperationPurpose::Generate) {
            if (is_array($value['outputs'] ?? null) && is_string($value['status'] ?? null)) {
                return self::assessInteractionsGeneration($value, $unknown);
            }

            $candidates = $value['candidates'] ?? null;
            $feedback = $value['promptFeedback'] ?? null;
            $blockReason = is_array($feedback) ? self::provenance($feedback['blockReason'] ?? null) : null;
            $blocked = $blockReason !== null && $blockReason !== 'BLOCK_REASON_UNSPECIFIED';
            if (! is_array($candidates) && ! $blocked) {
                return $unknown;
            }
            $model = self::provenance($value['modelVersion'] ?? null);
            if ($model !== null && self::isBannedReportedModel($model)) {
                return $unknown;
            }
            $candidate = is_array($candidates) ? ($candidates[0] ?? null) : null;
            $finish = self::provenance(is_array($candidate) ? ($candidate['finishReason'] ?? null) : null) ?? $blockReason;
            $rawUsage = $value['usageMetadata'] ?? null;
            // A verified generation envelope still reaches the domain policy when usage was omitted.
            if ($rawUsage === null) {
                return new ReceiptAssessment(outcome: ReceiptOutcome::Success, cost: null, policyEvidence: 'gemini-assets/2:generation_unknown_usage_conservative_bound',
                    usage: $unknown->usage, resolvedModelVersion: $model, finishReason: $finish);
            }
            $candidateBlockedOrZeroText = $blocked || in_array($finish, [
                'SAFETY', 'RECITATION', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'MAX_TOKENS', 'MALFORMED_FUNCTION_CALL', 'OTHER',
            ], true);
            $usage = self::generationUsage($rawUsage, allowZeroOutput: $candidateBlockedOrZeroText);

            return $usage === null ? $unknown : new ReceiptAssessment(outcome: ReceiptOutcome::Success, cost: null,
                policyEvidence: 'gemini-assets/2:generation_reported_usage', usage: $usage, resolvedModelVersion: $model, finishReason: $finish);
        }
        $metadata = $purpose === OperationPurpose::FileUpload ? ($value['file'] ?? null) : $value;
        if (! is_array($metadata) || ! is_string($metadata['name'] ?? null)) {
            return $unknown;
        }
        $file = str_starts_with($metadata['name'], 'files/');
        if ($purpose === OperationPurpose::FileUpload && ! $file
            || in_array($purpose, [OperationPurpose::CacheCreate, OperationPurpose::CacheRefresh], true) && $file) {
            return $unknown;
        }
        if ($file && (! is_string($metadata['uri'] ?? null) || ! is_string($metadata['expirationTime'] ?? null)
                || ! in_array($metadata['state'] ?? null, ['ACTIVE', 'PROCESSING', 'FAILED'], true))
            || ! $file && (! str_starts_with($metadata['name'], 'cachedContents/') || ! is_string($metadata['expireTime'] ?? null)
                || ! is_string($metadata['model'] ?? null))) {
            return $unknown;
        }

        $tokenHours = 0;
        $storageKnown = $file || $purpose === OperationPurpose::Lookup;
        // A lookup creates no storage. Refresh metadata reports lifetime since creation,
        // not the increment attributable to this refresh; retain explicitly unknown usage.
        if ($purpose === OperationPurpose::CacheCreate && is_array($metadata['usageMetadata'] ?? null) && is_int($metadata['usageMetadata']['totalTokenCount'] ?? null)
            && $metadata['usageMetadata']['totalTokenCount'] >= 0 && $metadata['usageMetadata']['totalTokenCount'] <= 1_000_000_000
            && is_string($metadata['createTime'] ?? null) && strtotime($metadata['createTime']) !== false && strtotime($metadata['expireTime']) !== false) {
            $seconds = strtotime($metadata['expireTime']) - strtotime($metadata['createTime']);
            if ($seconds > 0 && $seconds <= 172800) {
                $tokenHours = intdiv($metadata['usageMetadata']['totalTokenCount'] * $seconds + 3599, 3600);
                $storageKnown = true;
            }
        }

        return new ReceiptAssessment(outcome: ReceiptOutcome::Success, cost: null,
            policyEvidence: $storageKnown ? 'gemini-assets/2:asset_reported_usage' : 'gemini-assets/2:asset_unknown_usage_conservative_bound',
            usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: $tokenHours, unknown: ! $storageKnown));
    }

    /** @param array<array-key, mixed> $error */
    private static function detectDailyOrZeroQuotaViolation(array $error): ?string
    {
        $details = $error['details'] ?? null;
        if (! is_array($details)) {
            return null;
        }

        foreach ($details as $detail) {
            if (! is_array($detail)) {
                continue;
            }
            $violations = $detail['violations'] ?? null;
            if (! is_array($violations)) {
                continue;
            }
            foreach ($violations as $violation) {
                if (! is_array($violation)) {
                    continue;
                }
                $quotaId = is_string($violation['quotaId'] ?? null) ? $violation['quotaId'] : '';
                $quotaValue = $violation['quotaValue'] ?? ($violation['limit'] ?? null);
                $isZeroLimit = $quotaValue === 0 || $quotaValue === '0';
                $isPerDay = $quotaId !== '' && stripos($quotaId, 'PerDay') !== false;

                if ($isPerDay || $isZeroLimit) {
                    return $quotaId !== '' ? $quotaId : 'quota_limit_zero';
                }
            }
        }

        return null;
    }

    /** @param array<array-key, mixed> $value */
    private static function assessInteractionsGeneration(array $value, ReceiptAssessment $unknown): ReceiptAssessment
    {
        $status = $value['status'] ?? null;
        if (! in_array($status, ['completed', 'incomplete'], true)) {
            return $unknown;
        }
        $model = self::provenance($value['model'] ?? null);
        if ($model !== null && self::isBannedReportedModel($model)) {
            return $unknown;
        }
        $incompleteDetails = is_array($value['incomplete_details'] ?? null) ? $value['incomplete_details'] : [];
        $finish = match ($status) {
            'completed' => 'STOP',
            'incomplete' => match ($value['incomplete_reason'] ?? ($incompleteDetails['reason'] ?? null)) {
                'max_tokens', 'max_output_tokens', 'MAX_TOKENS' => 'MAX_TOKENS',
                'safety', 'content_filter', 'SAFETY' => 'SAFETY',
                default => null,
            },
        };
        $rawUsage = $value['usage'] ?? null;
        if ($rawUsage === null) {
            return new ReceiptAssessment(
                outcome: ReceiptOutcome::Success,
                cost: null,
                policyEvidence: 'gemini-assets/2:interactions_unknown_usage_conservative_bound',
                usage: $unknown->usage,
                resolvedModelVersion: $model,
                finishReason: $finish,
            );
        }
        $usage = self::interactionsUsage($rawUsage);

        return $usage === null ? $unknown : new ReceiptAssessment(
            outcome: ReceiptOutcome::Success,
            cost: null,
            policyEvidence: 'gemini-assets/2:interactions_reported_usage',
            usage: $usage,
            resolvedModelVersion: $model,
            finishReason: $finish,
        );
    }

    private static function interactionsUsage(mixed $value): ?ProviderUsage
    {
        if (! is_array($value)) {
            return null;
        }
        $input = $value['total_input_tokens'] ?? null;
        $cached = $value['total_cached_tokens'] ?? 0;
        $output = $value['total_output_tokens'] ?? null;
        $thinking = $value['total_thought_tokens'] ?? 0;
        $total = $value['total_tokens'] ?? null;

        if (! is_int($input) || ! is_int($cached) || ! is_int($output) || ! is_int($thinking)
            || $cached > $input
            || min($input, $cached, $output, $thinking) < 0
            || max($input, $cached, $output, $thinking) > 1_000_000_000) {
            return null;
        }

        if (is_int($total) && $total !== $input + $output + $thinking) {
            self::logUsageMismatch($total, $input, 0, $output, $thinking, 'interactions');
        }

        return new ProviderUsage(
            uncachedInput: $input - $cached,
            cachedInput: $cached,
            output: $output,
            thinking: $thinking,
            cacheStorageTokenHours: 0,
            unknown: false,
        );
    }

    private static function nonbillable(ReceiptOutcome $outcome, int $status, ?int $retryAfterSeconds = null, ?string $resolvedModelVersion = null): ReceiptAssessment
    {
        return new ReceiptAssessment(outcome: $outcome, cost: '0', policyEvidence: "gemini-assets/2:http_{$status}_{$outcome->value}",
            usage: new ProviderUsage(uncachedInput: 0, cachedInput: 0, output: 0, thinking: 0, cacheStorageTokenHours: 0, unknown: false),
            resolvedModelVersion: $resolvedModelVersion,
            retryAfterSeconds: $retryAfterSeconds);
    }

    private static function isBannedReportedModel(string $model): bool
    {
        $normalized = str_starts_with($model, 'models/') ? substr($model, 7) : $model;

        return LlmModel::isBannedModelKey($normalized);
    }

    /** @param array<array-key, mixed> $value */
    private static function assessError(OperationPurpose $purpose, int $status, array $value): ?ReceiptAssessment
    {
        $error = $value['error'] ?? null;
        if ($status < 400 || $status >= 500 || ! is_array($error) || ($error['code'] ?? null) !== $status) {
            return null;
        }
        $model = self::provenance($value['modelVersion'] ?? $value['model'] ?? null);
        if ($purpose === OperationPurpose::Generate && ($value['usageMetadata'] ?? null) !== null) {
            $usage = self::generationUsage($value['usageMetadata']);

            return $usage === null ? null : new ReceiptAssessment(
                outcome: ReceiptOutcome::BilledError,
                cost: null,
                policyEvidence: "gemini-assets/2:http_{$status}_reported_usage",
                usage: $usage,
                resolvedModelVersion: $model,
            );
        }
        $message = $error['message'] ?? null;
        if ($status === 404 && $purpose === OperationPurpose::Generate && is_string($message)
            && preg_match('~\bcached\s*contents?(?:/[a-z0-9_-]+)?[\x22\x27]?\s+(?:(?:was|is)\s+)?(?:not found|does not exist)\b~i', $message) === 1) {
            return self::nonbillable(ReceiptOutcome::NonbillableCacheMiss, $status);
        }

        if (in_array($status, [400, 401, 403, 404], true)) {
            try {
                LogChannel::Process->warning('llm.provider_client_rejected', [
                    'provider' => 'gemini',
                    'purpose' => $purpose->value,
                    'http_status' => $status,
                ]);
            } catch (\Throwable) {
            }

            return self::nonbillable(ReceiptOutcome::BilledError, $status, resolvedModelVersion: $model);
        }

        return null;
    }

    private static function generationUsage(mixed $value, bool $allowZeroOutput = false): ?ProviderUsage
    {
        if (! is_array($value)) {
            return null;
        }
        $prompt = $value['promptTokenCount'] ?? null;
        $toolUsePrompt = $value['toolUsePromptTokenCount'] ?? 0;
        $cached = $value['cachedContentTokenCount'] ?? 0;
        $thinking = $value['thoughtsTokenCount'] ?? 0;
        $total = $value['totalTokenCount'] ?? null;

        if (! is_int($prompt) || ! is_int($toolUsePrompt) || ! is_int($cached) || ! is_int($thinking)) {
            return null;
        }

        $totalPrompt = $prompt + $toolUsePrompt;
        $zeroOutputProvenByTotal = is_int($total) && $total === $totalPrompt + $thinking;
        $output = array_key_exists('candidatesTokenCount', $value)
            ? $value['candidatesTokenCount']
            : (($allowZeroOutput || $zeroOutputProvenByTotal) ? 0 : null);

        if (! is_int($output) || $cached > $totalPrompt
            || min($prompt, $toolUsePrompt, $cached, $output, $thinking) < 0
            || max($totalPrompt, $cached, $output, $thinking) > 1_000_000_000) {
            return null;
        }

        if (is_int($total) && $total !== $totalPrompt + $output + $thinking) {
            self::logUsageMismatch($total, $prompt, $toolUsePrompt, $output, $thinking, 'generate_content');
        }

        return new ProviderUsage(
            uncachedInput: $totalPrompt - $cached,
            cachedInput: $cached,
            output: $output,
            thinking: $thinking,
            cacheStorageTokenHours: 0,
            unknown: false,
        );
    }

    private static function logUsageMismatch(
        int $reportedTotal,
        int $prompt,
        int $toolUsePrompt,
        int $output,
        int $thinking,
        string $surface,
    ): void {
        try {
            LogChannel::Process->warning('llm.gemini_usage_mismatch', [
                'surface' => $surface,
                'reported_total_tokens' => $reportedTotal,
                'computed_sum_tokens' => $prompt + $toolUsePrompt + $output + $thinking,
                'prompt_tokens' => $prompt,
                'tool_use_prompt_tokens' => $toolUsePrompt,
                'output_tokens' => $output,
                'thinking_tokens' => $thinking,
            ]);
        } catch (\Throwable) {
        }
    }

    private static function provenance(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._\/:+-]{0,127}$/D', $value) === 1 ? $value : null;
    }

    public function assetMetadata(FileAssetKey|ContextCacheKey $key, VerifiedReceipt $receipt): ProviderFileAsset|ContextCacheAsset
    {
        $value = json_decode($receipt->body, associative: true, flags: JSON_THROW_ON_ERROR);
        $metadata = $key instanceof FileAssetKey && $receipt->call->purpose === OperationPurpose::FileUpload
            ? (is_array($value) ? ($value['file'] ?? null) : null) : $value;
        if (! is_array($metadata)) {
            throw new OperationDenied('asset_metadata_invalid');
        }
        if ($key instanceof FileAssetKey) {
            if (($metadata['mimeType'] ?? null) !== $key->mime || ! is_string($metadata['uri'] ?? null)
                || preg_match('~^https://generativelanguage\.googleapis\.com/v1(?:beta)?/files/[a-z0-9-]+$~D', $metadata['uri']) !== 1
                || ! is_string($metadata['state'] ?? null) || ! is_string($metadata['expirationTime'] ?? null)) {
                throw new OperationDenied('file_metadata_invalid');
            }

            $rawSize = $metadata['sizeBytes'] ?? null;
            $fileSizeBytes = null;
            if (is_int($rawSize) && $rawSize > 0) {
                $fileSizeBytes = $rawSize;
            } elseif (is_string($rawSize) && preg_match('/^[1-9]\d{0,15}$/D', $rawSize) === 1) {
                $fileSizeBytes = (int) $rawSize;
            }

            return new ProviderFileAsset($key, $metadata['uri'], $metadata['state'], $metadata['expirationTime'], $fileSizeBytes);
        }
        if (($metadata['model'] ?? null) !== 'models/'.$key->context->model
            || ! is_string($metadata['name'] ?? null) || preg_match('~^cachedContents/[a-zA-Z0-9_-]+$~D', $metadata['name']) !== 1
            || ! is_string($metadata['expireTime'] ?? null)) {
            throw new OperationDenied('cache_metadata_invalid');
        }

        return new ContextCacheAsset($key, $metadata['name'], $metadata['expireTime']);
    }
}
