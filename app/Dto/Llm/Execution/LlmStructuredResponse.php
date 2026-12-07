<?php

declare(strict_types=1);

namespace App\Dto\Llm\Execution;

use App\Enums\Llm\FinishReason;

/**
 * Ответ structured generation — `$data` decoded JSON ПО СХЕМЕ, ещё не
 * гидратирован в конкретный Data-класс: гидрация и доменная валидация — ответственность
 * `StructuredTaskValidator`, а не этого транспортного слоя. `finishReason` обязателен
 * (не nullable) — гейт MAX_TOKENS применяется ДО json_decode.
 *
 * @param  array<string, mixed>  $data
 */
final readonly class LlmStructuredResponse
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public array $data,
        public LlmUsage $usage,
        public FinishReason $finishReason,
        public string $raw,
    ) {}
}
