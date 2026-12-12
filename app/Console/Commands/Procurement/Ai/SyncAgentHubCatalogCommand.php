<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Ai;

use App\Services\Procurement\ControLlm\AgentHub\AgentHubCatalogSynchronizer;
use Illuminate\Console\Command;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Synchronizes execution targets and quota snapshots from an AgentHub connection.
 */
#[AsCommand(name: 'llm:agenthub:sync')]
final class SyncAgentHubCatalogCommand extends Command
{
    protected $signature = 'llm:agenthub:sync {connection=default : AgentHub connection identifier}';

    protected $description = 'Synchronize execution targets from the AgentHub catalog';

    public function handle(AgentHubCatalogSynchronizer $catalog): int
    {
        $rawConnection = $this->argument('connection');
        $connectionId = trim($rawConnection) !== '' ? trim($rawConnection) : 'default';

        try {
            $count = $catalog->sync($connectionId);
        } catch (RuntimeException|InvalidArgumentException|JsonException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        $this->info('Synced AgentHub targets: '.$count);

        return self::SUCCESS;
    }
}
