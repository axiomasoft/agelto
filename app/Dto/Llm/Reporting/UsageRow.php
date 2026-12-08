<?php

declare(strict_types=1);

namespace App\Dto\Llm\Reporting;

use Carbon\CarbonImmutable;

/**
 * Одна строка ответа источника расхода. Ось, не выбранная
 * запросом, приходит как `null` — «схлопнута», а не «неизвестна». Денег-производных (рубли,
 * экономия кэша) строка не несёт: их считает потребитель.
 */
final readonly class UsageRow
{
    public function __construct(
        public ?CarbonImmutable $day,
        public ?string $provider,
        public ?string $model,
        public ?string $purpose,
        public int $calls,
        public int $promptTokens,
        public int $cachedTokens,
        public int $completionTokens,
        public int $costMicros,
        public int $unknownCalls = 0,
        public int $reservedMicros = 0,
        public string $currency = 'USD',
        public int $thinkingTokens = 0,
        public int $cacheWrite30mTokens = 0,
        public int $cacheWrite12hTokens = 0,
    ) {}
}
