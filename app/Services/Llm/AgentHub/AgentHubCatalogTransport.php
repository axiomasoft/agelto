<?php

declare(strict_types=1);

namespace App\Services\Llm\AgentHub;

use Illuminate\Http\Client\Response;

interface AgentHubCatalogTransport
{
    public function catalog(AgentHubConnection $connection): Response;
}
