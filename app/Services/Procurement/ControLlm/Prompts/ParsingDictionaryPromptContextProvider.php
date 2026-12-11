<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Prompts;

use App\Models\Llm\ParsingDictionary;
use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptContextProvider;
use ControLlm\Contracts\Prompts\PromptStep;

/**
 * Packman {@see PromptContextProvider} contributor injecting active parsing dictionary synonym blocks.
 */
final readonly class ParsingDictionaryPromptContextProvider implements PromptContextProvider
{
    public function __construct(
        private PromptContextGenerator $generator,
    ) {}

    public function key(): string
    {
        return 'agelto_parsing_dictionaries';
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function render(DocumentScope $scope, PromptStep $step, array $context = []): ?string
    {
        $candidate = $context['candidate_dictionary'] ?? null;
        $candidateDictionary = $candidate instanceof ParsingDictionary ? $candidate : null;

        $rendered = $this->generator->renderForStep($scope, $step, $candidateDictionary);

        return $rendered === '' ? null : $rendered;
    }
}
