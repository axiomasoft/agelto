<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class RunRequest
{
    public function __construct(
        public string $commandId,
        public int $year,
        public int $seed,
        public int $limit,
        public string $mode = 'sample',
        public ?string $goal = null,
        public ?int $count = null,
    ) {
        if (! Str::isUuid($commandId) || ! in_array($year, [2025, 2026], true) || $limit < 1 || $limit > 20 || $seed < 0 ||
            ! match ($mode) {
                'sample' => $goal === null && $count === null,
                'more' => in_array($goal, ['types', 'documents'], true) && $count !== null && $count >= 1 && $count <= 320,
                default => false,
            }) {
            throw new InvalidArgumentException('invalid_parameters');
        }
    }
}
