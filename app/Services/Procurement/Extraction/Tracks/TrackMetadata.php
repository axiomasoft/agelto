<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks;

use App\Support\Json\StringKeyMap;

final readonly class TrackMetadata
{
    /**
     * @return array<string, mixed>
     */
    public static function decodeJsonObject(?string $raw): array
    {
        return StringKeyMap::decodeOrEmpty($raw);
    }

    /**
     * @return array<string, mixed>
     */
    public static function toStringMap(mixed $value): array
    {
        return StringKeyMap::from($value);
    }

    public static function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    public static function extractYear(?string $text): ?int
    {
        if ($text === null || $text === '') {
            return null;
        }

        return preg_match('/\b(19\d{2}|20\d{2})\b/', $text, $m) === 1 ? (int) $m[1] : null;
    }

    public static function scalarString(mixed $value, string $default = ''): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }
}
