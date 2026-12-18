<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Validation;

enum Outcome: string
{
    case Found = 'found';
    case Excluded = 'excluded';
    case Insufficient = 'insufficient';
}
