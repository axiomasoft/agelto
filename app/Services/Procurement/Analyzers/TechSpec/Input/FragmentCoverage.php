<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

/**
 * Охват фрагментов представления (S02: Coverage).
 *
 * Полнота допускается только при известном ожидаемом множестве, отсутствии
 * пропусков (`missing === []`) и совпадении проверенного множества с ожидаемым.
 */
final readonly class FragmentCoverage
{
    /**
     * @param  list<int>  $missing
     */
    public function __construct(
        public string $basis,
        public ?int $expected,
        public int $checked,
        public array $missing = [],
        public ?string $reason = null,
    ) {}

    public function hasGaps(): bool
    {
        return $this->missing !== []
            || $this->expected === null
            || $this->checked !== $this->expected
            || $this->reason !== null;
    }

    public function isComplete(): bool
    {
        return ! $this->hasGaps();
    }

    /**
     * @return array{basis: string, expected: ?int, checked: int, missing: list<int>, reason: ?string, complete: bool}
     */
    public function toArray(): array
    {
        return [
            'basis' => $this->basis,
            'expected' => $this->expected,
            'checked' => $this->checked,
            'missing' => $this->missing,
            'reason' => $this->reason,
            'complete' => $this->isComplete(),
        ];
    }
}
