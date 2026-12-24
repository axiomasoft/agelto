<?php

declare(strict_types=1);

namespace App\Enums\Procurement\BrowseHub;

enum TaskKind: string
{
    public const string CONSUMER_PREFIX = 'agelto:';

    case Document = 'document';
    case ListingCsv = 'listing_csv';
    case DetailPart = 'detail_part';

    public function consumerKey(): string
    {
        return self::consumerKeyFor($this->value);
    }

    public static function consumerKeyFor(string $kind): string
    {
        return self::CONSUMER_PREFIX.$kind;
    }
}
