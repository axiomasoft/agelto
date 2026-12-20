<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

/**
 * Полнота и согласованность снимка пакета документов (S02, 01.1).
 */
enum PackageCoverage: string
{
    case Complete = 'complete';
    case Partial = 'partial';
    case Empty = 'empty';
    case Stale = 'stale';
}
