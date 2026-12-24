<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

final readonly class DocumentSpendScope
{
    private const string PREFIX = 'doc_ver:';

    private function __construct(public string $value) {}

    public static function forVersion(int $id): self
    {
        return new self(self::PREFIX.$id);
    }

    /** Existing scope keys preserve leading zeroes, including the legacy doc_ver:0. */
    public static function parse(string $key): ?self
    {
        return str_starts_with($key, self::PREFIX) && ctype_digit(substr($key, strlen(self::PREFIX)))
            ? new self($key) : null;
    }
}
