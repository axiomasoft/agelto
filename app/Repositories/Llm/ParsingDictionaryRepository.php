<?php

declare(strict_types=1);

namespace App\Repositories\Llm;

use App\Enums\Llm\DocumentTypeScope;
use App\Enums\Llm\PromptStep;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * Чтение и Redis-кэширование БД-словарей парсинга с мгновенной инвалидацией.
 *
 * В кэш кладутся только примитивные массивы (`serializable_classes => false` в config/cache.php).
 *
 * @phpstan-type DictionaryEntryPayload array{
 *     id: int,
 *     canonical_key: string,
 *     description: ?string,
 *     aliases: list<string>,
 *     match_mode: string,
 *     sort_order: int,
 * }
 * @phpstan-type DictionaryPayload array{
 *     id: int,
 *     code: string,
 *     document_type: string,
 *     applies_to_steps: list<string>,
 *     kind: string,
 *     title: string,
 *     description: ?string,
 *     sort_order: int,
 *     entries: list<DictionaryEntryPayload>,
 * }
 */
final readonly class ParsingDictionaryRepository
{
    private const int TTL_SECONDS = 300;

    private const string KEY_PREFIX = 'agelto:parsing_dicts:v1:';

    private const string INDEX_KEY = 'agelto:parsing_dicts:v1:_index';

    public static function cacheKeyForCode(string $code): string
    {
        return self::KEY_PREFIX.$code;
    }

    public static function cacheKeyForStep(string $documentType, string $step): string
    {
        return self::KEY_PREFIX."step:{$documentType}:{$step}";
    }

    /**
     * Активный словарь по коду (отсортированные активные записи) или null.
     *
     * @return DictionaryPayload|null
     */
    public function findByCode(string $code): ?array
    {
        $key = self::cacheKeyForCode($code);
        $cached = $this->store()->get($key);

        if (is_array($cached)) {
            if ($cached === []) {
                return null;
            }

            /** @var DictionaryPayload $cached */
            return $cached;
        }

        $dictionary = ParsingDictionary::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->with(['entries' => static function (HasMany $query): void {
                $query->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('canonical_key');
            }])
            ->first();

        $payload = $dictionary === null ? [] : $this->serializeDictionary($dictionary);
        $this->rememberKey($key);
        $this->store()->put($key, $payload, self::TTL_SECONDS);

        return $payload === [] ? null : $payload;
    }

    /**
     * Активные словари для шага композиции LLM-промпта (детерминированный порядок).
     *
     * @return list<DictionaryPayload>
     */
    public function activeForStep(PromptStep $step): array
    {
        return $this->forStep($step->documentTypeScope()->key(), $step->value);
    }

    /**
     * Активные словари для пары (document_type, step) — `ORDER BY sort_order, code`
     * и записи `ORDER BY sort_order, canonical_key`.
     *
     * @return list<DictionaryPayload>
     */
    public function forStep(string $documentType, string $step): array
    {
        $key = self::cacheKeyForStep($documentType, $step);
        $cached = $this->store()->get($key);

        if (is_array($cached)) {
            /** @var list<DictionaryPayload> $cached */
            return $cached;
        }

        $docTypes = array_values(array_unique([$documentType, DocumentTypeScope::Any->value]));

        $dictionaries = array_values(ParsingDictionary::query()
            ->where('is_active', true)
            ->whereIn('document_type', $docTypes)
            ->whereJsonContains('applies_to_steps', $step)
            ->orderBy('sort_order')
            ->orderBy('code')
            ->with(['entries' => static function (HasMany $query): void {
                $query->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('canonical_key');
            }])
            ->get()
            ->map(fn (ParsingDictionary $dictionary): array => $this->serializeDictionary($dictionary))
            ->all());

        $this->rememberKey($key);
        $this->store()->put($key, $dictionaries, self::TTL_SECONDS);

        return $dictionaries;
    }

    /**
     * Карта `canonical_key => list<string>` для активного словаря по коду.
     *
     * @return array<string, list<string>>
     */
    public function aliasesMap(string $code): array
    {
        $dictionary = $this->findByCode($code);

        if ($dictionary === null) {
            return [];
        }

        $map = [];

        foreach ($dictionary['entries'] as $entry) {
            $map[$entry['canonical_key']] = $entry['aliases'];
        }

        return $map;
    }

    public function invalidateForModel(ParsingDictionary|ParsingDictionaryEntry $model): void
    {
        $dictionary = $model instanceof ParsingDictionary
            ? $model
            : $model->dictionary()->first();

        $keys = [];

        if ($dictionary !== null) {
            $keys[] = self::cacheKeyForCode($dictionary->code);
            $originalCode = $dictionary->getOriginal('code');
            if (is_string($originalCode) && $originalCode !== '') {
                $keys[] = self::cacheKeyForCode($originalCode);
            }

            $docTypes = array_values(array_unique(array_filter([
                $dictionary->document_type,
                is_string($dictionary->getOriginal('document_type')) ? $dictionary->getOriginal('document_type') : null,
                'estimate',
                DocumentTypeScope::Any->value,
            ])));

            $steps = $dictionary->applies_to_steps;
            $originalSteps = $dictionary->getOriginal('applies_to_steps');
            if (is_array($originalSteps)) {
                $steps = [...$steps, ...$originalSteps];
            }

            foreach (array_unique(array_filter($steps, 'is_string')) as $step) {
                foreach ($docTypes as $docType) {
                    $keys[] = self::cacheKeyForStep($docType, $step);
                }
            }
        }

        $this->forgetTrackedAnd($keys);
    }

    public function invalidateAll(): void
    {
        $keys = [];

        foreach (ParsingDictionary::query()->get(['code', 'document_type', 'applies_to_steps']) as $dictionary) {
            $keys[] = self::cacheKeyForCode($dictionary->code);
            foreach ($dictionary->applies_to_steps as $step) {
                $keys[] = self::cacheKeyForStep($dictionary->document_type, $step);
                if ($dictionary->document_type === DocumentTypeScope::Any->value) {
                    $keys[] = self::cacheKeyForStep('estimate', $step);
                }
            }
        }

        $this->forgetTrackedAnd($keys);
    }

    /**
     * @param  list<string>  $extraKeys
     */
    private function forgetTrackedAnd(array $extraKeys): void
    {
        $store = $this->store();
        $indexed = $store->get(self::INDEX_KEY);
        $tracked = is_array($indexed) ? array_filter($indexed, 'is_string') : [];

        foreach (array_unique([...$tracked, ...$extraKeys]) as $key) {
            $store->forget($key);
        }

        $store->forget(self::INDEX_KEY);
    }

    private function rememberKey(string $key): void
    {
        $store = $this->store();
        $indexed = $store->get(self::INDEX_KEY);
        $tracked = is_array($indexed) ? array_values(array_filter($indexed, 'is_string')) : [];

        if (! in_array($key, $tracked, true)) {
            $tracked[] = $key;
            $store->put(self::INDEX_KEY, $tracked, self::TTL_SECONDS);
        }
    }

    /**
     * Сериализует модель словаря (и её загруженные записи) в канонический массив.
     *
     * @return DictionaryPayload
     */
    public function serializeDictionary(ParsingDictionary $dictionary): array
    {
        $entries = array_values($dictionary->entries
            ->sortBy([
                ['sort_order', 'asc'],
                ['canonical_key', 'asc'],
            ])
            ->map(static fn (ParsingDictionaryEntry $entry): array => [
                'id' => (int) $entry->id,
                'canonical_key' => (string) $entry->canonical_key,
                'description' => $entry->description,
                'aliases' => array_values(array_filter($entry->aliases, 'is_string')),
                'match_mode' => (string) $entry->match_mode,
                'sort_order' => (int) $entry->sort_order,
            ])
            ->all());

        return [
            'id' => (int) $dictionary->id,
            'code' => (string) $dictionary->code,
            'document_type' => (string) $dictionary->document_type,
            'applies_to_steps' => array_values(array_filter($dictionary->applies_to_steps, 'is_string')),
            'kind' => (string) $dictionary->kind,
            'title' => (string) $dictionary->title,
            'description' => $dictionary->description,
            'sort_order' => (int) $dictionary->sort_order,
            'entries' => $entries,
        ];
    }

    private function store(): CacheRepository
    {
        return Cache::store('redis');
    }
}
