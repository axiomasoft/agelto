<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\SavedSearch;

/**
 * Дифф сохранённого поиска относительно предыдущего снимка `last_snapshot_refs` (06.2, phases/06-agents.md).
 *
 * Различает:
 * - `appeared` — появилось среди доступных совпадений;
 * - `changed` — изменилось среди доступных совпадений;
 * - `excluded` — снято требование (`requirement_removed`) при сохранённом праве доступа;
 * - `retractedCount` — скрыто из-за отзыва прав AzGuard, `removed_at` или 152-ФЗ takedown (без раскрытия скрытых сущностей);
 * - `needsReview` — доступные совпадения, ожидающие проверки (`uncertain` / `conditional`).
 */
final readonly class SavedSearchDiff
{
    /**
     * @param  list<int>  $appeared
     * @param  list<int>  $changed
     * @param  list<array{procurement_id: int, reason: string}>  $excluded
     * @param  list<int>  $needsReview
     */
    public function __construct(
        public array $appeared = [],
        public array $changed = [],
        public array $excluded = [],
        public array $needsReview = [],
        public int $retractedCount = 0,
        public bool $dictionaryVersionChanged = false,
    ) {}

    public function hasChanges(): bool
    {
        return $this->appeared !== []
            || $this->changed !== []
            || $this->excluded !== []
            || $this->retractedCount > 0
            || $this->dictionaryVersionChanged;
    }

    /**
     * @return array{
     *     appeared: list<int>,
     *     changed: list<int>,
     *     excluded: list<array{procurement_id: int, reason: string}>,
     *     needs_review: list<int>,
     *     retracted_count: int,
     *     dictionary_version_changed: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'appeared' => $this->appeared,
            'changed' => $this->changed,
            'excluded' => $this->excluded,
            'needs_review' => $this->needsReview,
            'retracted_count' => $this->retractedCount,
            'dictionary_version_changed' => $this->dictionaryVersionChanged,
        ];
    }
}
