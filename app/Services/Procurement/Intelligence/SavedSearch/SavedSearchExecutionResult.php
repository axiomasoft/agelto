<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\SavedSearch;

use App\Repositories\Procurement\Intelligence\SavedSearch\SavedSearchRecord;

/**
 * Структурированный результат сохранения или повторного открытия сохранённого поиска (06.2, S06).
 *
 * `toDeterministicArray()` не включает эфемерные метки времени и при повторном `reopen()`
 * с неизменными правами и данными даёт побитово идентичную выдачу.
 */
final readonly class SavedSearchExecutionResult
{
    /**
     * @param  list<array<string, mixed>>  $cards
     * @param  array<string, mixed>  $capabilities
     * @param  list<string>  $warnings
     * @param  list<array{channel: string, kind: string, count: int, reasons: list<string>, message: string}>  $notifications
     */
    public function __construct(
        public SavedSearchRecord $savedSearch,
        public SavedSearchExecutionStatus $status,
        public array $cards,
        public int $totalProcurements,
        public int $totalFacts,
        public SavedSearchDiff $diff,
        public SavedSearchRetractionSummary $retraction,
        public array $capabilities,
        public string $dictionaryVersion,
        public array $warnings = [],
        public array $notifications = [],
    ) {}

    /**
     * Детерминированное представление выдачи без эфемерных timestamp-полей (для проверки идемпотентности).
     *
     * @return array{
     *     saved_search_id: string,
     *     title: string,
     *     status: string,
     *     total_procurements: int,
     *     total_facts: int,
     *     cards: list<array<string, mixed>>,
     *     diff: array{
     *         appeared: list<int>,
     *         changed: list<int>,
     *         excluded: list<array{procurement_id: int, reason: string}>,
     *         needs_review: list<int>,
     *         retracted_count: int,
     *         dictionary_version_changed: bool
     *     },
     *     retraction: array{
     *         newly_retracted_count: int,
     *         total_retracted_count: int,
     *         reasons: list<string>,
     *         counts_by_reason: array<string, int>,
     *         permissions_changed: bool,
     *         notice: ?string
     *     },
     *     capabilities: array<string, mixed>,
     *     dictionary_version: string,
     *     warnings: list<string>,
     *     notifications: list<array{channel: string, kind: string, count: int, reasons: list<string>, message: string}>
     * }
     */
    public function toDeterministicArray(): array
    {
        return [
            'saved_search_id' => $this->savedSearch->id,
            'title' => $this->savedSearch->title,
            'status' => $this->status->value,
            'total_procurements' => $this->totalProcurements,
            'total_facts' => $this->totalFacts,
            'cards' => $this->cards,
            'diff' => $this->diff->toArray(),
            'retraction' => $this->retraction->toArray(),
            'capabilities' => $this->capabilities,
            'dictionary_version' => $this->dictionaryVersion,
            'warnings' => $this->warnings,
            'notifications' => $this->notifications,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...$this->toDeterministicArray(),
            'last_executed_at' => $this->savedSearch->lastExecutedAt?->utc()->toIso8601String(),
            'retracted_count' => $this->savedSearch->retractedCount,
        ];
    }
}
