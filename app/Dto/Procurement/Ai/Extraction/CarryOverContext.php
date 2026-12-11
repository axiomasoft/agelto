<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use ControLlm\Application\Schema\CanonicalJson;

/**
 * Compact (~80 token) carry-over context passed between parallel extraction chunks
 * instead of duplicating an entire overlap page (-70% overlap token waste).
 */
final readonly class CarryOverContext
{
    /**
     * @param  list<string>  $columnsHint
     * @param  array{code?: ?string, name?: ?string, row_index?: ?int}|null  $openPositionStub
     */
    public function __construct(
        public ?string $activeSection,
        public array $columnsHint = [],
        public ?string $previousLastPositionNumber = null,
        public ?int $previousLastRowIndex = null,
        public ?array $openPositionStub = null,
    ) {}

    public function toCompactJson(): string
    {
        return CanonicalJson::encode(array_filter([
            'section' => $this->activeSection,
            'cols_hint' => $this->columnsHint !== [] ? $this->columnsHint : null,
            'prev_last_pos' => $this->previousLastPositionNumber,
            'prev_last_row' => $this->previousLastRowIndex,
            'open_position_stub' => $this->openPositionStub,
        ], static fn (mixed $v): bool => $v !== null));
    }
}
