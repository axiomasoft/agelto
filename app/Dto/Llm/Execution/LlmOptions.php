<?php

declare(strict_types=1);

namespace App\Dto\Llm\Execution;

use App\Dto\Llm\Prompt\LlmCacheHandle;

/**
 * Параметры одного вызова провайдера. `cacheHandle` — ЕДИНСТВЕННОЕ место, где живёт
 * cache-hint: интерпретация — на адаптере (Gemini → `cachedContentName`, Anthropic →
 * `cache_control`, OpenAI → `prompt_cache_key`, vLLM → no-op). `provider`/`model` — строковые
 * идентификаторы каталога (`llm_providers`/`llm_models`), не сами Eloquent-объекты.
 *
 * Вызовы выполняются через владельца запроса с отдельной привязкой подключения.
 *
 * `thinkingLevel` — уровень размышления линейки Gemini (`LOW`/`MEDIUM`/`HIGH`/`XHIGH`),
 * `null` — не передавать провайдеру вовсе.
 */
final readonly class LlmOptions
{
    public function __construct(
        public string $provider,
        public string $model,
        public float $temperature,
        public int $maxTokens,
        public ?LlmCacheHandle $cacheHandle = null,
        public ?string $baseUrl = null,
        public ?string $apiKeyEnv = null,
        public ?string $thinkingLevel = null,
        public ?int $requestTimeoutSeconds = null,
    ) {}
}
