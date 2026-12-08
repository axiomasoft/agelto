<?php

declare(strict_types=1);

namespace App\Services\Llm\Contracts;

use SensitiveParameter;

/**
 * Port for executing OpenAI Organization Admin Costs GET requests through owned outbound transport.
 */
interface OpenAiCostsTransport
{
    /**
     * @return array{status: int, body: string}
     */
    public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array;
}
