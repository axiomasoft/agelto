<?php

declare(strict_types=1);

namespace App\Enums\Platforms\Eis;

enum EndpointKey: string
{
    case Listing = 'listing';
    case Card = 'card';
    case Document = 'document';
    case Diagnostic = 'diagnostic';
}
