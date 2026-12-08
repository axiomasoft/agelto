<?php

declare(strict_types=1);

namespace App\Support\Json;

/**
 * Pre-validated raw JSON text payload that preserves exact numeric lexemes
 * and object/array structure across Eloquent persistence without PHP float conversion.
 */
final readonly class RawJsonPayload
{
    public function __construct(public string $json) {}
}
