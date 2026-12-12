<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Prompts;

use App\Models\Llm\ParsingDictionary;
use App\Repositories\Llm\ParsingDictionaryRepository;
use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Enums\DocumentTypeScope;
use InvalidArgumentException;

/**
 * Renders deterministic synonym-dictionary blocks from `llm_parsing_dictionaries` / `llm_parsing_dictionary_entries`
 * via {@see ParsingDictionaryRepository} for system prompt composition and `rules_hash` stability.
 *
 * @phpstan-import-type DictionaryPayload from ParsingDictionaryRepository
 */
final readonly class PromptContextGenerator
{
    private const string HEADER = 'Словари синонимов. Слева — каноническое имя поля или значения контракта, справа — как та же величина может называться в документе. Сопоставляй по смыслу, а не по написанию; список синонимов не исчерпывающий.';

    /**
     * Companion contract fields sharing a document column with a primary entry.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const array COMPANION_CANONICAL_KEYS = [
        'estimate_column_headers' => [
            'index_value' => ['index_code'],
        ],
    ];

    public function __construct(
        private ParsingDictionaryRepository $dictionaries,
    ) {}

    /**
     * Renders active dictionary blocks for a ControLlm scope and prompt step, with optional candidate override.
     */
    public function renderForStep(
        DocumentScope $scope,
        PromptStep $step,
        ?ParsingDictionary $candidateDictionary = null,
    ): string {
        $dictionaries = $this->dictionaries->forStep($scope->key(), $step->value);

        if ($candidateDictionary !== null) {
            $candidatePayload = null;
            $id = $candidateDictionary->getKey();
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $candidatePayload = $this->dictionaries->findForPreview((int) $id);
            }
            if ($candidatePayload === null && $candidateDictionary->relationLoaded('entries')) {
                $candidatePayload = $this->dictionaries->serializeDictionary($candidateDictionary);
            }

            if ($candidatePayload === null) {
                throw new InvalidArgumentException("Candidate dictionary '{$candidateDictionary->code}' cannot be resolved for step '{$step->value}'.");
            }

            $scopeKey = $step->documentTypeScope()->key();
            $allowedDocTypes = array_values(array_unique([$scopeKey, DocumentTypeScope::Any->value]));
            if (! in_array($candidatePayload['document_type'], $allowedDocTypes, true)) {
                throw new InvalidArgumentException("Candidate dictionary '{$candidatePayload['code']}' document_type '{$candidatePayload['document_type']}' is incompatible with scope '{$scopeKey}'.");
            }

            if (! in_array($step->value, $candidatePayload['applies_to_steps'], true)) {
                throw new InvalidArgumentException("Candidate dictionary '{$candidatePayload['code']}' does not apply to step '{$step->value}'.");
            }

            $dictionaries = array_values(array_filter(
                $dictionaries,
                static fn (array $dict): bool => $dict['id'] !== $candidatePayload['id'] && $dict['code'] !== $candidatePayload['code'],
            ));
            $dictionaries[] = $candidatePayload;
            usort($dictionaries, static fn (array $left, array $right): int => ($left['sort_order'] <=> $right['sort_order'])
                ?: strcmp($left['code'], $right['code']));
        }

        return $this->renderDictionaries($dictionaries);
    }

    public function generateForCode(string $code): string
    {
        $dictionary = $this->dictionaries->findByCode($code);

        return $dictionary === null ? '' : $this->renderDictionaries([$dictionary]);
    }

    public function previewDictionary(ParsingDictionary $dictionary): string
    {
        $id = $dictionary->getKey();
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return $dictionary->relationLoaded('entries')
                ? $this->renderDictionaries([$this->dictionaries->serializeDictionary($dictionary)])
                : '';
        }

        $payload = $this->dictionaries->findForPreview((int) $id);

        return $payload === null ? '' : $this->renderDictionaries([$payload]);
    }

    public function rulesHash(string $systemPart): string
    {
        return hash('sha256', $systemPart);
    }

    /**
     * @param  list<DictionaryPayload>  $dictionaries
     */
    private function renderDictionaries(array $dictionaries): string
    {
        $blocks = [];

        foreach ($dictionaries as $dictionary) {
            $lines = [];
            $existingKeys = [];
            foreach ($dictionary['entries'] as $entry) {
                $existingKeys[$entry['canonical_key']] = true;
            }

            $companionsMap = self::COMPANION_CANONICAL_KEYS[$dictionary['code']] ?? [];

            foreach ($dictionary['entries'] as $entry) {
                $synonyms = $entry['aliases'];
                if ($synonyms === []) {
                    continue;
                }

                $quoted = implode(', ', array_map(static fn (string $synonym): string => "«{$synonym}»", $synonyms));
                $note = is_string($entry['description']) && trim($entry['description']) !== ''
                    ? ' — '.trim($entry['description'])
                    : '';

                foreach ($companionsMap[$entry['canonical_key']] ?? [] as $companionKey) {
                    if (! isset($existingKeys[$companionKey])) {
                        $lines[] = "- {$companionKey}: {$quoted}{$note}";
                    }
                }

                $lines[] = "- {$entry['canonical_key']}: {$quoted}{$note}";
            }

            if ($lines !== []) {
                $blocks[] = "{$dictionary['code']}:\n".implode("\n", $lines);
            }
        }

        return $blocks === [] ? '' : self::HEADER."\n\n".implode("\n\n", $blocks);
    }
}
