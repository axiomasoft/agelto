<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

use LogicException;

/**
 * Агрегированные счётчики рабочего состава пакета и 100%-ная раскладка Zero Silent Loss (S02, 01.1).
 */
final readonly class PackageCounts
{
    public function __construct(
        public int $totalDocs,
        public int $analyzed,
        public int $classifiedSkip,
        public int $pending,
        public int $toolFailure,
        public int $sourceUnavailable,
        public int $withVersion,
        public int $withScreening,
        public int $withTechSpecScreening,
        public int $withPrimaryEstimate,
    ) {
        $zeroSilentLossSum = $this->analyzed
            + $this->classifiedSkip
            + $this->pending
            + $this->toolFailure
            + $this->sourceUnavailable;

        if ($zeroSilentLossSum !== $this->totalDocs) {
            throw new LogicException(sprintf(
                'Zero Silent Loss invariant violated: %d + %d + %d + %d + %d = %d != %d.',
                $this->analyzed,
                $this->classifiedSkip,
                $this->pending,
                $this->toolFailure,
                $this->sourceUnavailable,
                $zeroSilentLossSum,
                $this->totalDocs,
            ));
        }

        if ($this->withVersion < 0 || $this->withVersion > $this->totalDocs) {
            throw new LogicException('withVersion count must be within [0, totalDocs].');
        }
    }

    public static function empty(): self
    {
        return new self(
            totalDocs: 0,
            analyzed: 0,
            classifiedSkip: 0,
            pending: 0,
            toolFailure: 0,
            sourceUnavailable: 0,
            withVersion: 0,
            withScreening: 0,
            withTechSpecScreening: 0,
            withPrimaryEstimate: 0,
        );
    }

    public function withoutVersion(): int
    {
        return $this->totalDocs - $this->withVersion;
    }
}
