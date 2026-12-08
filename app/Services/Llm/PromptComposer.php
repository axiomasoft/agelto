<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Dto\Llm\Prompt\ComposedPrompt;
use App\Enums\Llm\DocumentTypeScope;
use App\Enums\Llm\PromptStep;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\Prompt;
use App\Repositories\Llm\PromptReadRepository;
use App\Services\Llm\Contracts\ReusableCorrectionProvider;
use App\Services\Llm\Schema\PromptContextGenerator;
use Illuminate\Support\Collection;
use InvalidArgumentException;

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
        private ?ReusableCorrectionProvider $corrections = null,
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
        ?Prompt $candidatePrompt = null,
        ?ParsingDictionary $candidateDictionary = null,
        bool $includeCorrections = true,
    ): ComposedPrompt {
        $chain = $step->compositionChain();
        $scope = $step->documentTypeScope();
        $prompts = $resolvedPrompts ?? $this->prompts->activeForSteps($chain, $scope);

        if ($candidatePrompt !== null) {
            $stepValues = array_map(static fn (PromptStep $chainStep): string => $chainStep->value, $chain);
            if (! in_array($candidatePrompt->step, $stepValues, true)) {
                throw new InvalidArgumentException("Candidate prompt '{$candidatePrompt->key}' step '{$candidatePrompt->step}' is incompatible with step '{$step->value}'.");
            }

            $allowedDocTypes = array_values(array_unique([$scope->key(), DocumentTypeScope::Any->value]));
            if (! in_array($candidatePrompt->document_type, $allowedDocTypes, true)) {
                throw new InvalidArgumentException("Candidate prompt '{$candidatePrompt->key}' document_type '{$candidatePrompt->document_type}' is incompatible with scope '{$scope->key()}'.");
            }

            $candidateId = $candidatePrompt->getKey();
            $prompts = $prompts
                ->reject(static fn (Prompt $prompt): bool => $candidateId !== null && $prompt->getKey() === $candidateId)
                ->push($candidatePrompt);

            $prompts = $this->prompts->resolveFromCollection($prompts, $chain, $scope, $candidatePrompt);
        }

        $parts = [];

        $rulesContent = $prompts->pluck('content')->implode("\n\n---\n\n");
        if ($rulesContent !== '') {
            $parts[] = $rulesContent;
        }

        $dictionaryBlock = $includeDictionaries ? $this->schemas->generateForStep($step, $candidateDictionary) : '';
        if ($dictionaryBlock !== '') {
            $parts[] = $dictionaryBlock;
        }

        if ($includeCorrections && $this->corrections !== null && $scope->key() !== DocumentTypeScope::Any->value) {
            $hints = $this->corrections->hintsForDocumentType($scope->key());
            if ($hints !== []) {
                $correctionLines = array_map(static fn (string $hint): string => "- {$hint}", $hints);
                $parts[] = "Уточнения оператора по предыдущим разборам.\n".implode("\n", $correctionLines);
            }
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
