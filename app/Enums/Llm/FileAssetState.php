<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum FileAssetState: string
{
    case Processing = 'PROCESSING';
    case Active = 'ACTIVE';
    case Failed = 'FAILED';
}
