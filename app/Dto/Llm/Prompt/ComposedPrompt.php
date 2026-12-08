<?php

declare(strict_types=1);

namespace App\Dto\Llm\Prompt;

/**
 * Результат композиции системной части шага (`PromptComposer`). `systemPart` —
 * байт-в-байт стабильный между вызовами вход `LlmPrompt::systemPart` (implicit-cache префикс); `rulesHash` — `sha256(systemPart)` (`rules_hash`, инвалидация
 * кэша); `promptVersionSet` — `key => version` участвовавших промтов (`llm_provider_calls.prompt_version_set`,
 * воспроизводимость).
 *
 * @param  array<string, int>  $promptVersionSet
 */
final readonly class ComposedPrompt
{
    /** @param array<string, int> $promptVersionSet */
    public function __construct(
        public string $systemPart,
        public string $rulesHash,
        public array $promptVersionSet,
        public ?string $attachedUserInstruction = null,
    ) {}
}
