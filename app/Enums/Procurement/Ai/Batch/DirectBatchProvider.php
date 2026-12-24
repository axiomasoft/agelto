<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Batch;

enum DirectBatchProvider: string
{
    case OpenAi = 'openai';
    case Gemini = 'gemini';
}
