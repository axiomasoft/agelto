<?php

declare(strict_types=1);

namespace App\Jobs\Llm;

use App\Services\Llm\AgentHub\AgentHubCatalogSynchronizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;

#[Tries(1)]
#[MaxExceptions(1)]
final class SyncAgentHubCatalogJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout = 60;

    public function __construct(public readonly string $connectionId = 'default') {}

    public function handle(AgentHubCatalogSynchronizer $synchronizer): void
    {
        $synchronizer->sync($this->connectionId);
    }
}
