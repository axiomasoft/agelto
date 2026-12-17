<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Crawler;

/**
 * Режим краулинга: свежие извещения или полный архив.
 */
enum CrawlerMode: string
{
    case Fresh = 'fresh';
    case Archive = 'archive';

    public function label(): string
    {
        return match ($this) {
            self::Fresh => 'Новые извещения',
            self::Archive => 'Полный архив',
        };
    }
}
