<?php

declare(strict_types=1);

namespace App\Repositories\Llm\Catalog;

use App\Models\Llm\LlmModel;
use Illuminate\Database\Eloquent\Collection;

final readonly class LlmModelRepository
{
    public function findActiveByKey(string $key): ?LlmModel
    {
        LlmModel::assertAllowedModelKey($key);

        return LlmModel::query()
            ->where('model_key', $key)
            ->where('is_active', true)
            ->first();
    }

    public function findByKey(string $key): ?LlmModel
    {
        LlmModel::assertAllowedModelKey($key);

        return LlmModel::query()
            ->where('model_key', $key)
            ->first();
    }

    /** @return Collection<int, LlmModel> */
    public function active(): Collection
    {
        return LlmModel::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }
}
