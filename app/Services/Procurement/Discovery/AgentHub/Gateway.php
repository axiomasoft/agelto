<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\AgentHub;

use App\Services\Procurement\Discovery\Execution\Receipt;

interface Gateway
{
    public function generate(string $target, string $key, string $payload): Receipt;
}
