<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\SavedSearch;

use Carbon\CarbonImmutable;

/**
 * Прочитанная запись сохранённого поиска из `intel.intel_saved_searches` (06.2, S06, S11).
 */
final readonly class SavedSearchRecord
{
    /**
     * @param  array<string, mixed>  $querySpec
     * @param  list<array<string, mixed>>  $lastSnapshotRefs
     */
    public function __construct(
        public string $id,
        public int $ownerUserId,
        public string $title,
        public array $querySpec,
        public array $lastSnapshotRefs,
        public int $retractedCount,
        public ?CarbonImmutable $lastExecutedAt,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {}

    public function visibilityVersion(): ?string
    {
        $raw = $this->querySpec['visibility_version'] ?? null;

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    public function dictionaryVersion(): ?string
    {
        $raw = $this->querySpec['dictionary_version'] ?? null;

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    public function changePolicy(): string
    {
        $raw = $this->querySpec['change_policy'] ?? null;

        return is_string($raw) && $raw !== '' ? $raw : 'notify_on_change';
    }

    /**
     * Возвращает уникальный отсортированный список `procurement_id` из последнего снимка.
     *
     * @return list<int>
     */
    public function snapshotProcurementIds(): array
    {
        $ids = [];
        foreach ($this->lastSnapshotRefs as $ref) {
            $rawId = $ref['procurement_id'] ?? null;
            if (is_int($rawId) && $rawId > 0) {
                $ids[$rawId] = $rawId;
            } elseif (is_string($rawId) && ctype_digit($rawId) && (int) $rawId > 0) {
                $intId = (int) $rawId;
                $ids[$intId] = $intId;
            }
        }

        $result = array_values($ids);
        sort($result, SORT_NUMERIC);

        return $result;
    }

    /**
     * @return array{
     *     id: string,
     *     owner_user_id: int,
     *     title: string,
     *     query_spec: array<string, mixed>,
     *     last_snapshot_refs: list<array<string, mixed>>,
     *     retracted_count: int,
     *     last_executed_at: ?string,
     *     created_at: string,
     *     updated_at: string
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'owner_user_id' => $this->ownerUserId,
            'title' => $this->title,
            'query_spec' => $this->querySpec,
            'last_snapshot_refs' => $this->lastSnapshotRefs,
            'retracted_count' => $this->retractedCount,
            'last_executed_at' => $this->lastExecutedAt?->utc()->toIso8601String(),
            'created_at' => $this->createdAt->utc()->toIso8601String(),
            'updated_at' => $this->updatedAt->utc()->toIso8601String(),
        ];
    }
}
