<?php

declare(strict_types=1);

namespace App\Settings\Casts;

use Spatie\LaravelSettings\SettingsCasts\SettingsCast;

/**
 * Hydrates and serializes JSON numeric lists as strict PHP `list<float>` values.
 */
final class FloatListCast implements SettingsCast
{
    /** @return list<float> */
    public function get(mixed $payload): array
    {
        return self::castList($payload);
    }

    /** @return list<float> */
    public function set(mixed $payload): array
    {
        return self::castList($payload);
    }

    /** @return list<float> */
    private static function castList(mixed $payload): array
    {
        if (! is_array($payload)) {
            throw new \InvalidArgumentException('Float list payload must be an array.');
        }

        return array_map(
            static function (mixed $value): float {
                if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
                    throw new \InvalidArgumentException('Float list entries must be numeric.');
                }

                return (float) $value;
            },
            array_values($payload),
        );
    }
}
