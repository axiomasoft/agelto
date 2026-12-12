<?php

declare(strict_types=1);

namespace App\Repositories\Llm;

use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class LlmAccountReadRepository
{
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
