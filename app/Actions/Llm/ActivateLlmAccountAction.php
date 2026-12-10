<?php

declare(strict_types=1);

namespace App\Actions\Llm;

use App\Models\Llm\LlmAccount;
use App\Repositories\Llm\Catalog\LlmAccountRepository;
use App\Services\Llm\Contracts\LlmIncidentGateway;

final readonly class ActivateLlmAccountAction
{
    public function __construct(
        private LlmAccountRepository $accounts,
        private ?LlmIncidentGateway $incidents = null,
    ) {}

    public function execute(string $accountId, string $actor, string $reason = 'Баланс пополнен'): LlmAccount
    {
        $account = $this->accounts->reactivateAccount(
            accountId: $accountId,
            actor: $actor,
            reason: $reason,
        );

        try {
            $this->incidents?->resolveAllRoutesExhausted();
        } catch (\Throwable) {
            // Incident resolution must not block account reactivation.
        }

        return $account;
    }
}
