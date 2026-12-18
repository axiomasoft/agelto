<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Taxonomy;

final readonly class Resolution
{
    public function __construct(public Term $term, public Novelty $novelty) {}
}
