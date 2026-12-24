<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

enum BlockDisposition: string
{
    case Active = 'active';
    case Gate = 'gate';
    case Operator = 'operator';
}
