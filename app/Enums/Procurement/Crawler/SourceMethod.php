<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Crawler;

/**
 * Способ забора данных с площадки.
 */
enum SourceMethod: string
{
    case Csv = 'csv';
    case Html = 'html';
    case Api = 'api';

    public function label(): string
    {
        return match ($this) {
            self::Csv => 'CSV-файл',
            self::Html => 'HTML-страница',
            self::Api => 'API',
        };
    }
}
