<?php

declare(strict_types=1);

namespace App\Dto\Llm\AgentHub;

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Models\Llm\ExecutionTarget;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Llm\Schema\CanonicalJson;

final readonly class ExecutionTargetSnapshot
{
    public function __construct(
        public string $connectionId,
        public string $accountId,
        public string $provider,
        public string $model,
        public string $billingMode,
        public int $revision,
        public ?string $effort,
        public ?string $meteredPricing = null,
    ) {}

    public static function select(ExecutionTarget $target, ?string $effort, bool $attached): self
    {
        $account = $target->account;
        if ($account === null) {
            throw new \InvalidArgumentException('Цель AgentHub не привязана к аккаунту.');
        }

        $allowedEfforts = $target->effectiveAllowedEfforts();
        $effort ??= $target->effectiveDefaultEffort();
        $billingMode = $account->billing_mode;
        $remoteKind = match ($account->execution_via) {
            'agenthub_cli' => 'cli',
            'agenthub_api' => 'api',
            default => throw new \InvalidArgumentException('Цель AgentHub поддерживает только execution_via agenthub_cli или agenthub_api.'),
        };
        $metered = $billingMode === 'metered_api';
        $capabilities = $target->effectiveCapabilities();

        if (($effort === null && $allowedEfforts !== [])
            || ($effort !== null && ! in_array($effort, $allowedEfforts, true))
            || ! in_array([$remoteKind, $billingMode], [['cli', 'subscription_quota'], ['api', 'metered_api']], true)
            || ($attached && (($capabilities['supports_attachments'] ?? false) !== true
                || ($metered && ($capabilities['normalized_files'] ?? false) !== true)))) {
            throw new \InvalidArgumentException('Цель AgentHub не поддерживает этот режим, усилие или условия тарификации.');
        }

        $connectionId = $account->remote_connection_id;
        $remoteAccountId = $account->remote_account_id;
        if (! is_string($connectionId) || $connectionId === '' || ! is_string($remoteAccountId) || $remoteAccountId === '') {
            throw new \InvalidArgumentException('Цель AgentHub требует непустых remote_connection_id и remote_account_id.');
        }

        $pricing = null;
        if ($metered) {
            $catalogPricing = $target->effectivePricing();
            AgentHubPricing::metered($catalogPricing);
            $pricing = CanonicalJson::encode($catalogPricing);
        }

        return new self(
            $connectionId,
            $remoteAccountId,
            $account->remote_provider ?? 'agenthub',
            $target->remote_model_id,
            $billingMode,
            $target->catalog_revision ?? 0,
            $effort,
            $pricing,
        );
    }

    /** @param array<string, bool|int|string|null> $contract */
    public function context(AgentHubConnection $connection, string $mode, array $contract = []): PinnedLlmContext
    {
        return new PinnedLlmContext('agenthub', $connection->account, 'v1', $this->model, 'agenthub/catalog:'.$this->revision, [
            'connection_id' => $this->connectionId, 'origin' => $connection->origin,
            'remote_account_id' => $this->accountId, 'remote_provider' => $this->provider,
            'billing_mode' => $this->billingMode, 'failover_policy' => 'none', 'input_mode' => $mode,
            ...$contract,
            ...($this->meteredPricing === null ? [] : ['agenthub_pricing' => $this->meteredPricing]),
        ], ['effort' => $this->effort]);
    }
}
