<?php

declare(strict_types=1);

namespace App\Repositories\Llm;

use App\Enums\Llm\BuiltinProvider;
use App\Support\Database\SqlRow;
use Illuminate\Support\Facades\DB;

final readonly class AgentHubProviderRepository
{
    public function find(): ?SqlRow
    {
        return SqlRow::one('SELECT id, base_url FROM llm_providers WHERE code = ?', [BuiltinProvider::AgentHub->value]);
    }

    public function updateUrl(int $id, string $expectedUrl): void
    {
        DB::table('llm_providers')
            ->where('id', $id)
            ->update([
                'base_url' => $expectedUrl,
                'updated_at' => now(),
            ]);
    }
}
