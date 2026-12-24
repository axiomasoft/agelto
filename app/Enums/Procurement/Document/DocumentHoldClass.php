<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

enum DocumentHoldClass: string
{
    case Active = 'active';
    case Operator = 'operator';
    case AwaitingResume = 'awaiting_resume';
}
