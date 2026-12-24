<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Execution;

enum PublicationStatus: string
{
    case Published = 'published';
    case Unpublished = 'unpublished';
}
