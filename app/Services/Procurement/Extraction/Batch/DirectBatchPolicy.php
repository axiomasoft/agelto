<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

use App\Dto\Procurement\Ai\Batch\DirectBatchCompatibilityKey;
use App\Enums\Llm\BillingMode;
use App\Enums\Llm\ProviderApiSurface;
use App\Enums\Procurement\Ai\Batch\DirectBatchProvider;
use App\Enums\Procurement\Ai\TaskPurpose;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Application\Providers\GeminiGenerateContentClient;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use InvalidArgumentException;
use JsonException;

/**
 * Допуск, лимиты и таймеры DirectBatch на момент создания политики.
 */
final readonly class DirectBatchPolicy
{
    private bool $enabled;

    /** @var list<string> */
    private array $allowedPurposes;

    public int $maxItems;

    public int $maxOpenAiBytes;

    public int $maxGeminiBytes;

    public int $maxActiveBatchesPerAccount;

    public int $collectWindowSeconds;

    private int $pollIntervalSeconds;

    private int $maxPollIntervalSeconds;

    private int $openAiDeadlineSeconds;

    private int $geminiDeadlineSeconds;

    public int $reconcileClockSkewSeconds;

    public int $reconcileMaxPages;

    public int $reconcileDeadlineSeconds;

    public int $financialRecoveryGraceSeconds;

    public int $processorLeaseSeconds;

    /** @var int<1, 100> */
    public int $settlementChunkSize;

    /** @param array<string, mixed>|null $configOverride */
    public function __construct(?array $configOverride = null)
    {
        $loaded = config('llm.direct_batch', []);
        $config = is_array($loaded) ? $loaded : [];
        // A partial override must opt in even if the global configuration enables sending.
        $this->enabled = (($configOverride ?? $config)['enabled'] ?? false) === true;
        $config = array_replace($config, $configOverride ?? []);
        $purposes = array_key_exists('allowed_purposes', $config) ? $config['allowed_purposes'] : [TaskPurpose::Screening->value, TaskPurpose::Discovery->value, TaskPurpose::Rows->value];
        $this->allowedPurposes = is_array($purposes)
            ? array_values(array_filter($purposes, static fn (mixed $item): bool => is_string($item) && $item !== ''))
            : [];

        $int = static function (string $key, int $default) use ($config): int {
            $value = $config[$key] ?? $default;

            return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : $default;
        };
        $this->maxItems = max(1, min(1000, $int('max_items', 50)));
        $this->maxOpenAiBytes = max(1024, min(48_000_000, $int('max_openai_bytes', 8_000_000)));
        $this->maxGeminiBytes = max(1024, min(7_500_000, $int('max_gemini_bytes', 4_000_000)));
        $this->maxActiveBatchesPerAccount = max(1, $int('max_active_batches_per_account', 4));
        $this->collectWindowSeconds = max(0, $int('collect_window_seconds', 15));
        $this->pollIntervalSeconds = max(1, $int('poll_interval_seconds', 15));
        $this->maxPollIntervalSeconds = max(5, $int('max_poll_interval_seconds', 300));
        $this->openAiDeadlineSeconds = max(60, $int('openai_provider_deadline_seconds', 86_400));
        $this->geminiDeadlineSeconds = max(60, $int('gemini_provider_deadline_seconds', 172_800));
        $this->reconcileClockSkewSeconds = max(0, $int('reconcile_clock_skew_seconds', 300));
        $this->reconcileMaxPages = max(1, $int('reconcile_max_pages', 20));
        $this->reconcileDeadlineSeconds = max(60, $int('reconcile_deadline_seconds', 3600));
        $this->financialRecoveryGraceSeconds = max(60, $int('financial_recovery_grace_seconds', 14_400));
        $this->processorLeaseSeconds = max(15, $int('processor_lease_seconds', 120));
        $this->settlementChunkSize = max(1, min(100, $int('settlement_chunk_size', 25)));

        if ($this->pollIntervalSeconds > $this->maxPollIntervalSeconds) {
            logger()->warning('direct_batch.poll_exceeds_max_poll', [
                'poll_interval_seconds' => $this->pollIntervalSeconds,
                'max_poll_interval_seconds' => $this->maxPollIntervalSeconds,
            ]);
        }
    }

    public function providerDeadlineSeconds(string $provider): int
    {
        return $provider === DirectBatchProvider::OpenAi->value ? $this->openAiDeadlineSeconds : $this->geminiDeadlineSeconds;
    }

    public function deferSeconds(): int
    {
        return max(5, $this->collectWindowSeconds + $this->pollIntervalSeconds);
    }

    public function backoffSeconds(int $attempts): int
    {
        $shift = min(10, max(0, $attempts));

        return min($this->maxPollIntervalSeconds, $this->pollIntervalSeconds * (1 << $shift));
    }

    public function isEligible(ProviderWireRequest $wire): bool
    {
        return $this->denialReason($wire) === null;
    }

    public function assertEligible(ProviderWireRequest $wire): void
    {
        $reason = $this->denialReason($wire);
        if ($reason !== null) {
            throw new OperationDenied($reason);
        }
    }

    public function denialReason(ProviderWireRequest $wire): ?string
    {
        if (! $this->enabled) {
            return 'direct_batch_disabled';
        }

        $operation = $wire->operation;
        $context = $operation->context;
        $generation = $operation->generation;

        if ($operation->identity->purpose !== OperationPurpose::Generate) {
            return 'unsupported_operation_purpose';
        }

        $rawPurpose = $generation?->purpose;
        $purposeString = $rawPurpose instanceof LlmPurpose ? $rawPurpose->value : (is_string($rawPurpose) ? $rawPurpose : null);
        $taskPurpose = $purposeString !== null ? TaskPurpose::tryFrom($purposeString) : null;
        if ($taskPurpose === null || ! in_array($taskPurpose->value, $this->allowedPurposes, true)) {
            return 'unsupported_purpose';
        }

        if (! in_array($context->provider, [DirectBatchProvider::OpenAi->value, DirectBatchProvider::Gemini->value], true)) {
            return 'unsupported_provider';
        }

        if ($context->billingMode === BillingMode::SubscriptionQuota->value
            || ($context->options['billing_mode'] ?? null) === BillingMode::SubscriptionQuota->value) {
            return 'subscription_quota_excluded';
        }

        if ($context->provider === DirectBatchProvider::Gemini->value) {
            if (($context->options['api_surface'] ?? null) === ProviderApiSurface::Interactions->value
                || str_ends_with($wire->endpoint, '/interactions')) {
                return 'gemini_interactions_excluded';
            }
            if (GeminiGenerateContentClient::isGemini4($context->model) && $context->apiVersion !== 'v1') {
                return 'gemini4_requires_v1';
            }
        }

        if ($generation?->cache !== null) {
            return 'explicit_cache_excluded';
        }

        try {
            $body = CanonicalJson::decodeObject($wire->body);
        } catch (JsonException) {
            return 'invalid_wire_json';
        }

        if (($body->stream ?? false) !== false || ($body->background ?? false) !== false) {
            return 'streaming_or_background_excluded';
        }

        if (bccomp($operation->pricing->tierMultiplier, '1.0', 6) !== 0) {
            return 'tier_multiplier_required';
        }

        $maxBytes = $context->provider === DirectBatchProvider::OpenAi->value ? $this->maxOpenAiBytes : $this->maxGeminiBytes;
        if (strlen($wire->body) > $maxBytes) {
            return 'wire_bytes_exceeded';
        }

        try {
            new DirectBatch([$wire]);
        } catch (InvalidArgumentException) {
            return 'direct_batch_contract_invalid';
        }

        return null;
    }

    public function promptFamily(ProviderWireRequest $wire, ?string $promptKey = null): string
    {
        $generation = $wire->operation->generation;
        if ($generation === null) {
            throw new InvalidArgumentException('DirectBatch requires generation input for prompt family.');
        }

        $purpose = TaskPurpose::fromPurpose($generation->purpose)->value;
        $key = ($promptKey !== null && $promptKey !== '') ? $promptKey : 'default';

        return sprintf(
            '%s:%s:v%d:%s',
            $purpose,
            $key,
            $generation->system->version,
            substr($generation->system->hash, 0, 16),
        );
    }

    public function compatibilityKey(ProviderWireRequest $wire, ?string $promptKey = null): DirectBatchCompatibilityKey
    {
        $context = $wire->operation->context;

        return new DirectBatchCompatibilityKey(
            provider: $context->provider,
            accountId: $context->account,
            catalogAccountId: $context->catalogAccountId,
            model: $context->model,
            apiVersion: $context->apiVersion,
            origin: $wire->allowedOrigin,
            contextJson: $context->json,
            promptFamily: $this->promptFamily($wire, $promptKey),
        );
    }
}
