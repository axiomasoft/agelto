<?php

declare(strict_types=1);

namespace App\Services\Llm\Schema;

/** Version 1: sorted object keys, ordered lists, exact strings, no float coercion. */
final class CanonicalJson
{
    /** @return array<string, mixed> */
    public static function decodeObject(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! str_starts_with(ltrim($json), '{')) {
            throw new \JsonException('Expected a JSON object.');
        }
        $fields = [];
        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw new \JsonException('Expected named JSON fields.');
            }
            $fields[$key] = $value;
        }

        return $fields;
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
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sort(...), $value);
    }
}
