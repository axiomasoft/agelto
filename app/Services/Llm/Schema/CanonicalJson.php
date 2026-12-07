<?php

declare(strict_types=1);

namespace App\Services\Llm\Schema;

use stdClass;

/** Version 1: sorted object keys, ordered lists, exact strings, no float coercion. */
final class CanonicalJson
{
    public static function decodeObject(string $json): stdClass
    {
        $decoded = json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        if (! $decoded instanceof stdClass) {
            throw new \JsonException('Expected a JSON object.');
        }

        return $decoded;
    }

    /** @return array<string, mixed> */
    public static function decodeAssocObject(string $json): array
    {
        self::decodeObject($json);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public static function encode(mixed $value, bool $unescapedLineTerminators = false): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
        if ($unescapedLineTerminators) {
            $flags |= JSON_UNESCAPED_LINE_TERMINATORS;
        }

        return json_encode(self::sort($value), $flags, 64);
    }

    public static function hash(mixed $value, bool $unescapedLineTerminators = false): string
    {
        return hash('sha256', self::encode($value, $unescapedLineTerminators));
    }

    private static function sort(mixed $value): mixed
    {
        if (is_object($value)) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);

            return (object) array_map(self::sort(...), $properties);
        }
        if (! is_array($value)) {
            return $value;
        }
        if ($value === []) {
            return [];
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sort(...), $value);
    }
}
