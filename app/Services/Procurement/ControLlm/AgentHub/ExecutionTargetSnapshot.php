<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use App\Enums\Llm\BillingMode;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\ExecutionVia;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use InvalidArgumentException;

final readonly class ExecutionTargetSnapshot
{
    /** @param array<string, bool|int|string|null> $documentOptions */
    public function __construct(
        public string $connectionId,
        public string $accountId,
        public string $provider,
        public string $model,
        public string $billingMode,
        public int $revision,
        public ?string $effort,
        public ?string $meteredPricing = null,
        public ?string $billingTier = null,
        public array $documentOptions = [],
        public ?string $catalogAccountId = null,
    ) {}

    public static function select(ExecutionTarget $target, ?string $effort, bool $attached): self
    {
        $account = $target->account;
        if ($account === null) {
            throw new InvalidArgumentException('Цель AgentHub не привязана к аккаунту.');
        }

        $allowedEfforts = $target->effectiveAllowedEfforts();
        $effort ??= $target->effectiveDefaultEffort();
        $billingMode = $account->billing_mode;
        $remoteKind = match ($account->execution_via) {
            ExecutionVia::AgentHubCli->value => 'cli',
            ExecutionVia::AgentHubApi->value => 'api',
            default => throw new InvalidArgumentException('Цель AgentHub поддерживает только execution_via agenthub_cli или agenthub_api.'),
        };
        $metered = $billingMode === BillingMode::MeteredApi->value;
        $capabilities = $target->effectiveCapabilities();

        if (($effort === null && $allowedEfforts !== [])
            || ($effort !== null && ! in_array($effort, $allowedEfforts, true))
            || ! in_array([$remoteKind, $billingMode], [['cli', BillingMode::SubscriptionQuota->value], ['api', BillingMode::MeteredApi->value]], true)
            || ($attached && (($capabilities['supports_attachments'] ?? false) !== true
                || ($metered && ($capabilities['normalized_files'] ?? false) !== true)))) {
            throw new InvalidArgumentException('Цель AgentHub не поддерживает этот режим, усилие или условия тарификации.');
        }

        $connectionId = $account->remote_connection_id;
        $remoteAccountId = $account->remote_account_id;
        if (! is_string($connectionId) || $connectionId === '' || ! is_string($remoteAccountId) || $remoteAccountId === '') {
            throw new InvalidArgumentException('Цель AgentHub требует непустых remote_connection_id и remote_account_id.');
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
            $account->billing_tier,
            $attached ? AgentHubDocumentOptions::pin($target, $connectionId, AgentHubOptions::fromConfig()->defaultPreset) : [],
            $account->id !== '' ? $account->id : null,
        );
    }

    /** @param array<string, bool|int|string|null> $contract */
    public function context(string $account, string $origin, string $mode, array $contract = []): PinnedLlmContext
    {
        /** @var array<string, bool|int|string|null> $options */
        $options = [
            'connection_id' => $this->connectionId,
            'origin' => $origin,
            'remote_account_id' => $this->accountId,
            'remote_provider' => $this->provider,
            'billing_mode' => $this->billingMode,
            'failover_policy' => 'none',
            'input_mode' => $mode,
            ...$contract,
            ...$this->documentOptions,
            ...($this->meteredPricing === null ? [] : ['agenthub_pricing' => $this->meteredPricing]),
        ];

        return new PinnedLlmContext(
            BuiltinProvider::AgentHub->value,
            $account,
            'v1',
            $this->model,
            'agenthub/catalog:'.$this->revision,
            $options,
            ['effort' => $this->effort],
            catalogAccountId: $this->catalogAccountId,
            billingMode: $this->billingMode,
            billingTier: $this->billingTier,
        );
    }
}
