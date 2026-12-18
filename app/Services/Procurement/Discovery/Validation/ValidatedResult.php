<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Validation;

use App\Services\Procurement\Discovery\Taxonomy\Resolution;

final readonly class ValidatedResult
{
    /**
     * @param  array<string,mixed>  $clean
     * @param  list<array{resolution:Resolution,confidence:float,evidence:array{fragment:string,quote:string},label:string,reason:string}>  $mentions
     */
    public function __construct(
        public Outcome $outcome,
        public string $summary,
        public array $clean,
        public array $mentions,
    ) {}
}
