<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Dto;

readonly class DistributiveDto
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $name,
        public string $description,
        public bool $x64,
        public bool $x86,
        public array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: DtoCast::str($data['name'] ?? null),
            description: DtoCast::str($data['description'] ?? null),
            x64: (bool) ($data['x64'] ?? false),
            x86: (bool) ($data['x86'] ?? false),
            raw: $data,
        );
    }
}
