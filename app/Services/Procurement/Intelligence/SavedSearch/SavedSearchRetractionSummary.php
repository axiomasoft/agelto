<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\SavedSearch;

/**
 * Непрозрачная сводка отзыва (retraction) при повторном открытии сохранённого поиска (06.2, AC-2).
 *
 * Гарантия 0 утечек: содержит только агрегированные счётчики и коды причин,
 * без заголовков, фрагментов, цитат и идентификаторов скрытых сущностей.
 */
final readonly class SavedSearchRetractionSummary
{
    /**
     * @param  list<SavedSearchRetractionReason>  $reasons
     * @param  array<string, int>  $countsByReason
     */
    public function __construct(
        public int $newlyRetractedCount,
        public int $totalRetractedCount,
        public array $reasons = [],
        public array $countsByReason = [],
        public bool $permissionsChanged = false,
        public ?string $notice = null,
    ) {}

    public function hasNewRetractions(): bool
    {
        return $this->newlyRetractedCount > 0;
    }

    /**
     * @return array{
     *     newly_retracted_count: int,
     *     total_retracted_count: int,
     *     reasons: list<string>,
     *     counts_by_reason: array<string, int>,
     *     permissions_changed: bool,
     *     notice: ?string
     * }
     */
    public function toArray(): array
    {
        $reasonValues = array_map(
            static fn (SavedSearchRetractionReason $reason): string => $reason->value,
            $this->reasons,
        );

        return [
            'newly_retracted_count' => $this->newlyRetractedCount,
            'total_retracted_count' => $this->totalRetractedCount,
            'reasons' => $reasonValues,
            'counts_by_reason' => $this->countsByReason,
            'permissions_changed' => $this->permissionsChanged,
            'notice' => $this->notice,
        ];
    }
}
