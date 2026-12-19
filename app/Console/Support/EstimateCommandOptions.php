<?php

declare(strict_types=1);

namespace App\Console\Support;

final class EstimateCommandOptions
{
    public static function configured(string $key, ?string $default = null): string
    {
        $value = config($key, $default);

        if (! is_string($value) || $value === '') {
            throw new \UnexpectedValueException("{$key} must be a non-empty string.");
        }

        return $value;
    }

    public static function optionOrConfigured(mixed $option, string $key, ?string $default = null): string
    {
        if (is_string($option) && $option !== '') {
            return $option;
        }

        return self::configured($key, $default);
    }
}
