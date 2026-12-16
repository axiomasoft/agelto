<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

use App\Dto\Procurement\Ai\Batch\DirectBatchCompatibilityKey;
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
 * Политика допуска запросов в DirectBatch и расчёт ключа совместимости.
 */
final readonly class DirectBatchPolicy
{
    private const int DEFAULT_MAX_OPENAI_BYTES = 8_000_000;

    private const int DEFAULT_MAX_GEMINI_BYTES = 4_000_000;

    /** @var list<string> */
    private const array DEFAULT_ALLOWED_PURPOSES = ['screening', 'discovery', 'rows'];

    /** @param array<string, mixed>|null $configOverride */
    public function __construct(private ?array $configOverride = null) {}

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
        if (! $this->isEnabled()) {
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
        if ($taskPurpose === null || ! in_array($taskPurpose->value, $this->allowedPurposes(), true)) {
            return 'unsupported_purpose';
        }

        if (! in_array($context->provider, ['openai', 'gemini'], true)) {
            return 'unsupported_provider';
        }

        if ($context->billingMode === 'subscription_quota'
            || ($context->options['billing_mode'] ?? null) === 'subscription_quota') {
            return 'subscription_quota_excluded';
        }

        if ($context->provider === 'gemini') {
            if (($context->options['api_surface'] ?? null) === 'interactions'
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

        $maxBytes = $context->provider === 'openai' ? $this->maxOpenAiBytes() : $this->maxGeminiBytes();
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

    private function isEnabled(): bool
    {
        $config = $this->config();

        return ($config['enabled'] ?? false) === true;
    }

    /** @return list<string> */
    private function allowedPurposes(): array
    {
        $raw = $this->config()['allowed_purposes'] ?? self::DEFAULT_ALLOWED_PURPOSES;
        if (! is_array($raw)) {
            return self::DEFAULT_ALLOWED_PURPOSES;
        }

        $purposes = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $purposes[] = $item;
            }
        }

        return $purposes;
    }

    private function maxOpenAiBytes(): int
    {
        $raw = $this->config()['max_openai_bytes'] ?? self::DEFAULT_MAX_OPENAI_BYTES;

        return is_int($raw) ? max(1024, min(48_000_000, $raw)) : self::DEFAULT_MAX_OPENAI_BYTES;
    }

    private function maxGeminiBytes(): int
    {
        $raw = $this->config()['max_gemini_bytes'] ?? self::DEFAULT_MAX_GEMINI_BYTES;

        return is_int($raw) ? max(1024, min(7_500_000, $raw)) : self::DEFAULT_MAX_GEMINI_BYTES;
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        if ($this->configOverride !== null) {
            return $this->configOverride;
        }

        $loaded = config('llm.direct_batch', []);

        /** @var array<string, mixed> */
        return is_array($loaded) ? $loaded : [];
    }
}
