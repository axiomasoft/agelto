<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub\Contracts;

interface AgentHubCatalogTransport
{
    /** @return array<string, mixed> */
    public function fetchCatalog(string $connectionId): array;
}
