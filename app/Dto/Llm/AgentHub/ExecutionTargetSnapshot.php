<?php

declare(strict_types=1);

namespace App\Dto\Llm\AgentHub;

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Models\Llm\ExecutionTarget;
use App\Services\Llm\AgentHub\AgentHubConnection;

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
    ) {}

    public static function select(ExecutionTarget $target, ?string $effort, bool $attached): self
    {
        $effort ??= $target->default_effort;
        if (($effort === null && $target->allowed_efforts !== [])
            || ($effort !== null && ! in_array($effort, $target->allowed_efforts, true))
            || $target->billing_mode !== 'subscription_quota'
            || ($attached && ($target->capabilities['supports_attachments'] ?? false) !== true)) {
            throw new \InvalidArgumentException('Цель AgentHub не поддерживает этот режим, усилие или условия тарификации.');
        }

        return new self($target->connection_id, $target->remote_account_id, $target->remote_provider,
            $target->model_id, $target->billing_mode, $target->catalog_revision, $effort);
    }

    /** @param array<string, bool|int|string|null> $contract */
    public function context(AgentHubConnection $connection, string $mode, array $contract = []): PinnedLlmContext
    {
        return new PinnedLlmContext('agenthub', $connection->account, 'v1', $this->model, 'agenthub/catalog:'.$this->revision, [
            'connection_id' => $this->connectionId, 'origin' => $connection->origin,
            'remote_account_id' => $this->accountId, 'remote_provider' => $this->provider,
            'billing_mode' => $this->billingMode, 'failover_policy' => 'none', 'input_mode' => $mode,
            ...$contract,
        ], ['effort' => $this->effort]);
    }
}
