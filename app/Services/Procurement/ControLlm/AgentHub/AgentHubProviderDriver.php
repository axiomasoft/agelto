<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use App\Enums\Llm\BillingMode;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Execution\ReceiptPolicy;
use ControLlm\Contracts\Providers\ExternalProviderDriver;
use ControLlm\Contracts\Providers\ProviderWireCodec;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use InvalidArgumentException;
use Override;
use Throwable;

/**
 * Host-side ControLlm ExternalProviderDriver SPI implementation plugging AgentHub
 * into ControLlm's neutral codec, receipt, pricing, and routing pipeline.
 */
final readonly class AgentHubProviderDriver implements ExternalProviderDriver
{
    public function __construct(
        private AgentHubOptions $agentHubOptions = new AgentHubOptions,
        private WireOptions $wireOptions = new WireOptions,
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    #[Override]
    public function key(): string
    {
        return BuiltinProvider::AgentHub->value;
    }

    #[Override]
    public function wireCodec(): ProviderWireCodec
    {
        return new AgentHubWireCodec($this->agentHubOptions, $this->wireOptions);
    }

    #[Override]
    public function receiptPolicy(): ReceiptPolicy
    {
        return new AgentHubReceiptPolicy(options: $this->options);
    }

    #[Override]
    public function isAsyncPolling(): bool
    {
        return true;
    }

    #[Override]
    public function resolveOrigin(ResolvedExecutionTarget $target, ?LlmAccount $account = null): ?string
    {
        $resolvedAccount = $account ?? $target->account;
        $connectionId = $resolvedAccount->remote_connection_id ?? 'default';

        try {
            return AgeltoAgentHubConnection::configured($connectionId)->origin;
        } catch (Throwable) {
            // Fall back to explicit options or provider base_url.
        }

        if (is_string($this->agentHubOptions->baseUrl) && trim($this->agentHubOptions->baseUrl) !== '') {
            return rtrim(trim($this->agentHubOptions->baseUrl), '/');
        }

        return null;
    }

    #[Override]
    public function defaultCredentialKey(): string
    {
        return 'agenthub_default';
    }

    #[Override]
    public function supportsPolicyMaxOutputTokens(): bool
    {
        return false;
    }

    #[Override]
    public function buildPricingSnapshot(LlmAccount $account, array $pricingData, string $serviceTier): PricingSnapshot
    {
        return match ($account->billing_mode) {
            BillingMode::SubscriptionQuota->value => new PricingSnapshot(
                currency: 'USD',
                version: 'agenthub/1',
                purpose: OperationPurpose::Generate,
                inputMaxTokens: 0,
                outputMaxTokens: 0,
                thinkingMaxTokens: 0,
                thinkingIncludedInOutput: false,
                inputPerMillion: 0,
                outputPerMillion: 0,
                thinkingPerMillion: 0,
                fixedCharge: 0,
                cacheCreateCharge: 0,
                storageTokenHoursMax: 0,
                storagePerTokenHour: 0,
                boundEvidence: 'agenthub:subscription_quota:strict',
                validUntil: '9999-12-31T00:00:00Z',
            ),
            BillingMode::MeteredApi->value => AgentHubPricing::metered($pricingData),
            default => throw new InvalidArgumentException('Unsupported AgentHub billing mode.'),
        };
    }

    #[Override]
    public function buildPinnedContext(
        ResolvedExecutionTarget $resolved,
        int $maxOutputTokens,
        string $routePolicyVersion,
    ): PinnedLlmContext {
        $connectionId = $resolved->account->remote_connection_id ?? 'default';
        $hubAccount = $resolved->account->budget_account_id;
        $hubOrigin = $resolved->account->provider->base_url ?? '';
        if ($hubOrigin === '') {
            try {
                $hubOrigin = AgeltoAgentHubConnection::configured($connectionId)->origin;
            } catch (Throwable) {
                $hubOrigin = is_string($this->agentHubOptions->baseUrl) ? rtrim(trim($this->agentHubOptions->baseUrl), '/') : '';
            }
        }

        $apiVersion = is_string($resolved->account->provider->connection_config->get('api_version'))
            ? (string) $resolved->account->provider->connection_config->get('api_version')
            : 'v1';

        $options = [
            'connection_id' => $connectionId,
            'remote_account_id' => $resolved->account->remote_account_id,
            'remote_provider' => $resolved->account->remote_provider ?? 'agenthub',
            'billing_mode' => $resolved->account->billing_mode,
            'failover_policy' => 'none',
            'input_mode' => $resolved->inputMode,
        ];
        if ($resolved->inputMode === AnalysisInputMode::AttachedDocumentDialogue->value) {
            $options += AgentHubDocumentOptions::pin($resolved->target, $connectionId, $this->agentHubOptions->defaultPreset);
        } else {
            $server = $resolved->target->capabilities_override['agenthub_server'] ?? null;
            if (is_array($server) && ($server['connection'] ?? null) === $connectionId
                && ($server['revision'] ?? null) === $resolved->target->catalog_revision
                && is_array($server['server_features'] ?? null)
                && in_array('job_priority', $server['server_features'], true)) {
                $options['agenthub_supports_job_priority'] = true;
            }
        }
        if ($hubOrigin !== '') {
            $options['origin'] = $hubOrigin;
        }
        if ($resolved->account->billing_mode === BillingMode::MeteredApi->value) {
            $options['agenthub_pricing'] = CanonicalJson::encode($resolved->target->effectivePricing());
        }

        $thinking = $resolved->resolvedEffort !== null
            ? ['effort' => $resolved->resolvedEffort]
            : [];

        return new PinnedLlmContext(
            provider: $resolved->account->provider->driver,
            account: $hubAccount,
            apiVersion: $apiVersion,
            model: $resolved->model->model_key,
            routePolicyVersion: $routePolicyVersion,
            options: $options,
            thinking: $thinking,
            catalogAccountId: $resolved->account->id,
            billingMode: $resolved->account->billing_mode,
            billingTier: $resolved->account->billing_tier,
        );
    }
}
