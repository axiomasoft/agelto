<?php

declare(strict_types=1);

namespace App\Repositories\Llm;

use App\Enums\Llm\ExecutionVia;
use ControLlm\Domain\Enums\LlmAccountStatus;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class LlmAccountReadRepository
{
    public function maxAgentHubConcurrency(): ?int
    {
        $max = LlmAccount::query()
            ->whereIn('execution_via', [ExecutionVia::AgentHubCli->value, ExecutionVia::AgentHubApi->value])
            ->where('locally_enabled', true)
            ->where('is_available_remote', true)
            ->where('status', LlmAccountStatus::Active->value)
            ->max('max_concurrency');

        return is_numeric($max) ? (int) $max : null;
    }

    /** @return LengthAwarePaginator<int, LlmAccount> */
    public function llmAccounts(int $page, int $perPage): LengthAwarePaginator
    {
        $paginator = LlmAccount::query()
            ->with('provider')
            ->orderBy('label')
            ->orderBy('id')
            ->paginate(perPage: $perPage, pageName: 'accountsPage', page: $page);

        $items = $paginator->getCollection();
        if ($items->isNotEmpty()) {
            (new EloquentCollection($items->all()))->load([
                'quotaSnapshots' => static fn ($query) => $query->orderBy('quota_group'),
            ]);
        }

        return $paginator;
    }
}
