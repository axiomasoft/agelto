<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Taxonomy;

enum Novelty: string
{
    case New = 'new';
    case Known = 'known';
    case Enriched = 'enriched';
    case ProbableAlias = 'probable_alias';
}
