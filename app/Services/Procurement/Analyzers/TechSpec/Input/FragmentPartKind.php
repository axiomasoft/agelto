<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

/**
 * Роль фрагмента в структуре подготовленного представления (S02, 02.1).
 */
enum FragmentPartKind: string
{
    case Body = 'body';
    case TableHeader = 'table_header';
    case ContextHeader = 'context_header';
    case TableRow = 'table_row';
    case Footnote = 'footnote';
}
