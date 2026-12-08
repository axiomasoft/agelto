<?php

declare(strict_types=1);

namespace App\Repositories\Llm;

use App\Enums\Llm\DocumentScope;
use App\Enums\Llm\DocumentTypeScope;
use App\Enums\Llm\PromptStep;
use App\Models\Llm\Prompt;
use Illuminate\Support\Collection;

/**
 * Чтение активных промтов для композиции системной инструкции (`PromptComposer`).
 */
final readonly class PromptReadRepository
{
    /**
     * Активные промты для набора шагов, по одному на `key` (у key берётся максимальная version
     * среди активных, Implementation Rules), в порядке композиции: индекс шага в `$steps`
     * (global → step-global → step), затем `priority` ASC.
     *
     * @param  list<PromptStep>  $steps  Порядок задаёт композицию — первый элемент раньше в системной части.
     * @return Collection<int, Prompt>
     */
    public function activeForSteps(array $steps, DocumentScope $documentType): Collection
    {
        $stepValues = array_map(fn (PromptStep $step): string => $step->value, $steps);

        $rows = Prompt::query()
            ->whereIn('step', $stepValues)
            ->whereIn('document_type', [$documentType->key(), DocumentTypeScope::Any->value])
            ->where('is_active', true)
            ->orderBy('step')
            ->orderBy('priority')
            ->orderBy('key')
            ->get();

        return $this->resolveFromCollection($rows, $steps, $documentType);
    }

    /**
     * Выбирает по одному победителю на `key` (приоритет: точный `document_type` -> `version` DESC -> `id` DESC)
     * и упорядочивает по индексу шага в `$steps`, затем `priority` ASC и `key` ASC.
     *
     * @param  Collection<int, Prompt>  $prompts
     * @param  list<PromptStep>  $steps
     * @return Collection<int, Prompt>
     */
    public function resolveFromCollection(
        Collection $prompts,
        array $steps,
        DocumentScope $documentType,
        ?Prompt $preferredCandidate = null,
    ): Collection {
        $stepValues = array_map(static fn (PromptStep $step): string => $step->value, $steps);
        $allowedDocTypes = array_values(array_unique([$documentType->key(), DocumentTypeScope::Any->value]));

        $latestPerKey = $prompts
            ->filter(static fn (Prompt $prompt): bool => in_array($prompt->step, $stepValues, true)
                && in_array($prompt->document_type, $allowedDocTypes, true))
            ->groupBy('key')
            ->map(static fn (Collection $group): ?Prompt => $group
                ->sortByDesc(static fn (Prompt $prompt): array => [
                    $prompt->document_type === $documentType->key() ? 1 : 0,
                    $prompt->version,
                    $prompt->id ?? 0,
                    $preferredCandidate !== null && $prompt === $preferredCandidate ? 1 : 0,
                ])
                ->first())
            ->filter(static fn (?Prompt $prompt): bool => $prompt !== null);

        /** @var Collection<int, Prompt> $latestPerKey */

        return $latestPerKey
            ->sortBy([
                static fn (Prompt $a, Prompt $b): int => array_search($a->step, $stepValues, true) <=> array_search($b->step, $stepValues, true),
                static fn (Prompt $a, Prompt $b): int => $a->priority <=> $b->priority,
                static fn (Prompt $a, Prompt $b): int => strcmp($a->key, $b->key),
            ])
            ->values();
    }

    /**
     * Точное совпадение `(document_type, key, version)` — сверка канона файлов с БД
     * (`PromptCanonSynchronizer::drift()`).
     */
    public function findVersion(string $documentType, string $key, int $version): ?Prompt
    {
        return Prompt::query()
            ->where('document_type', $documentType)
            ->where('key', $key)
            ->where('version', $version)
            ->first();
    }

    /**
     * Все активные protected-записи — множество, которое канон файлов обязан покрывать
     * (`PromptCanonSynchronizer::sync()/drift()`).
     *
     * @return Collection<int, Prompt>
     */
    public function activeProtected(): Collection
    {
        return Prompt::query()->where('is_protected', true)->where('is_active', true)->get();
    }
}
