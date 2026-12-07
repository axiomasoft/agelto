<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Dto\Llm\Prompt\ComposedPrompt;
use App\Enums\Llm\PromptStep;
use App\Models\Llm\Prompt;
use App\Repositories\Llm\PromptReadRepository;
use App\Services\Llm\Schema\PromptContextGenerator;
use Illuminate\Support\Collection;

/**
 * Собирает системную часть шага:
 * правила из `llm_prompts` (global → step-global → step, `priority` ASC внутри) + блок
 * БД-словарей (`PromptContextGenerator`). Композиция детерминирована — это префикс
 * implicit-кэша всех провайдеров.
 */
final readonly class PromptComposer
{
    public function __construct(
        private PromptReadRepository $prompts,
        private PromptContextGenerator $schemas,
    ) {}

    /**
     * @param  list<class-string>  $schemaClasses  Устаревший параметр совместимости; словари читаются из БД по `$step`.
     * @param  Collection<int, Prompt>|null  $resolvedPrompts  Предзагруженный снимок активных промтов шага.
     */
    public function compose(
        PromptStep $step,
        array $schemaClasses = [],
        bool $includeDictionaries = true,
        ?Collection $resolvedPrompts = null,
    ): ComposedPrompt {
        $prompts = $resolvedPrompts ?? $this->prompts->activeForSteps($step->compositionChain(), $step->documentTypeScope());

        $parts = [];

        $rulesContent = $prompts->pluck('content')->implode("\n\n---\n\n");
        if ($rulesContent !== '') {
            $parts[] = $rulesContent;
        }

        $dictionaryBlock = $includeDictionaries ? $this->schemas->generateForStep($step) : '';
        if ($dictionaryBlock !== '') {
            $parts[] = $dictionaryBlock;
        }

        $systemPart = implode("\n\n---\n\n", $parts);

        return new ComposedPrompt(
            systemPart: $systemPart,
            rulesHash: $this->schemas->rulesHash($systemPart),
            promptVersionSet: $prompts
                ->mapWithKeys(fn (Prompt $prompt): array => [$prompt->key => $prompt->version])
                ->all(),
        );
    }
}
