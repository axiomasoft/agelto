<?php

declare(strict_types=1);

namespace App\Console\Commands\Llm;

use App\Services\Llm\AgentHub\AgentHubCatalogSynchronizer;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'llm:agenthub:sync', description: 'Синхронизировать каталог AgentHub')]
#[Signature('llm:agenthub:sync {connection=default}')]
final class SyncAgentHubCatalogCommand extends Command
{
    public function handle(AgentHubCatalogSynchronizer $catalog): int
    {
        try {
            $count = $catalog->sync($this->argument('connection'));
        } catch (\RuntimeException|\InvalidArgumentException|\JsonException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }
        $this->info('Целей в снимке AgentHub: '.$count);

        return self::SUCCESS;
    }
}
