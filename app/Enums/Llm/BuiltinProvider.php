<?php

declare(strict_types=1);

namespace App\Enums\Llm;

enum BuiltinProvider: string
{
    case AgentHub = 'agenthub';
    case OpenAi = 'openai';
    case Gemini = 'gemini';
}
