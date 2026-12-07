<?php

declare(strict_types=1);

namespace App\Dto\Llm\Execution;

use App\Enums\Llm\FinishReason;

/**
 * Нетипизированный текстовый ответ провайдера. `raw` — сырой текст ответа.
 */
final readonly class LlmResponse
{
    public function __construct(
        public string $data,
        public LlmUsage $usage,
        public FinishReason $finishReason,
        public string $raw,
    ) {}
}
