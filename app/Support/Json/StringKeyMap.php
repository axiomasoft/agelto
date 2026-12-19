<?php

declare(strict_types=1);

namespace App\Support\Json;

use JsonException;

final class StringKeyMap
{
    /**
     * PHP converts decimal keys like "0" and "-2" to integers. "01" and "-0" remain strings.
     * Only top-level string keys are retained.
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public static function decodeOrEmpty(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }

        try {
            return self::from(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return [];
        }
    }
}
