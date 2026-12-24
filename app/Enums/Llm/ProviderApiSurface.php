<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum ProviderApiSurface: string
{
    case Responses = 'responses';
    case Interactions = 'interactions';
    case GenerateContent = 'generateContent';
}
