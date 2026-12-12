<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubPricing;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\Network\UrlPolicy;
use Carbon\CarbonImmutable;
use ControLlm\Application\Providers\GeminiGenerateContentClient;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Container\Container;
use Illuminate\Support\Str;

/** Explicit provisioned account/pricing bindings; missing configuration fails before authorization. */
#[Singleton]
final class AnalysisProviderConnections
{
    /** @var array<string,AnalysisProviderConnection> */
    private array $connections = [];

    /** @var array<string,AnalysisProviderConnection> */
    private array $profiles = [];

    /** @var array<string,UrlPolicy> */
    private array $urlPolicies = [];

    private ?PinnedLlmContext $preferred = null;

    public function registerUrlPolicy(string $origin, UrlPolicy $policy): void
    {
        $this->urlPolicies[rtrim($origin, '/')] = $policy;
    }

    public function register(AnalysisProviderConnection $connection, bool $preferred = false, ?string $name = null): void
    {
        $key = hash('sha256', $connection->context->json);
        if (isset($this->connections[$key])) {
            throw new \LogicException('Duplicate immutable provider connection.');
        }
        if ($preferred && $this->preferred !== null) {
            throw new \LogicException('Only one analysis profile may be selected.');
        }
        $name ??= $key;
        if (isset($this->profiles[$name])) {
            throw new \LogicException('Duplicate analysis profile name.');
        }
        $this->profiles[$name] = $connection;
        $this->connections[$key] = $connection;
        if ($preferred) {
            $this->preferred = $connection->context;
        }
    }

    /** @return array<string,string> */
    public function profileOptions(): array
    {
        return array_map(static fn (AnalysisProviderConnection $connection): string => $connection->context->provider.' / '.$connection->context->model.' ('.$connection->context->account.')', $this->profiles);
    }

    public function named(string $profile): AnalysisProviderConnection
    {
        return $this->profiles[$profile] ?? throw new \InvalidArgumentException('Профиль анализа недоступен.');
    }

    public function for(PinnedLlmContext $context): AnalysisProviderConnection
    {
        if ($context->provider === 'agenthub') {
            $id = $context->options['connection_id'] ?? null;
            if (! is_string($id) || ($context->options['failover_policy'] ?? null) !== 'none') {
                throw new OperationDenied('provider_configuration_hold');
            }
            $connection = AgeltoAgentHubConnection::configured($id);
            if ($connection->account !== $context->account || ! self::sameOrigin($context->options['origin'] ?? null, $connection->origin)) {
                throw new OperationDenied('provider_configuration_hold');
            }
            try {
                $pinnedPricing = $context->options['agenthub_pricing'] ?? null;
                // Pre-registry runs pinned the same tariff under ControLlm's generic key.
                if (! array_key_exists('agenthub_pricing', $context->options) && isset($context->options['origin'])) {
                    $pinnedPricing = $context->options['external_pricing'] ?? null;
                }
                $pricing = match ($context->options['billing_mode'] ?? null) {
                    'subscription_quota' => new PricingSnapshot('USD', 'agenthub/1', OperationPurpose::Generate, 0, 0, 0, false, 0, 0, 0, 0, 0, 0, 0,
                        'agenthub:subscription_quota:strict', '9999-12-31T00:00:00Z'),
                    'metered_api' => AgentHubPricing::metered(CanonicalJson::decodeAssocObject(is_string($pinnedPricing) ? $pinnedPricing : '')),
                    default => throw new OperationDenied('provider_configuration_hold'),
                };
            } catch (\InvalidArgumentException|\JsonException) {
                throw new OperationDenied('provider_configuration_hold');
            }

            return new AnalysisProviderConnection($context, $connection->origin, $pricing, '', AgentHubNetwork::profile($connection), $connection->credential());
        }

        $hash = hash('sha256', $context->json);
        if (isset($this->connections[$hash])) {
            return $this->connections[$hash];
        }

        return $this->resolveFromCatalog($context) ?? throw new OperationDenied('provider_configuration_hold');
    }

    public function preferred(): AnalysisProviderConnection
    {
        return $this->preferred === null ? throw new OperationDenied('provider_configuration_hold') : $this->for($this->preferred);
    }

    private function resolveFromCatalog(PinnedLlmContext $context): ?AnalysisProviderConnection
    {
        $container = Container::getInstance();
        if (! $container->bound('db')) {
            return null;
        }

        if (LlmModel::isBannedModelKey($context->model)) {
            return null;
        }

        /** @var LlmAccount|null $account */
        $account = null;
        if ($context->catalogAccountId !== null) {
            if (! Str::isUuid($context->catalogAccountId)) {
                return null;
            }
            $account = LlmAccount::query()
                ->with('provider')
                ->whereKey($context->catalogAccountId)
                ->whereHas('provider', static function ($query) use ($context): void {
                    $query->where('driver', $context->provider)->where('is_active', true);
                })
                ->first();
            if ($account === null || $account->budget_account_id !== $context->account) {
                return null;
            }
        } else {
            $account = LlmAccount::query()
                ->with('provider')
                ->where('budget_account_id', $context->account)
                ->whereHas('provider', static function ($query) use ($context): void {
                    $query->where('driver', $context->provider)->where('is_active', true);
                })
                ->orderByRaw("CASE WHEN billing_mode = 'metered_api' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->first();
        }

        /** @var LlmModel|null $model */
        $model = LlmModel::query()
            ->where('model_key', $context->model)
            ->where('is_active', true)
            ->first();

        if ($account === null || $model === null || ! $account->locally_enabled || ! $account->is_available_remote) {
            return null;
        }

        if ($account->status !== 'active') {
            throw new OperationDenied('paused');
        }

        /** @var ExecutionTarget|null $target */
        $target = ExecutionTarget::query()
            ->where('account_id', $account->id)
            ->where('model_id', $model->id)
            ->first();

        if ($target !== null && (! $target->locally_enabled || ! $target->is_available_remote)) {
            throw new OperationDenied('paused');
        }

        $origin = $account->provider->base_url;
        if (! is_string($origin) || $origin === '') {
            return null;
        }

        $credentialKey = $account->credential_key ?? $account->provider->code;
        $credentials = config('llm.credentials', []);
        $secret = is_array($credentials) ? ($credentials[$credentialKey] ?? null) : null;
        if (! is_string($secret) || $secret === '') {
            return null;
        }

        $pricingData = $target !== null ? $target->effectivePricing() : $model->pricing;
        $maxOutput = is_int($context->options['max_output_tokens'] ?? null)
            ? min($context->options['max_output_tokens'], $model->max_output_tokens)
            : $model->max_output_tokens;
        $maxOutput = max(1, $maxOutput);

        $expectedReuses = is_int($context->options['expected_prefix_reuses'] ?? null)
            ? $context->options['expected_prefix_reuses']
            : 1;
        $plannedCacheTtl = $context->provider === 'openai' && $expectedReuses >= 2
            ? (is_string($context->options['prompt_cache_ttl'] ?? null) ? $context->options['prompt_cache_ttl'] : '30m')
            : 'none';
        $serviceTier = is_string($context->options['service_tier'] ?? null)
            ? $context->options['service_tier']
            : 'standard';

        $tierMultiplierKey = match ($serviceTier) {
            'batch' => 'batch_multiplier',
            'flex' => 'flex_multiplier',
            'bg_2h' => 'bg_2h_multiplier',
            'bg_8h' => 'bg_8h_multiplier',
            'priority' => 'priority_multiplier',
            default => null,
        };
        $rawTierMult = $tierMultiplierKey !== null ? ($pricingData[$tierMultiplierKey] ?? null) : null;
        $tierMultiplier = is_string($rawTierMult) && $rawTierMult !== '' ? $rawTierMult : '1.0';

        $regionalRaw = $account->provider->connection_config->get('data_residency_multiplier');
        $regionalMultiplier = is_string($regionalRaw) && $regionalRaw !== '' ? $regionalRaw : '1.0';
        if ($model->vendor === 'openai' && $account->execution_via === 'direct_api') {
            $budgetSettings = (new SafeLlmSettings)->budget();
            $configuredRegional = $budgetSettings['openai_data_residency_multiplier'];
            if ($configuredRegional !== '') {
                $regionalMultiplier = $configuredRegional;
            }
        }

        $currency = is_string($pricingData['currency'] ?? null) && $pricingData['currency'] !== ''
            ? $pricingData['currency']
            : 'USD';

        $thinkingIncludedInOutput = (bool) ($pricingData['thinking_included_in_output'] ?? $model->thinkingIncludedInOutput());
        $thinkingMaxTokens = 0;
        if (! $thinkingIncludedInOutput) {
            $budget = $context->thinking['budget'] ?? null;
            if (is_int($budget) && $budget >= 0) {
                $thinkingMaxTokens = $budget;
            } elseif ($budget === -1 || isset($context->thinking['level']) || GeminiGenerateContentClient::isGemini4($model->model_key)) {
                $thinkingMaxTokens = $maxOutput;
            }
        }

        $pricing = new PricingSnapshot(
            currency: $currency,
            version: 'catalog/2',
            purpose: OperationPurpose::Generate,
            inputMaxTokens: $model->context_window_tokens,
            outputMaxTokens: $maxOutput,
            thinkingMaxTokens: $thinkingMaxTokens,
            thinkingIncludedInOutput: $thinkingIncludedInOutput,
            inputPerMillion: is_numeric($pricingData['input_per_1m'] ?? null) ? (int) $pricingData['input_per_1m'] : $model->inputPer1mMicros(),
            outputPerMillion: is_numeric($pricingData['output_per_1m'] ?? null) ? (int) $pricingData['output_per_1m'] : $model->outputPer1mMicros(),
            thinkingPerMillion: is_numeric($pricingData['thinking_per_1m'] ?? null) ? (int) $pricingData['thinking_per_1m'] : $model->thinkingPer1mMicros(),
            fixedCharge: 0,
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: 0,
            boundEvidence: 'catalog:'.$model->model_key.':'.$account->id,
            validUntil: CarbonImmutable::now('UTC')->addDay()->toIso8601String(),
            cachedInputPerMillion: is_numeric($pricingData['cached_input_per_1m'] ?? null) ? (int) $pricingData['cached_input_per_1m'] : $model->cachedInputPer1mMicros(),
            schemaVersion: 2,
            cacheWrite30mPerMillion: is_numeric($pricingData['cache_write_30m_per_1m'] ?? null) ? (int) $pricingData['cache_write_30m_per_1m'] : $model->cacheWrite30mPer1mMicros(),
            cacheWrite12hPerMillion: is_numeric($pricingData['cache_write_12h_per_1m'] ?? null) ? (int) $pricingData['cache_write_12h_per_1m'] : $model->cacheWrite12hPer1mMicros(),
            longContextThresholdTokens: $model->long_context_threshold_tokens,
            longContextInputMultiplier: is_string($pricingData['long_context_input_multiplier'] ?? null) ? $pricingData['long_context_input_multiplier'] : $model->longContextInputMultiplier(),
            longContextOutputMultiplier: is_string($pricingData['long_context_output_multiplier'] ?? null) ? $pricingData['long_context_output_multiplier'] : $model->longContextOutputMultiplier(),
            serviceTier: $serviceTier,
            tierMultiplier: $tierMultiplier,
            regionalMultiplier: $regionalMultiplier,
            plannedCacheTtl: $plannedCacheTtl,
        );

        $profile = AnalysisProviderConnection::requestProfile();
        $urlPolicy = $this->urlPolicies[rtrim($origin, '/')] ?? null;

        return new AnalysisProviderConnection($context, $origin, $pricing, '', $profile, $secret, $urlPolicy);
    }

    private static function sameOrigin(mixed $pinnedOrigin, string $configuredOrigin): bool
    {
        if ($pinnedOrigin === null) {
            return true;
        }
        if (! is_string($pinnedOrigin) || $pinnedOrigin === '') {
            return false;
        }
        $normalized = rtrim($pinnedOrigin, '/');
        $parts = parse_url($normalized);
        if (! is_array($parts) || array_diff_key($parts, array_flip(['scheme', 'host', 'port'])) !== []) {
            return false;
        }

        try {
            return CanonicalOrigin::fromUrl($normalized)->equals(CanonicalOrigin::fromUrl($configuredOrigin));
        } catch (\InvalidArgumentException) {
            return false;
        }
    }
}
