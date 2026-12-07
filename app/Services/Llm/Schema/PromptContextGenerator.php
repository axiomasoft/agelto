<?php

declare(strict_types=1);

namespace App\Services\Llm\Schema;

use App\Enums\Llm\PromptStep;
use App\Models\Llm\ParsingDictionary;
use App\Repositories\Llm\ParsingDictionaryRepository;

/**
 * Собирает блок СЛОВАРЕЙ СИНОНИМОВ шага для системной инструкции LLM из БД-словарей
 * (`llm_parsing_dictionaries` / `llm_parsing_dictionary_entries`) через {@see ParsingDictionaryRepository}.
 *
 * Выход детерминирован (`sort_order ASC, code ASC` по словарям; `sort_order ASC, canonical_key ASC`
 * по записям) — это база `rules_hash` и префикса prompt caching (OpenAI / Gemini).
 *
 * @phpstan-import-type DictionaryPayload from ParsingDictionaryRepository
 */
final readonly class PromptContextGenerator
{
    private const string HEADER = 'Словари синонимов. Слева — каноническое имя поля или значения контракта, справа — как та же величина может называться в документе. Сопоставляй по смыслу, а не по написанию; список синонимов не исчерпывающий.';

    public function __construct(
        private ParsingDictionaryRepository $dictionaries,
    ) {}

    /**
     * Блок синонимов всех активных словарей, привязанных к `$step`.
     */
    public function generateForStep(PromptStep $step): string
    {
        return $this->renderDictionaries($this->dictionaries->activeForStep($step));
    }

    /**
     * Блок синонимов конкретного активного словаря по его коду.
     */
    public function generateForCode(string $code): string
    {
        $dictionary = $this->dictionaries->findByCode($code);

        return $dictionary === null ? '' : $this->renderDictionaries([$dictionary]);
    }

    /**
     * Предпросмотр блока для модели словаря (в т.ч. при неактивном флаге в Filament).
     */
    public function previewDictionary(ParsingDictionary $dictionary): string
    {
        $dictionary->load(['entries' => static function ($query): void {
            $query->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('canonical_key');
        }]);

        return $this->renderDictionaries([$this->dictionaries->serializeDictionary($dictionary)]);
    }

    /**
     * sha1 системной части промта — фиксирует версию контракта (`llm_prompts.rules_hash`).
     */
    public function rulesHash(string $systemPart): string
    {
        return sha1($systemPart);
    }

    /**
     * @param  list<DictionaryPayload>  $dictionaries
     */
    private function renderDictionaries(array $dictionaries): string
    {
        $blocks = [];

        foreach ($dictionaries as $dictionary) {
            $lines = [];

            foreach ($dictionary['entries'] as $entry) {
                $synonyms = $entry['aliases'];
                if ($synonyms === []) {
                    continue;
                }

                $quoted = implode(', ', array_map(static fn (string $synonym): string => "«{$synonym}»", $synonyms));
                $note = is_string($entry['description']) && trim($entry['description']) !== ''
                    ? ' — '.trim($entry['description'])
                    : '';

                $lines[] = "- {$entry['canonical_key']}: {$quoted}{$note}";
            }

            if ($lines !== []) {
                $blocks[] = "{$dictionary['code']}:\n".implode("\n", $lines);
            }
        }

        return $blocks === [] ? '' : self::HEADER."\n\n".implode("\n\n", $blocks);
    }
}
