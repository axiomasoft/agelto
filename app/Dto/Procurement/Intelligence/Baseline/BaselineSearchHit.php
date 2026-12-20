<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Baseline;

/**
 * Одна найденная закупка с полным списком видимых оснований совпадения (01.3).
 *
 * Baseline-поиск никогда не трактует текстовое упоминание (в заголовке,
 * сводке скрининга, теге или позиции сметы) как подтверждённую обязательную
 * поставку: `is_confirmed_requirement` всегда `false`.
 */
final readonly class BaselineSearchHit
{
    /**
     * @param  list<array{
     *     source: string,
     *     field: string,
     *     match_kind: string,
     *     document_id: ?int,
     *     version_id: ?int,
     *     analysis_id: ?int,
     *     estimate_id: ?int,
     *     estimate_item_id: ?int,
     *     detail: ?string,
     *     is_confirmed_requirement: bool,
     * }>  $reasons
     */
    public function __construct(
        public int $procurementId,
        public string $title,
        public array $reasons,
    ) {}

    /**
     * @return list<string>
     */
    public function fields(): array
    {
        return array_values(array_unique(array_map(
            static fn (array $reason): string => $reason['field'],
            $this->reasons,
        )));
    }

    public function confirmsMandatorySupply(): bool
    {
        foreach ($this->reasons as $reason) {
            if ($reason['is_confirmed_requirement']) {
                return true;
            }
        }

        return false;
    }
}
