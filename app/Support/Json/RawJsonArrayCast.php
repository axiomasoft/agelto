<?php

declare(strict_types=1);

namespace App\Support\Json;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use stdClass;

/**
 * Casts a JSON column to ?array on read while allowing {@see RawJsonPayload}
 * to persist pre-validated JSON text verbatim without float conversion.
 *
 * @implements CastsAttributes<array<string, mixed>|null, mixed>
 */
final class RawJsonArrayCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $decoded = json_decode($value, associative: true);
        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof RawJsonPayload) {
            return $value->json;
        }

        if ($value instanceof stdClass || is_array($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if (is_string($value)) {
            return $value;
        }

        throw new InvalidArgumentException("Attribute [{$key}] must be an array, object, RawJsonPayload, string, or null.");
    }
}
