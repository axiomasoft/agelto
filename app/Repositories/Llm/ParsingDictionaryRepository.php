<?php

declare(strict_types=1);

namespace App\Repositories\Llm;

use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use Closure;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Enums\DocumentTypeScope;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
    public const string VERSION_KEY = 'llm:parsing_dict:meta:version';

    private const int TTL_SECONDS = 300;

    private const int VERSION_TTL_SECONDS = 86400;

    private const string KEY_PREFIX = 'llm:parsing_dict:';

    public static function cacheKeyForCode(string $code, ?string $version = null): string
    {
        $resolvedVersion = $version ?? app(self::class)->currentVersion();

        return self::KEY_PREFIX."v{$resolvedVersion}:code:{$code}";
    }

    public static function cacheKeyForStep(string $documentType, string $step, ?string $version = null): string
    {
        $resolvedVersion = $version ?? app(self::class)->currentVersion();

        return self::KEY_PREFIX."v{$resolvedVersion}:step:{$documentType}:{$step}";
    }

    public static function cacheKeyForPreview(int $id, ?string $version = null): string
    {
        $resolvedVersion = $version ?? app(self::class)->currentVersion();

        return self::KEY_PREFIX."v{$resolvedVersion}:preview:{$id}";
    }

    public function currentVersion(): string
    {
        $raw = $this->cacheGet(self::VERSION_KEY);

        if (is_string($raw) && $raw !== '') {
            return $raw;
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $candidate = $this->generateVersionToken();

            if ($this->cacheAdd(self::VERSION_KEY, $candidate, self::VERSION_TTL_SECONDS)) {
                return $candidate;
            }

            $existing = $this->cacheGet(self::VERSION_KEY);

            if (is_string($existing) && $existing !== '') {
                return $existing;
            }
        }

        $fallback = $this->generateVersionToken();
        $this->cachePut(self::VERSION_KEY, $fallback, self::VERSION_TTL_SECONDS);

        return $fallback;
    }

    /**
     * Активный словарь по коду (отсортированные активные записи) или null.
     *
     * @return DictionaryPayload|null
     */
    public function findByCode(string $code): ?array
    {
        $version = $this->currentVersion();
        $key = self::cacheKeyForCode($code, $version);
        $cached = $this->cacheGet($key);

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
            ->with(['entries' => $this->activeEntriesConstraint()])
            ->first();

        $payload = $dictionary === null ? [] : $this->serializeDictionary($dictionary);
        $this->putIfFresh($key, $payload, $version);

        return $payload === [] ? null : $payload;
    }

    /**
     * Словарь для предпросмотра в Filament (в т.ч. при неактивном флаге словаря).
     *
     * @return DictionaryPayload|null
     */
    public function findForPreview(int $id): ?array
    {
        $version = $this->currentVersion();
        $key = self::cacheKeyForPreview($id, $version);
        $cached = $this->cacheGet($key);

        if (is_array($cached)) {
            if ($cached === []) {
                return null;
            }

            /** @var DictionaryPayload $cached */
            return $cached;
        }

        $dictionary = ParsingDictionary::query()
            ->whereKey($id)
            ->with(['entries' => $this->activeEntriesConstraint()])
            ->first();

        $payload = $dictionary === null ? [] : $this->serializeDictionary($dictionary);
        $this->putIfFresh($key, $payload, $version);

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
        $version = $this->currentVersion();
        $key = self::cacheKeyForStep($documentType, $step, $version);
        $cached = $this->cacheGet($key);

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
            ->with(['entries' => $this->activeEntriesConstraint()])
            ->get()
            ->map(fn (ParsingDictionary $dictionary): array => $this->serializeDictionary($dictionary))
            ->all());

        $this->putIfFresh($key, $dictionaries, $version);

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
        $this->invalidateAll();
    }

    public function invalidateAll(): void
    {
        if (DB::connection()->transactionLevel() > 0) {
            DB::afterCommit(function (): void {
                $this->bumpVersion();
            });

            return;
        }

        $this->bumpVersion();
    }

    /**
     * @return Closure(HasMany<ParsingDictionaryEntry, ParsingDictionary>): void
     */
    private function activeEntriesConstraint(): Closure
    {
        return static function (HasMany $query): void {
            $query->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('canonical_key');
        };
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function putIfFresh(string $key, array $payload, string $expectedVersion): void
    {
        if (DB::connection()->transactionLevel() > 0) {
            return;
        }

        if ($this->currentVersion() !== $expectedVersion) {
            return;
        }

        $this->cachePut($key, $payload, self::TTL_SECONDS);
    }

    private function bumpVersion(): string
    {
        $next = $this->generateVersionToken();
        $this->cachePut(self::VERSION_KEY, $next, self::VERSION_TTL_SECONDS);

        return $next;
    }

    private function generateVersionToken(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * Сериализует модель словаря (и её загруженные записи) в канонический массив.
     *
     * @return DictionaryPayload
     */
    public function serializeDictionary(ParsingDictionary $dictionary): array
    {
        $entries = array_values($dictionary->entries
            ->filter(static fn (ParsingDictionaryEntry $entry): bool => $entry->is_active ?? true)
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

    private function cacheGet(string $key): mixed
    {
        try {
            return $this->store()->get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    private function cacheAdd(string $key, mixed $value, int $ttl): bool
    {
        try {
            return $this->store()->add($key, $value, $ttl);
        } catch (\Throwable) {
            return false;
        }
    }

    private function cachePut(string $key, mixed $value, int $ttl): void
    {
        try {
            $this->store()->put($key, $value, $ttl);
        } catch (\Throwable) {
        }
    }

    private function store(): CacheRepository
    {
        try {
            return Cache::store('redis');
        } catch (\Throwable) {
            return Cache::store();
        }
    }
}
